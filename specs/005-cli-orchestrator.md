# Especificación 005: Orquestador de Flujo y Punto de Entrada CLI

- **Estado:** Borrador / Lista para implementar
- **Fase:** 5
- **Módulo:** `ScanOrderIa\Console` y `ScanOrderIa\Application`
- **Depende de:** `ScanOrderIa\Capture` (Spec 001), `ScanOrderIa\Extraction` (Spec 002), `ScanOrderIa\Validation` (Spec 003), `ScanOrderIa\Telemetry` (Spec 004)

## 1. Objetivo
Proveer un caso de uso coordinador (`ProcessCaptureUseCase`) y una interfaz de línea de comandos (`bin/console`) basada en Symfony Console que ejecute el pipeline completo de extremo a extremo (Captura → Extracción Híbrida → Validación de Pedido → Auditoría/Logging), midiendo la latencia de cada etapa y mostrando un informe claro por pantalla o en formato JSON.

## 2. Requisitos Funcionales
1. **Caso de uso coordinador (`ProcessCaptureUseCase`):**
   - Orquesta las 4 fases de dominio sin contener lógica de presentación ni argumentos CLI.
   - Mide con precisión de milisegundos (`hrtime(true)`) el tiempo invertido en cada fase (`captureMs`, `extractionMs`, `validationMs`, `totalMs`).
   - **Garantía de auditoría continua:** Aunque la extracción falle (`OrderCodeNotFoundException`, `NoProductsDetectedException`, `DecoderExecutionException` o `AiParsingException`), el caso de uso debe capturar el error, registrar igualmente la entrada de auditoría en `AuditLoggerInterface` con estado `extraction_failed` y devolver un resultado estructurado (`PipelineExecutionResult`) sin interrumpir el procesamiento de un lote de imágenes.
2. **Comando CLI (`scan:process`):**
   - Ejecutable mediante `php bin/console scan:process`.
   - **Argumentos y opciones soportadas:**
     - `target` (argumento opcional): Nombre o ruta de un archivo específico a procesar (ej. `sample_01.jpg`). Si se omite en modo `filesystem`, procesa todas las imágenes disponibles en el directorio configurado; en modo cámara, dispara una captura única.
     - `--format` (`table` | `json`, por defecto `table`): Permite imprimir una tabla visual en consola para pruebas humanas o un JSON limpio por stdout para integración con scripts o futuros sistemas.
     - `--config-dir` (por defecto `config`): Permite apuntar a directorios de configuración alternativos durante tests de integración.
3. **Códigos de salida estándar (Exit Codes):**
   - `0` (`Command::SUCCESS`): Todas las capturas procesadas son válidas (`ValidationStatus::VALID`).
   - `1` (`Command::FAILURE`): Al menos una captura resultó inválida (`ValidationStatus::INVALID`) o sufrió un error de extracción/captura.
   - `2` (`Command::INVALID`): Error de configuración o parámetros CLI incorrectos.

## 3. Contrato Técnico (Interfaces, Scripts y DTOs)

### 3.1. Punto de Entrada (`bin/console`)
Script ejecutable PHP (`#!/usr/bin/env php`) que carga `vendor/autoload.php`, lee variables de entorno desde `.env` si existe, instancia las dependencias a partir de los archivos en `config/` y registra el comando `ProcessCaptureCommand`.

### 3.2. Contratos PHP (namespace `ScanOrderIa\Application` y `ScanOrderIa\Console`)

**`PipelineExecutionResult`** (DTO `final readonly` en `ScanOrderIa\Application`):
- `public CapturedImage $capturedImage`
- `public ?ExtractionResult $extractionResult` (`null` si falló la extracción)
- `public ?ValidationReport $validationReport` (`null` si falló la extracción)
- `public CaptureAuditLog $auditLog`
- `public ?string $errorMessage` (`null` si finalizó sin excepciones)
- `public bool $isSuccess` (`true` solo si `$validationReport?->isValid === true`)

**`ProcessCaptureUseCase`** (Servicio `final readonly` en `ScanOrderIa\Application`):
- `public function execute(?string $specificTarget = null): PipelineExecutionResult;`

**`ProcessCaptureCommand`** (Comando Symfony Console en `ScanOrderIa\Console`):
- **Nombre del comando:** `scan:process`
- **Descripción:** Captura una imagen, extrae códigos QR/barras mediante librería + IA, valida el pedido y registra métricas.

## 4. Manejo de Errores y Casos Borde
- **Fallo crítico de captura** (`CaptureFailedException` / `InvalidCaptureConfigException`): Si ni siquiera se logra obtener una imagen válida (ej. carpeta vacía o cámara desconectada), el comando informa el error de forma limpia en stderr y retorna `Command::FAILURE` sin generar un `CaptureAuditLog` de imagen inexistente.
- **Procesamiento en lote** (sin `target` en modo `filesystem`): Si hay 3 fotos en `tests/fixtures/samples/` y la foto 2 falla por no tener código de barras de pedido, el comando registra el fallo en `var/log/scan_audit.jsonl`, continúa procesando la foto 3 y al finalizar devuelve código de salida `1` indicando el resumen (2 válidas, 1 fallida).

## 5. Criterios de Aceptación (Tests obligatorios)
1. **Ejecución exitosa de extremo a extremo:** Al ejecutar `ProcessCaptureUseCase::execute('sample_01.jpg')` con un pedido válido, devuelve `isSuccess === true`, `validationReport->status === ValidationStatus::VALID` y persiste 1 línea en el logger de auditoría.
2. **Resiliencia ante fallo de extracción:** Si `CodeExtractorInterface` lanza `OrderCodeNotFoundException` en `sample_02.jpg`, `ProcessCaptureUseCase` no lanza excepción no capturada; devuelve `isSuccess === false`, `errorMessage` poblado y registra la métrica fallida en `AuditLoggerInterface`.
3. **Salida CLI en formato JSON (`--format=json`):** Ejecutar `scan:process sample_01.jpg --format=json` emite una cadena JSON decodificable sin texto extra en stdout y devuelve código de salida `0` si el pedido es válido o `1` si tiene discrepancias.
4. **Suite E2E sobre las 3 muestras reales:** Ejecutar `php bin/console scan:process` sobre `tests/fixtures/samples/` procesa las 3 imágenes, genera sus 3 entradas correspondientes en `var/log/scan_audit.jsonl` y produce el informe consolidado esperado.
