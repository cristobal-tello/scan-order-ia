# Especificación 005: Orquestador de Flujo y Punto de Entrada CLI

- **Estado:** Implementado / Verificado en modo offline.
- **Fase:** 5
- **Módulo:** `ScanOrderIa\Console` y `ScanOrderIa\Application`
- **Depende de:** `ScanOrderIa\Capture` (Spec 001), `ScanOrderIa\Extraction` (Spec 002), `ScanOrderIa\Validation` (Spec 003), `ScanOrderIa\Telemetry` (Spec 004)

## 1. Objetivo
Proveer una interfaz de línea de comandos (`bin/console`) basada en Symfony Console que ejecute el pipeline completo de extremo a extremo (Captura -> Extracción -> Validación de Pedido -> Auditoría/Logging), midiendo la latencia de cada etapa y mostrando un informe claro por pantalla o en formato JSON.

No existe una capa de caso de uso separada: `ProcessCaptureCommand` contiene la orquestación y construye el grafo de dependencias.

## 2. Requisitos Funcionales
1. **Coordinación del pipeline (`ProcessCaptureCommand`):**
   - Orquesta las 4 fases de dominio directamente desde el comando (`processTarget()`).
   - El pipeline solo procesa las simbologías permitidas: `CODE-39` exclusivamente para el número de pedido y `DataMatrix`, `EAN` (`EAN-13`/`EAN-8`) y `CODE-128` para productos. QR, UPC y cualquier otra simbología están prohibidos y no deben aparecer en la salida. En cada caja de producto, `DataMatrix` y `EAN` están siempre próximos entre sí.
   - Mide con precisión de milisegundos (`hrtime(true)`) el tiempo invertido en cada fase (`captureMs`, `extractionMs`, `validationMs`, `totalMs`).
   - **Garantía de auditoría continua:** Aunque la extracción falle (`OrderCodeNotFoundException`, `DecoderExecutionException`), el comando debe capturar el error, registrar igualmente la entrada de auditoría en `AuditLoggerInterface` con estado `extraction_failed` y devolver un resultado estructurado (`PipelineExecutionResult`) sin interrumpir el procesamiento de un lote de imágenes.
2. **Comando CLI (`scan:process`):**
   - Ejecutable mediante `php bin/console scan:process`.
   - **Argumentos y opciones soportadas:**
     - `target` (argumento opcional): Nombre o ruta de un archivo específico a procesar (ej. `sample_001.jpg`). Si se omite en modo `filesystem`, procesa todas las imágenes devueltas por `ImageSourceInterface::listImages()`; si la lista está vacía (p. ej. cámara), dispara una captura única.
     - `--format` (`table` | `json`, por defecto `table`): Permite imprimir una tabla visual en consola para pruebas humanas o un JSON limpio por stdout para integración con scripts o futuros sistemas.
     - `--reference-date` (formato `Y-m-d`, opcional): Fecha de referencia para la validación de prefijo de año del pedido y la comprobación de caducidad. Si se omite, se usa la fecha actual del reloj inyectado. Útil para replay/debug de capturas pasadas y para tests deterministas.
     - **Formato `table`:** columnas `Image`, `Order`, `Status`, `Barcode`, `SKU`, `Batch`, `Mfg Date`, `Expiry`, `Raw Data`, `Success`. Los productos se numeran `#1`, `#2`, etc. en la columna `Barcode` junto con sus tipos de simbología detectados (ej. `#1 EAN-13, DataMatrix`). La columna `Mfg Date` muestra la fecha de fabricación del producto (AI 11), o `-` si no está disponible. La columna `Raw Data` muestra los datos crudos solo de códigos DataMatrix. En modo lote, se insertan filas `TableSeparator` para separar los resultados de múltiples imágenes.
   - `configDir` se recibe como parámetro del constructor (por defecto `'config'`); `bin/console` lo resuelve de los argumentos `--config-dir`/`-c`.
3. **Códigos de salida estándar (Exit Codes):**
   - `0` (`Command::SUCCESS`): Todas las capturas procesadas son válidas (`ValidationStatus::VALID`).
   - `1` (`Command::FAILURE`): Al menos una captura resultó inválida (`ValidationStatus::INVALID`) o sufrió un error de extracción/captura.
   - `2` (`Command::INVALID`): Error de configuración o parámetros CLI incorrectos.
## 3. Contrato Técnico (Interfaces, Scripts y DTOs)

### 3.1. Punto de Entrada (`bin/console`)
Script ejecutable PHP (`#!/usr/bin/env php`) que carga `vendor/autoload.php`, resuelve `--config-dir` (o `-c`) de los argumentos de invocación y registra `new ProcessCaptureCommand(configDir: $configDir)`.

### 3.2. Contratos PHP (namespace `ScanOrderIa\Application` y `ScanOrderIa\Console`)

**`PipelineExecutionResult`** (DTO `final class` con propiedades `readonly` en PHP 8.1):
- `public CapturedImage $capturedImage`
- `public ?ExtractionResult $extractionResult` (`null` si falló la extracción)
- `public ?ValidationReport $validationReport` (`null` si falló la extracción)
- `public CaptureAuditLog $auditLog`
- `public ?string $errorMessage` (`null` si finalizó sin excepciones)
- `public bool $isSuccess` (`true` solo si `$validationReport?->isValid === true`)

**`ProcessCaptureCommand`** (Comando Symfony Console en `ScanOrderIa\Console`):
- **Nombre del comando:** `scan:process`
- **Constructor:** `public function __construct(?ImageSourceInterface $imageSource = null, ?CodeExtractorInterface $codeExtractor = null, ?OrderValidatorInterface $orderValidator = null, ?AuditLoggerInterface $auditLogger = null, string $configDir = 'config', ?CaptureAuditLogFactory $auditLogFactory = null, ?ClockInterface $clock = null);`
  - `$clock` (`Psr\Clock\ClockInterface`): reloj inyectable para tests deterministas y replay. Por defecto `SystemClock` (reloj real). Se propaga a todos los servicios construidos por `buildServices()` (`ImageSourceFactory`, `ExtractionFactory`, `OrderValidator`, `CaptureAuditLogFactory`), que lo usan para timestamps (`capturedAt`, `extractedAt`, `validatedAt`, audit `timestamp`) y como fallback de fecha de referencia.
  - Si se inyectan las cuatro dependencias de dominio, el comando las usa directamente (tests).
  - En caso contrario, construye todo el grafo de dependencias dentro del propio constructor a partir de `$configDir` (`buildServices()`): `ImageSourceFactory`, `ExtractionFactory`, `JsonOrderRepository`, `OrderValidator`, `JsonLinesAuditLogger`/`NullAuditLogger`. Si falla la configuración, guarda el error y lo informa en `execute()` con exit code `2`.
- **Orquestación:** el método privado `processTarget(?string $specificTarget, ?\DateTimeImmutable $referenceDate = null): PipelineExecutionResult` ejecuta captura, extracción, validación, timings y auditoría para cada target. Si `$referenceDate` no es `null`, se pasa a `extract()` y `validate()` como override de la fecha de referencia del reloj.
- **Resolución de targets:** integrada directamente en `execute()` (target explícito o listado mediante `ImageSourceInterface::listImages()`).

### 3.3. Resolución de configuración (`buildServices`)
- `devices.json`, `extraction.json`, `logging.json` y `orders.json` se buscan en `$configDir`.
- Si no existe `{configDir}/logging.json`, se usa `{projectRoot}/config/logging.json`.
- Si no existe `{configDir}/orders.json`, se lanza `RuntimeException` (obligatorio).
- Las rutas relativas de `logging.file_path` se resuelven contra la raíz del proyecto.
- `input_directory` de `devices.json` se resuelve contra la raíz del proyecto mediante `ImageSourceFactory::fromConfigFile($devicesConfigPath, $projectRoot)`.

## 4. Manejo de Errores y Casos Borde
- **Fallo crítico de captura** (`CaptureException`): Si ni siquiera se logra obtener una imagen válida, el comando informa el error en stderr, escribe una entrada `capture_failed` en JSON si aplica y devuelve `Command::FAILURE` sin generar un `CaptureAuditLog`.
- **Errores de configuración:** un `--config-dir` inválido, un `orders.json` mal formado o un `extraction.json`/`devices.json`/`logging.json` inválido devuelven `Command::INVALID` (2), escriben el mensaje humano en stderr y, con `--format=json`, emiten un objeto `configuration_error` en stdout.
- **Procesamiento en lote** (sin `target` en modo `filesystem`): si hay 9 fotos y alguna falla, el comando registra el fallo en el fichero de auditoría, continúa procesando las fotos restantes y al finalizar devuelve código de salida `1` con el resumen.
- **Nombre suelto de imagen:** `scan:process sample_001.jpg` resuelve el nombre contra el `input_directory` de `config/devices.json`.
- **Modo offline:** el pipeline es puramente determinista, no hace llamadas de red.

### 4.1. Decisiones de implementación

1. **Timings:** `captureMs`, `extractionMs`, `validationMs` y `totalMs` se miden con `hrtime(true)`.
2. **Salida JSON:** un `target` produce un objeto JSON; varios resultados producen un array. Los errores de captura se incluyen como entradas `capture_failed`, los de procesamiento como `processing_failed`.
3. **Orden de pedidos:** `{config-dir}/orders.json` es obligatorio; si no existe, se lanza `RuntimeException`.
4. **Auditoría:** toda extracción fallida deja entrada; ningún fallo de captura genera `CaptureAuditLog`.
5. **Rutas relativas:** `input_directory` de `devices.json` y `file_path` de `logging.json` se resuelven contra la raíz del proyecto.
6. **Campos JSON de extracción:** la salida incluye `image_file`, `order_number`, `order_code`, `products`, `status`, `is_success`, `error_message` y `discrepancies`. Los códigos de producto solo pueden ser `DataMatrix`, `EAN` o `CODE-128`; nunca QR, UPC ni otras simbologías prohibidas. Los códigos `CODE-128` y `DataMatrix` se filtran mediante `isProductCode`: solo se aceptan los que contienen un GTIN válido o contenido GS1 parseable; las etiquetas de envío/tracking y DataMatrix no-GS1 se excluyen. Los `EAN` pasan sin filtro.
7. **Clasificación de errores:** solo `CaptureException` se etiqueta como `capture_failed`; cualquier otro fallo se etiqueta como `processing_failed`. Un `orders.json` inválido se detecta al construir el repositorio y se trata como `configuration_error` (exit 2).

## 5. Criterios de Aceptación
1. **Ejecución exitosa de extremo a extremo:** Al procesar `sample_005.jpg` con un pedido válido, devuelve `isSuccess === true`, `validationReport->status === ValidationStatus::VALID` y persiste 1 línea en el logger de auditoría.
2. **Resiliencia ante fallo de extracción:** Si `CodeExtractorInterface` lanza `OrderCodeNotFoundException` en un target, el comando no propaga excepción no capturada; devuelve `isSuccess === false`, `errorMessage` poblado y registra la entrada fallida en `AuditLoggerInterface`.
3. **Salida CLI en formato JSON (`--format=json`):** Ejecutar `scan:process sample_005.jpg --format=json` emite una cadena JSON decodificable sin texto extra en stdout y devuelve código de salida `0` si el pedido es válido.
4. **Suite E2E sobre las 25 muestras reales:** Ejecutar `php bin/console scan:process` en modo offline procesa las 25 imágenes (18 pedidos), genera 25 entradas en el fichero de auditoría y produce el informe consolidado. `ScanProcessTest` usa `--reference-date=2026-12-15` para tests deterministas independientes del reloj real. Las 9 muestras originales (`sample_001`–`sample_009`): 5 `valid`, 4 `invalid`. Las 16 muestras adicionales (`sample_4451`–`sample_4475`): 8 `valid`, 8 `invalid`. Total: 13 `valid`, 12 `invalid`.
5. **Exit codes:** `0` si todas las capturas son válidas, `1` si alguna es inválida o falla, `2` para formato inválido o `--config-dir` inválido.
6. **Cobertura actual:** `tests/Integration/Console/ScanProcessTest.php` cubre la salida JSON individual de `sample_005.jpg` y el procesamiento en lote de las 25 muestras (13 valid, 12 invalid).
