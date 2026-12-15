# Especificación 005: Orquestador de Flujo y Punto de Entrada CLI

- **Estado:** Implementado / Verificado en modo offline. La ejecución E2E híbrida real se valida en la Fase 4 (ver `plans/fase-4-validacion-hibrida.md`).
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
4. **Carga de variables de entorno (`vlucas/phpdotenv`):**
   - Se añade la dependencia de producción `vlucas/phpdotenv` (`^5.6`) a `composer.json` para que `bin/console` pueda leer `.env` de forma estándar, sin loader propio.
   - La carga debe ser tolerante a que el fichero no exista (bajo Docker Compose las variables ya llegan inyectadas por `env_file`) y no debe sobrescribir variables de entorno ya definidas en el proceso.
   - `GEMINI_API_KEY` vacía o ausente se considera error de configuración y devuelve `Command::INVALID` (2) antes de procesar ninguna imagen cuando `ai.enabled: true`. Con `ai.enabled: false` la clave no es necesaria.

## 3. Contrato Técnico (Interfaces, Scripts y DTOs)

### 3.1. Punto de Entrada (`bin/console`)
Script ejecutable PHP (`#!/usr/bin/env php`) que carga `vendor/autoload.php`, carga variables de entorno desde `.env` mediante `vlucas/phpdotenv` (si el fichero existe, sin sobrescribir el entorno del proceso), instancia las dependencias a partir de los archivos en `config/` y registra el comando `ProcessCaptureCommand`.

### 3.2. Contratos PHP (namespace `ScanOrderIa\Application` y `ScanOrderIa\Console`)

**`PipelineExecutionResult`** (DTO `final class` con propiedades `readonly` en PHP 8.1):
- `public CapturedImage $capturedImage`
- `public ?ExtractionResult $extractionResult` (`null` si falló la extracción)
- `public ?ValidationReport $validationReport` (`null` si falló la extracción)
- `public CaptureAuditLog $auditLog`
- `public ?string $errorMessage` (`null` si finalizó sin excepciones)
- `public bool $isSuccess` (`true` solo si `$validationReport?->isValid === true`)

**`ProcessCaptureUseCase`** (Servicio `final class` con propiedades `readonly`):
- `public function __construct(ImageSourceInterface $imageSource, CodeExtractorInterface $codeExtractor, OrderValidatorInterface $orderValidator, AuditLoggerInterface $auditLogger, ?CaptureAuditLogFactory $auditLogFactory = null, ?string $aiModel = null);`
- `public function execute(?string $specificTarget = null, ?\DateTimeImmutable $referenceDate = null): PipelineExecutionResult;`

**`ProcessCaptureCommand`** (Comando Symfony Console en `ScanOrderIa\Console`):
- **Nombre del comando:** `scan:process`
- **Descripción:** Captura una imagen, extrae códigos de barras 1D y Data Matrix mediante librería + IA, valida el pedido y registra métricas.

## 4. Manejo de Errores y Casos Borde
- **Fallo crítico de captura** (`CaptureFailedException` / `InvalidCaptureConfigException`): Si ni siquiera se logra obtener una imagen válida (ej. carpeta vacía o cámara desconectada), el comando informa el error de forma limpia en stderr y retorna `Command::FAILURE` sin generar un `CaptureAuditLog` de imagen inexistente. En `--format=json`, añade una entrada `capture_failed` al JSON de stdout (`image_file: null` cuando no hay un target concreto) para que el lote siga siendo parseable.
- **Errores de configuración:** un `--config-dir` inválido, un `orders.json` mal formado o una API key ausente con `ai.enabled: true` devuelven `Command::INVALID` (2), escriben el mensaje humano en stderr y, con `--format=json`, emiten un objeto `configuration_error` en stdout.
- **Errores de procesamiento:** fallos no clasificables como captura o extracción (por ejemplo, no poder escribir el fichero de auditoría) se registran como `processing_failed`, se informan por stderr y devuelven `1`.
- **Procesamiento en lote** (sin `target` en modo `filesystem`): Si hay 6 fotos en `tests/fixtures/samples/` y alguna falla, el comando registra el fallo en el fichero de auditoría, continúa procesando las fotos restantes y al finalizar devuelve código de salida `1` con el resumen.
- **Nombre suelto de imagen:** `scan:process sample_001.jpg` resuelve el nombre contra el `input_directory` de `config/devices.json`; no es necesario pasar la ruta completa. El `input_directory` tiene prioridad sobre un archivo homónimo en el directorio de trabajo.
- **Modo offline:** con `ai.enabled: false` y `ai.fallback_only: true`, el pipeline no hace llamadas de red; las muestras sin códigos de producto deterministas terminan en `extraction_failed`.

### 4.1. Decisiones de interpretación (Fase 3)

1. **Timings:** `captureMs`, `extractionMs`, `validationMs` y `totalMs` se miden con `hrtime(true)`. `cropMs`, `zbarMs` y `aiMs` se mantienen a `0.0` como limitación documentada hasta que Extracción exponga instrumentación fina.
2. **Salida JSON en lote:** un `target` produce un objeto JSON; varios targets producen un array. Los errores de captura se incluyen como entradas `capture_failed`, los de procesamiento como `processing_failed`, y los mensajes legibles van a stderr. Cuando el fallo ocurre antes de resolver targets (directorio inexistente) o al capturar en lote, `image_file` es `null`.
3. **Orden de pedidos:** si existe `{config-dir}/orders.json` se usa; si no, se usa `tests/fixtures/orders.json`.
4. **API key:** `GEMINI_API_KEY` vacía o ausente es error de configuración (`2`) antes de procesar cuando `ai.enabled: true`. Con `ai.enabled: false` el bootstrap usa `Gs1DeterministicParser` y la clave no es obligatoria.
5. **Auditoría:** toda extracción fallida deja entrada; ningún fallo de captura genera `CaptureAuditLog`.
6. **`ai_model`:** se registra en la auditoría solo cuando `ExtractionResult::$aiInvoked` es `true`; en modo determinista/offline queda `null`.
7. **Rutas relativas:** `input_directory` de `devices.json` y `file_path` de `logging.json` se resuelven contra la raíz del proyecto, no contra el directorio de trabajo.
8. **Campos JSON de extracción:** además de `image_file`, `order_number`, `status`, `is_success` y `discrepancies`, la salida incluye `order_code` (simbología y dato del `CODE-39`), `ai_invoked` y `products` con SKU, lote, fechas y códigos crudos. Así el JSON es autosuficiente para integraciones sin depender del JSONL de auditoría.
8. **Clasificación de errores:** solo `CaptureException` se etiqueta como `capture_failed`; cualquier otro fallo durante `execute()` se etiqueta como `processing_failed`. Un `orders.json` inválido se detecta al construir el repositorio y se trata como `configuration_error` (exit 2).
9. **Validación híbrida real (diferida a Fase 4):** la Fase 3 se cierra con el E2E offline. La clave real de Gemini, la reconciliación de `orders.json`/ground truth, la canonicalización GTIN y la clasificación de errores de autenticación se abordan en `plans/fase-4-validacion-hibrida.md`.

## 5. Criterios de Aceptación (Tests obligatorios)
1. **Ejecución exitosa de extremo a extremo:** Al ejecutar `ProcessCaptureUseCase::execute('sample_01.jpg')` con un pedido válido, devuelve `isSuccess === true`, `validationReport->status === ValidationStatus::VALID` y persiste 1 línea en el logger de auditoría.
2. **Resiliencia ante fallo de extracción:** Si `CodeExtractorInterface` lanza `OrderCodeNotFoundException` en `sample_02.jpg`, `ProcessCaptureUseCase` no lanza excepción no capturada; devuelve `isSuccess === false`, `errorMessage` poblado y registra la métrica fallida en `AuditLoggerInterface`.
3. **Salida CLI en formato JSON (`--format=json`):** Ejecutar `scan:process sample_001.jpg --format=json` emite una cadena JSON decodificable sin texto extra en stdout y devuelve código de salida `0` si el pedido es válido o `1` si tiene discrepancias. El nombre suelto se resuelve contra `input_directory`.
4. **Suite E2E sobre las 6 muestras reales:** Ejecutar `php bin/console scan:process` sobre `tests/fixtures/samples/` procesa las 6 imágenes (`sample_001`–`sample_006`), genera sus 6 entradas correspondientes en el fichero de auditoría y produce el informe consolidado esperado. La ground truth se reconcilia primero con los datos del programa de producción cuando estén disponibles (paso adicional de Fase 3); la ejecución con Gemini real es criterio de aceptación de la Fase 4. *Nota: las muestras `sample_004`–`sample_006` fueron añadidas por el cliente durante la Fase 3.*
5. **E2E offline:** con `ai.enabled: false` y `ai.fallback_only: true`, el lote de 6 muestras no hace red, escribe 6 líneas JSONL válidas y devuelve exit code `1` (solo `sample_001` es válida).
6. **Exit codes:** `0` si todas las capturas son válidas, `1` si alguna es inválida o falla, `2` para formato inválido, API key ausente o `--config-dir` inválido.
7. **Errores JSON:** directorio de entrada inexistente/vacío ⇒ JSON `capture_failed` con `image_file: null`; error de configuración ⇒ JSON `configuration_error`; fallo de auditoría ⇒ JSON `processing_failed`.
