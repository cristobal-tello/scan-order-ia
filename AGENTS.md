# AGENTS.md - Scan Order IA (PoC)

## 1. Propósito del Proyecto
Prueba de Concepto (PoC) en PHP 8.1+ para el reconocimiento automático del código de pedido `CODE-39` y de los códigos de producto `DataMatrix`, `EAN` y `CODE-128` (el cliente llama «QR» a los Data Matrix por error) en capturas de encuadre fijo, extracción estructurada de atributos de producto (SKU, lote/serie, fechas de fabricación y caducidad) mediante decodificación determinista, y validación contra un pedido de referencia. Los `CODE-128` se aceptan solo si contienen un GTIN válido o contenido GS1 parseable (filtro `isProductCode`); QR, UPC y cualquier otra simbología están prohibidos como códigos de producto.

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
- **Simbologías permitidas (regla de dominio):**
  - El número de pedido se lee exclusivamente como `CODE-39` en `order_region`.
  - Los códigos de producto se leen como `DataMatrix`, `EAN` (`EAN-13`/`EAN-8`) y `CODE-128`. Los `CODE-128` pasan por un filtro adicional (`isProductCode`): solo se aceptan los que contienen un GTIN válido o contenido GS1 parseable; las etiquetas de envío/tracking se excluyen.
  - QR, UPC y cualquier otra simbología están **prohibidos**: no se solicitan al decodificador, no se aceptan como códigos de producto y no deben aparecer en `productCodes`.
  - Cada producto muestra su `DataMatrix` y su `EAN` en la misma caja y físicamente próximos entre sí. Esta proximidad es una invariante de dominio del encuadre y la base para asociar espacialmente lote/caducidad al GTIN del producto.
- **Puertos y Adaptadores:**
  - La captura de imágenes depende de `ScanOrderIa\Capture\ImageSourceInterface`, que expone `capture()`, `listImages()` y `getDeviceName()`. `FilesystemImageSource` enumera el directorio configurado y resuelve nombres sueltos de archivo contra su `inputDirectory`; `CameraImageSource` devuelve `[]` en `listImages()` y lanza `DeviceNotAvailableException` al capturar.
  - La extracción de códigos depende de `ScanOrderIa\Extraction\CodeExtractorInterface`. `CodeExtractor` recibe 6 params (cropper, decoder, orderValidator:`OrderCodeValidatorInterface`, orderRegion, ?clock, productCodeFilter:`ProductCodeFilterInterface` = `Gs1ProductCodeFilter`), recorta la región de pedido, valida el `CODE-39` vía la interfaz, decodifica la imagen completa restringida a `Symbology::productFormats()` (`DataMatrix`/`EAN`/`CODE-128`), delega el filtrado de `CODE-128` al `ProductCodeFilterInterface` inyectado (la implementación por defecto `Gs1ProductCodeFilter` usa `Gs1ElementStringParser` para determinar si el contenido es GS1 o GTIN válido), aplica `removeSubstringCodes()` para deduplicar códigos contenidos en otro y devuelve los códigos de producto en crudo (`ExtractionResult::$productCodes`); no construye productos (eso lo hace `OrderValidator`).
  - La decodificación determinista usa `ZxingBarcodeDecoder` (zxing-cpp via `bin/zxing-decode.py`), que admite `CODE-39` (exclusivamente para el pedido), `DataMatrix`, `EAN-13`/`EAN-8` y `CODE-128` (para productos); rechaza cualquier formato prohibido como QR o UPC. El script admite `--formats` y `--preprocess`; con `--preprocess` ejecuta en paralelo la imagen original y una variante de umbral adaptativo rápido con PIL (`BoxBlur` + `ImageChops`), fusionando resultados deduplicados por `(symbology, data)`. `CodeExtractor` usa preprocesado y la simbología configurada del pedido en el recorte de pedido, y preprocesado restringido a `DataMatrix`/`EAN`/`CODE-128` en la imagen completa.
  - La interpretación estructurada es siempre determinista: `ScanOrderIa\Extraction\Gs1DeterministicParser` (con `Gs1ElementStringParser`) interpreta GS1 element strings — AIs de longitud fija: `(01)` GTIN, `(02)` Content GTIN, `(11)` fabricación, `(12)` vencimiento due, `(13)` envasado, `(15)` consumo preferente, `(16)` venta hasta, `(17)` caducidad, `(20)` variante; AIs de longitud variable: `(10)` lote, `(21)` serie — valida el dígito de control GTIN y agrupa por GTIN+lote. Los AIs `(02)`, `(12)`, `(16)` y `(20)` se parsean estructuralmente pero no se asignan a campos de salida. Lo invoca `OrderValidator`, no `CodeExtractor`.
  - La consulta de pedidos depende de `ScanOrderIa\Validation\OrderRepositoryInterface`. El cruce de pedido se realiza en `ScanOrderIa\Validation\OrderValidator`, que parsea los códigos crudos con `Gs1DeterministicParser` (y si no produce productos, usa el dato crudo como SKU) y canonicaliza los SKU numéricos con `ScanOrderIa\Validation\SkuNormalizer` (longitudes GTIN 8/12/13/14 -> GTIN-14). El fixture `tests/fixtures/orders.json` es la fuente maestra de pedidos de la PoC y `tests/fixtures/ground_truth/README.md` documenta el mapeo con las muestras.
  - La auditoría depende de `ScanOrderIa\Telemetry\AuditLoggerInterface`. `JsonLinesAuditLogger` escribe JSONL según `config/logging.json`; `NullAuditLogger` se usa cuando `enabled: false`. `CaptureAuditLogFactory` construye la entrada a partir del resultado de validación.
  - El comando `ScanOrderIa\Console\ProcessCaptureCommand` + `bin/console` (`make console ARGS="..."`) orquesta el pipeline completo (captura, extracción, validación y auditoría). El constructor acepta `?ClockInterface $clock` (`Psr\Clock\ClockInterface`, por defecto `SystemClock`), que se propaga a todos los servicios construidos por `buildServices()` para timestamps y como fallback de fecha de referencia. Opciones CLI: `--config-dir`/`-c` (directorio de configuración), `--format` (`table`|`json`), `--reference-date` (formato `Y-m-d`, override de la fecha de referencia del reloj para validación de prefijo de año y caducidad; útil para replay/debug y tests deterministas). El método privado `processTarget(?string $specificTarget, ?\DateTimeImmutable $referenceDate = null)` pasa `$referenceDate` a `extract()` y `validate()` como override. El comando construye el grafo de dependencias a partir de `configDir` o acepta las cuatro dependencias de dominio inyectadas; `bin/console` resuelve `--config-dir` antes de instanciarlo.
- **Encuadre fijo (Regiones de Interés - ROI):**
  - El código de barras del número de pedido siempre se ubica en el cuadrante superior derecho.
  - Los códigos de producto (`DataMatrix`, `EAN` y `CODE-128`) se ubican secuencialmente desde el lado superior izquierdo hacia abajo y derecha.
  - Dentro de cada caja de producto, el `DataMatrix` y el `EAN` están siempre próximos entre sí; no se asocian códigos de otras cajas ni etiquetas externas.
  - Estas coordenadas porcentuales deben ser configurables y nunca estar hardcodeadas en el dominio.

## 4. Estándares de Calidad
- **Estilo:** PSR-12 verificado con `php-cs-fixer`.
- **Análisis estático:** `phpstan` en nivel 9 (`max`). Prohibido usar `@phpstan-ignore` sin justificación documentada.
- **Testing:** `phpunit` 10.5+. Priorizar escribir el código correcto sin depender de ejecutar tests para validar. Solo ejecutar tests cuando sea estrictamente imprescindible y, en ese caso, el mínimo posible (un solo archivo de test, nunca suites). Si el cambio afecta a tests de integración pesados (imágenes reales, zxing-cpp), preguntar al usuario antes de ejecutarlos. La suite actual se compone de 2 archivos de test en un único testsuite "Integration": `tests/Integration/Extraction/DeterministicRegressionTest.php` (8 tests) y `tests/Integration/Console/ScanProcessTest.php` (2 tests). No hay tests unitarios.
- **Muestras reales:** las 9 imágenes de `tests/fixtures/samples/` (`sample_001.jpg`-`sample_009.jpg`) son la suite de regresión obligatoria. El pipeline determinista no requiere red; `DeterministicRegressionTest` cubre `sample_001`-`sample_007` y `sample_009` (8 tests). `sample_008` no está cubierta por ese test. `ScanProcessTest` procesa las 9 muestras en lote con `--reference-date=2026-12-15` y espera 5 `valid` / 4 `invalid` / 0 `extraction_failed`.
- **Configuración:** `config/devices.json`, `config/extraction.json`, `config/logging.json` y `{config-dir}/orders.json` (obligatorio; si no existe, el comando lanza error). `var/log/` está ignorado por Git.

## 5. Convenciones de Nomenclatura
- Namespace raíz: `ScanOrderIa\` mapeado a `src/`.
- Namespace de tests: `ScanOrderIa\Tests\` mapeado a `tests/`.
- Idioma del código (clases, métodos, variables, commits): **Inglés**.
- Idioma de documentación (`specs/`, `AGENTS.md`): **Español**.

## 6. Estado de las Fases
> El campo `Fase` de cada spec identifica la fase de módulo (0-5), no la fase de proyecto.
- **Fase 3 (cerrada):** Validación, Telemetría, Orquestador y CLI implementados y verificados. El pipeline determinista procesa las 9 muestras sin red; 9/9 extraen código de pedido, 5 `valid` y 4 `invalid` (con `--reference-date=2026-12-15`). El decodificador es ZXing-C++ (vía `bin/zxing-decode.py`).
- **Fase 4 (cerrada):** `SkuNormalizer` implementado. Fixtures y ground truth reconciliados con datos de producción. La arquitectura vigente usa `Gs1DeterministicParser` para todo el parseo GS1.
- **Cobertura actual:** 10 tests en 2 archivos de integración. `ScanProcessTest` cubre la salida JSON individual, el procesamiento en lote de 9 muestras y la escritura de auditoría. `DeterministicRegressionTest` cubre el decodificado real de 8 muestras con zxing-cpp.
