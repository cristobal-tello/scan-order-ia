# AGENTS.md - Scan Order IA (PoC)

## 1. Propósito del Proyecto
Prueba de Concepto (PoC) en PHP 8.1+ para el reconocimiento automático de códigos de barras 1D y códigos 2D (Data Matrix; el cliente los llama «QR» por error) en capturas de encuadre fijo, extracción estructurada de atributos de producto (SKU, lote/serie, fechas de fabricación y caducidad) mediante decodificación determinista + IA, y validación contra un pedido de referencia.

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
  - La decodificación determinista combina `ZbarBarcodeDecoder` (1D/QR con `zbarimg`, pasada completa + bandas) y `DmtxBarcodeDecoder` (Data Matrix con `dmtxread`, rejilla `decoder.data_matrix_scan_gap`) a través de `CompositeBarcodeDecoder`, que agrega y deduplica por `(symbology, data)`. La región de pedido se decodifica solo con `zbarimg`.
  - La captura de imágenes depende exclusivamente de `ScanOrderIa\Capture\ImageSourceInterface`.
  - La captura en lote depende opcionalmente de `ScanOrderIa\Capture\BatchImageSourceInterface` (solo la implementan fuentes capaces de enumerar imágenes, como `FilesystemImageSource`). Los nombres sueltos de archivo se resuelven contra el `inputDirectory`.
  - La extracción de códigos depende de `ScanOrderIa\Extraction\CodeExtractorInterface`. La IA se puede desactivar con `ai.enabled: false`; en ese caso se usa `Gs1DeterministicParser`, que interpreta GS1 element strings (`(01)`, `(10)`, `(11)`, `(17)`, `(21)`) sin red, valida el dígito de control GTIN y agrupa por GTIN+lote (spec `002c-gs1-deterministic-parser.md`). `GeminiSemanticParser` soporta los proveedores `gemini` (Developer API) y `vertex` (Vertex AI), con `ai.project`/`ai.location` o `GEMINI_PROJECT_ID`/`GEMINI_LOCATION`, resolución alta y un reintento ante errores de transporte. `SemanticParserInterface::isAiBacked()` distingue ambos modos para `aiInvoked`.
  - La consulta de pedidos depende de `ScanOrderIa\Validation\OrderRepositoryInterface`.
  - El cruce de pedido se realiza en `ScanOrderIa\Validation\OrderValidator`, que canonicaliza los SKU numéricos con `ScanOrderIa\Validation\SkuNormalizer` (longitudes GTIN 8/12/13/14 → GTIN-14). El fixture `tests/fixtures/orders.json` es la fuente maestra de pedidos de la PoC y `tests/fixtures/ground_truth/README.md` documenta el mapeo con las muestras.
  - La auditoría depende de `ScanOrderIa\Telemetry\AuditLoggerInterface`. `JsonLinesAuditLogger` escribe JSONL según `config/logging.json`; `NullAuditLogger` se usa cuando `enabled: false`.
  - El orquestador vive en `ScanOrderIa\Application\ProcessCaptureUseCase` y la CLI en `ScanOrderIa\Console\ProcessCaptureCommand` + `bin/console` (`make console ARGS="..."`).
- **Encuadre fijo (Regiones de Interés - ROI):**
  - El código de barras del número de pedido siempre se ubica en el cuadrante superior derecho.
  - Los códigos (barras 1D y/o Data Matrix) de los productos se ubican secuencialmente desde el lado superior izquierdo hacia abajo y derecha.
  - Estas coordenadas porcentuales deben ser configurables y nunca estar hardcodeadas en el dominio.

## 4. Estándares de Calidad
- **Estilo:** PSR-12 verificado con `php-cs-fixer`.
- **Análisis estático:** `phpstan` en nivel 9 (`max`). Prohibido usar `@phpstan-ignore` sin justificación documentada.
- **Testing:** `phpunit` 10.5+. Priorizar escribir el código correcto sin depender de ejecutar tests para validar. Solo ejecutar tests cuando sea estrictamente imprescindible y, en ese caso, el mínimo posible (un solo archivo de test, nunca suites). Si el cambio afecta a tests de integración pesados (imágenes reales, `dmtxread`, `zbarimg`), preguntar al usuario antes de ejecutarlos. Las 6 imágenes de muestra en `tests/fixtures/samples/` actúan como suite de regresión obligatoria (`sample_001`–`sample_003` originales + `sample_004`–`sample_006` añadidas por el cliente en la Fase 3). El E2E offline usa `ai.enabled: false` y `ai.fallback_only: true` con el parser GS1 determinista, sin red; el decoder compuesto lee los Data Matrix de `sample_002`, `sample_005` y `sample_006`, mientras `sample_003` sigue pendiente de preprocesado o del respaldo de la IA. La validación híbrida real con Vertex AI (`gemini-3.8-flash`) se documenta en `plans/fase-4-validacion-hibrida.md`; sus resultados se obtuvieron el 2026-12-14 y no forman parte de `make check`.
- **Configuración:** `config/devices.json`, `config/extraction.json`, `config/logging.json` y, si existe, `{config-dir}/orders.json`; en su defecto, `tests/fixtures/orders.json`. `config/extraction.json` usa `ai.provider: "vertex"`, `ai.model: "gemini-3.8-flash"` y `ai.location: "global"`; el proyecto real se toma de `GEMINI_PROJECT_ID` (nunca se commitea). `var/log/` está ignorado por Git.

## 5. Convenciones de Nomenclatura
- Namespace raíz: `ScanOrderIa\` mapeado a `src/`.
- Namespace de tests: `ScanOrderIa\Tests\` mapeado a `tests/`.
- Idioma del código (clases, métodos, variables, commits): **Inglés**.
- Idioma de documentación (`specs/`, `AGENTS.md`): **Español**.

## 6. Estado de las Fases
> El campo `Fase` de cada spec identifica la fase de módulo (0–5), no la fase de proyecto.
- **Fase 3 (cerrada en modo offline):** Validación, Telemetría, Orquestador y CLI implementados y verificados con `make check`. El E2E de las 6 muestras se ejecuta con `ai.enabled: false` y `ai.fallback_only: true`; con el decoder compuesto (`zbarimg` + `dmtxread`) se decodifican de forma determinista `sample_001`, `sample_002`, `sample_005` y `sample_006`. Incluye el paso adicional de reconciliación con datos de producción (ver `plans/fase-3-equipo-a-validacion.md` §10).
- **Fase 4 (validación híbrida ejecutada):** proveedor Vertex AI (`gemini-3.8-flash`) integrado y probado contra las 6 muestras con red y clave real. `SkuNormalizer` canonicaliza GTIN-8/12/13/14 a GTIN-14 en repositorio, validador y auditoría. `orders.json` y la ground truth se reconciliaron con las etiquetas GS1 y la salida real del modelo: `sample_001`–`sample_003`, `sample_005` y `sample_006` validan; `sample_004` falla en extracción por diseño. La ejecución híbrida no forma parte de `make check`. Pendiente para el cierre definitivo: sustituir la ground truth por los datos del programa de producción cuando lleguen y cerrar las decisiones de negocio de `plans/fase-4-validacion-hibrida.md` §6. Plan: `plans/fase-4-validacion-hibrida.md`.
- **Cobertura CLI:** `tests/Unit/Console/ProcessCaptureCommandTest.php` cubre exit codes, JSON, tabla, lote y ayuda; `--config-dir` inexistente se cubre también en `tests/Integration/Console/ScanProcessTest.php`.
