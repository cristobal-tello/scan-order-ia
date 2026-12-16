# AGENTS.md - Scan Order IA (PoC)

## 1. Propósito del Proyecto
Prueba de Concepto (PoC) en PHP 8.1+ para el reconocimiento automático de códigos de barras 1D y códigos 2D (Data Matrix; el cliente los llama «QR» por error) en capturas de encuadre fijo, extracción estructurada de atributos de producto (SKU, lote/serie, fechas de fabricación y caducidad) mediante decodificación determinista, y validación contra un pedido de referencia.

## 2. Metodología: Spec-Driven Development (SDD)
Ninguna funcionalidad o clase de dominio debe implementarse sin su especificación previa aprobada en `specs/`.
1. **Especificar (`specs/NNN-nombre.md`):** Definir contratos, entradas, salidas, casos borde y criterios de aceptación.
2. **Tests de Aceptación / Fixtures (`tests/`):** Crear los tests y casos *Ground Truth* basados en las especificaciones antes de escribir la lógica.
3. **Implementar (`src/`):** Escribir el código mínimo y limpio que satisfaga la especificación.
4. **Verificar:** Ejecutar `make check` (tests + PHPStan + CS-Fixer). Una tarea no está terminada si falla alguna comprobación.

## 3. Reglas de Arquitectura y Código
- **Aislamiento total:** Todo comando PHP, Composer o herramienta CLI se ejecuta dentro del contenedor Docker mediante `Makefile`. Nunca asumir librerías instaladas en el host.
- **Tipado estricto:** `declare(strict_types=1);` obligatorio en todos los archivos PHP.
- **Inmutabilidad:** Los DTOs, Value Objects y resultados de extracción/validación deben ser inmutables (`final readonly` en PHP 8.2+ o clases `final` con propiedades `readonly` en PHP 8.1).
- **Puertos y Adaptadores:**
  - La captura de imágenes depende de `ScanOrderIa\Capture\ImageSourceInterface`, que expone `capture()`, `listImages()` y `getDeviceName()`. `FilesystemImageSource` enumera el directorio configurado y resuelve nombres sueltos de archivo contra su `inputDirectory`; `CameraImageSource` devuelve `[]` en `listImages()` y lanza `DeviceNotAvailableException` al capturar.
  - La extracción de códigos depende de `ScanOrderIa\Extraction\CodeExtractorInterface`. `CodeExtractor` recibe 4 params (cropper, decoder, orderValidator, orderRegion), recorta la región de pedido, valida el `CODE-39`, decodifica la imagen completa, aplica `removeSubstringCodes()` para deduplicar batch labels y devuelve los códigos de producto en crudo (`ExtractionResult::$productCodes`); no interpreta GS1 ni construye productos.
  - La decodificación determinista usa `ZxingBarcodeDecoder` (zxing-cpp via `bin/zxing-decode.py`), que lee CODE-39, CODE-128, EAN-13, DataMatrix y otros en una sola pasada. `PreprocessingBarcodeDecoder` lo envuelve como decorador: si la primera pasada devuelve `[]`, reintenta con mejora de contraste y umbral adaptativo de Imagick, mejorando la lectura en capturas con bajo contraste (`sample_004`, `sample_008`).
  - La interpretación estructurada es siempre determinista: `ScanOrderIa\Extraction\Gs1DeterministicParser` (con `Gs1ElementStringParser`) interpreta GS1 element strings (`(01)`, `(10)`, `(11)`, `(17)`, `(21)`), valida el dígito de control GTIN y agrupa por GTIN+lote. Lo invoca `OrderValidator`, no `CodeExtractor`.
  - La consulta de pedidos depende de `ScanOrderIa\Validation\OrderRepositoryInterface`. El cruce de pedido se realiza en `ScanOrderIa\Validation\OrderValidator`, que parsea los códigos crudos con `Gs1DeterministicParser` (y si no produce productos, usa el dato crudo como SKU) y canonicaliza los SKU numéricos con `ScanOrderIa\Validation\SkuNormalizer` (longitudes GTIN 8/12/13/14 -> GTIN-14). El fixture `tests/fixtures/orders.json` es la fuente maestra de pedidos de la PoC y `tests/fixtures/ground_truth/README.md` documenta el mapeo con las muestras.
  - La auditoría depende de `ScanOrderIa\Telemetry\AuditLoggerInterface`. `JsonLinesAuditLogger` escribe JSONL según `config/logging.json`; `NullAuditLogger` se usa cuando `enabled: false`. `CaptureAuditLogFactory` construye la entrada a partir del resultado de validación.
  - El comando `ScanOrderIa\Console\ProcessCaptureCommand` + `bin/console` (`make console ARGS="..."`) orquesta el pipeline completo (captura, extracción, validación y auditoría). El comando construye el grafo de dependencias en su constructor a partir de `configDir` o acepta las dependencias de dominio inyectadas; `bin/console` resuelve `--config-dir` antes de instanciarlo.
- **Encuadre fijo (Regiones de Interés - ROI):**
  - El código de barras del número de pedido siempre se ubica en el cuadrante superior derecho.
  - Los códigos (barras 1D y/o Data Matrix) de los productos se ubican secuencialmente desde el lado superior izquierdo hacia abajo y derecha.
  - Estas coordenadas porcentuales deben ser configurables y nunca estar hardcodeadas en el dominio.

## 4. Estándares de Calidad
- **Estilo:** PSR-12 verificado con `php-cs-fixer`.
- **Análisis estático:** `phpstan` en nivel 9 (`max`). Prohibido usar `@phpstan-ignore` sin justificación documentada.
- **Testing:** `phpunit` 10.5+. Priorizar escribir el código correcto sin depender de ejecutar tests para validar. Solo ejecutar tests cuando sea estrictamente imprescindible y, en ese caso, el mínimo posible (un solo archivo de test, nunca suites). Si el cambio afecta a tests de integración pesados (imágenes reales, zxing-cpp), preguntar al usuario antes de ejecutarlos. La suite actual se compone de 2 archivos de test en un único testsuite "Integration": `tests/Integration/Extraction/DeterministicRegressionTest.php` (8 tests) y `tests/Integration/Console/ScanProcessTest.php` (2 tests). No hay tests unitarios.
- **Muestras reales:** las 9 imágenes de `tests/fixtures/samples/` (`sample_001.jpg`-`sample_009.jpg`) son la suite de regresión obligatoria. El pipeline determinista no requiere red; `DeterministicRegressionTest` cubre `sample_001`-`sample_007` y `sample_009` (8 tests). `sample_008` no está cubierta por ese test. `ScanProcessTest` procesa las 9 muestras en lote y espera 2 `valid` / 7 `invalid` / 0 `extraction_failed`.
- **Configuración:** `config/devices.json`, `config/extraction.json`, `config/logging.json` y, si existe, `{config-dir}/orders.json`; en su defecto, `tests/fixtures/orders.json`. `var/log/` está ignorado por Git.

## 5. Convenciones de Nomenclatura
- Namespace raíz: `ScanOrderIa\` mapeado a `src/`.
- Namespace de tests: `ScanOrderIa\Tests\` mapeado a `tests/`.
- Idioma del código (clases, métodos, variables, commits): **Inglés**.
- Idioma de documentación (`specs/`, `AGENTS.md`): **Español**.

## 6. Estado de las Fases
> El campo `Fase` de cada spec identifica la fase de módulo (0-5), no la fase de proyecto.
- **Fase 3 (cerrada):** Validación, Telemetría, Orquestador y CLI implementados y verificados. El pipeline determinista procesa las 9 muestras sin red; 9/9 extraen código de pedido, 2 `valid` y 7 `invalid`. El decodificador es ZXing-C++ (vía `bin/zxing-decode.py`).
- **Fase 4 (cerrada):** `SkuNormalizer` implementado. Fixtures y ground truth reconciliados con datos de producción. La arquitectura vigente usa `Gs1DeterministicParser` para todo el parseo GS1.
- **Cobertura actual:** 10 tests en 2 archivos de integración. `ScanProcessTest` cubre la salida JSON individual, el procesamiento en lote de 9 muestras y la escritura de auditoría. `DeterministicRegressionTest` cubre el decodificado real de 8 muestras con zxing-cpp.
