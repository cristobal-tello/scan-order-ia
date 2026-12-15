# Especificación 004: Registro de Auditoría y Métricas por Captura (Logging)

- **Estado:** Implementado / Verificado en modo offline. La captura de métricas con Gemini real se completa en la Fase 4 (ver `plans/fase-4-validacion-hibrida.md`).
- **Fase:** 4
- **Módulo:** `ScanOrderIa\Telemetry`
- **Depende de:** `CapturedImage` (Spec 001), `ExtractionResult` (Spec 002), `ValidationReport` (Spec 003)

## 1. Objetivo
Registrar por cada fotografía procesada un log estructurado (JSON Lines + salida legible opcional) que cuantifique el porcentaje de éxito en la lectura de códigos de barras 1D y 2D (Data Matrix), el porcentaje de éxito en la identificación y cuadre de productos, los tiempos de procesamiento por fase y cualquier indicador relevante para evaluar la viabilidad técnica de la Prueba de Concepto (PoC).

## 2. Requisitos Funcionales
1. **Generación de un registro único por captura (`CaptureAuditLog`):**
   - Cada ejecución sobre una imagen debe generar una entrada de log identificada por un `executionId` único (UUID o hash temporal), marca de tiempo ISO-8601, ruta/nombre del archivo de imagen y dispositivo origen.
2. **Cálculo de porcentajes de éxito (`MetricsCalculator`):**
   - **Éxito de lectura determinista de códigos (`deterministicReadRate`):** (Unidades leídas por el decoder determinista (`zbarimg` + `dmtxread`) / Total de unidades consolidadas en la captura) * 100. La unidad de pedido cuenta 1; cada producto consolidado cuenta 1, tenga o no código determinista. Si no hay unidades, `0.0`.
   - **Éxito híbrido de lectura de códigos (`hybridReadRate`):** (Total de unidades consolidadas / Total de unidades detectadas) * 100. En la PoC se aproxima a `100.0` cuando hay al menos una unidad consolidada y `0.0` cuando no hay ninguna.
   - **Éxito de identificación de productos (`productIdentificationRate`):** (`ValidationReport::$matchedUnits` / `ValidationReport::$expectedUnits`) * 100. Si el pedido no existe (`ORDER_NOT_FOUND`) o no hay unidades esperadas, se registra `0.0`.
   - **Completitud de metadatos por producto (`attributeCompletenessRate`):** media de campos opcionales extraídos (`batchOrSerial`, `manufacturingDate`, `expirationDate`) sobre los productos identificados, expresada en porcentaje. Sin productos, `0.0`.
3. **Desglose por código y por producto:**
   - **Por código:** Simbología (`CODE-128`, `DataMatrix`, `QR-Code`, etc.), valor crudo, origen de lectura (`zbarimg`, `dmtxread` o `ai_visual`), zona (`order` vs `products`) y estado (`decoded` / `rescued`).
   - **Por producto:** SKU, cantidad detectada vs. esperada, estado de coincidencia (`matched`, `missing`, `unexpected`, `quantity_mismatch`, `expired`, `batch_mismatch`) y porcentaje de campos de trazabilidad recuperados.
4. **Datos adicionales de telemetría para la PoC:**
   - Latencia desglosada en milisegundos: `captureMs`, `cropMs`, `zbarMs`, `aiMs`, `validationMs` y `totalMs`.
   - Indicadores de uso de IA: `aiInvoked` (`bool`), `aiModel` (`string|null`), `visualFallbackUsed` (`bool`).
   - Metadatos de imagen: dimensiones en píxeles (`width` x `height`) y formato MIME.
5. **Persistencia configurable (`config/logging.json`):**
   - Escritura en archivo en formato JSON Lines (`.jsonl`) (una línea JSON válida por captura en `var/log/scan_audit.jsonl`) para facilitar su posterior análisis estadístico o importación a Excel/BI, manteniendo rotación o append seguro.

## 3. Contrato Técnico (Interfaces, Config y DTOs)

### 3.1. Esquema de Configuración (`config/logging.json`)
```json
{
    "enabled": true,
    "channel": "jsonl",
    "file_path": "var/log/scan_audit.jsonl",
    "include_raw_codes": true
}
```

### 3.2. Contratos PHP (namespace `ScanOrderIa\Telemetry`)

**`StageTimings`** (DTO `final class` con propiedades `readonly`):
- `public float $captureMs`
- `public float $cropMs`
- `public float $zbarMs`
- `public float $aiMs`
- `public float $validationMs`
- `public float $totalMs`
- `public float $extractionMs` (tiempo total de Extracción; `cropMs`, `zbarMs` y `aiMs` quedan a `0.0` hasta que Extracción exponga instrumentación fina)
- `toArray(): array<string, float>`

**`BarcodeAuditEntry`** (DTO `final class` con propiedades `readonly`):
- `public string $region` (`"order"` o `"products"`)
- `public string $symbology`
- `public string $rawValue`
- `public string $source` (`"zbarimg"` para códigos 1D/QR, `"dmtxread"` para Data Matrix o `"ai_visual"` para productos rescatados por visión)
- `toArray(bool $includeRawCode = true): array<string, string>`

**`ProductAuditEntry`** (DTO `final class` con propiedades `readonly`):
- `public string $sku`
- `public int $detectedQuantity`
- `public int $expectedQuantity`
- `public float $matchPercentage`
- `public float $metadataCompletenessPercentage`
- `public string $status` (`matched`, `missing`, `unexpected`, `quantity_mismatch`, `expired`, `batch_mismatch`)
- `toArray(): array<string, int|float|string>`

**`CaptureAuditLog`** (DTO `final class` con propiedades `readonly`):
- `public string $executionId`
- `public \DateTimeImmutable $timestamp`
- `public string $imageFile`
- `public string $deviceName`
- `public ?string $orderNumber`
- `public string $overallStatus`
- `public float $deterministicBarcodeSuccessRate`
- `public float $hybridBarcodeSuccessRate`
- `public float $productSuccessRate`
- `public float $attributeCompletenessRate`
- `public bool $aiInvoked`
- `public ?string $aiModel`
- `public bool $visualFallbackUsed`
- `public array $barcodes` (`list<BarcodeAuditEntry>`)
- `public array $products` (`list<ProductAuditEntry>`)
- `public StageTimings $timings`
- `public ?int $imageWidth`
- `public ?int $imageHeight`
- `public ?string $imageMimeType`
- `toArray(bool $includeRawCodes = true): array<string, mixed>`

**`MetricsCalculator`** (servicio puro, sin dependencias de otros módulos):
- `percentage(int $part, int $total): float` (redondeo a 1 decimal, acotado a `[0.0, 100.0]`, `0.0` si `$total <= 0`)
- `average(array $values): float`
- `productAttributeCompleteness(?string $batchOrSerial, ?string $manufacturingDate, ?string $expirationDate): float`

**`LoggingConfig`** (config tipada):
- `public bool $enabled`
- `public string $channel` (solo `jsonl`)
- `public string $filePath`
- `public bool $includeRawCodes`
- `fromFile(string $path): self` / `fromArray(array $data): self`

**`CaptureAuditLogFactory`:**
- `create(CapturedImage $image, ?ExtractionResult $extraction, ?ValidationReport $validation, StageTimings $timings, ?string $errorMessage, ?string $aiModel = null): CaptureAuditLog`
- Genera `executionId` con `bin2hex(random_bytes(16))`, mapea códigos/productos y calcula las cuatro tasas.

**`AuditLoggerInterface`:**
- `public function log(CaptureAuditLog $entry): void;`

**`JsonLinesAuditLogger`** (adaptador): recibe `LoggingConfig` y escribe una línea JSON por entrada con `FILE_APPEND | LOCK_EX`.
**`NullAuditLogger`** (adaptador no-op): se usa cuando `enabled: false`; no crea ficheros.

## 4. Manejo de Errores y Casos Borde
- **Excepciones de dominio** bajo `ScanOrderIa\Telemetry\Exception`:
  - `AuditLogWriteException`: No se puede crear el directorio `var/log/` o escribir en el fichero de salida.
  - `InvalidLoggingConfigException`: Fichero `config/logging.json` inexistente, JSON corrupto, clave ausente, tipo incorrecto o canal no soportado.
- **Tolerancia a fallos parciales de extracción:** Si el flujo falla en la Fase 2 (ej. `OrderCodeNotFoundException` o `NoProductsDetectedException`), el orquestador debe capturar la excepción y registrar igualmente un `CaptureAuditLog` con `overallStatus = 'extraction_failed'`, las tasas en `0.0` y el motivo del fallo en los metadatos para que ninguna foto quede sin auditar.

### 4.1. Decisiones de interpretación (Fase 3)

1. **Procedencia de códigos:** `RawDecodedCode` no distingue origen. Se aproxima así: cada producto con `rawCodes !== []` cuenta como unidad determinista; cada producto con `rawCodes === []` se registra como código `AI_VISUAL` (`source: ai_visual`) y solo suma al total consolidado. Si un producto coincide con varios códigos crudos, sigue contando como una unidad.
2. **`aiInvoked`:** se toma de `ExtractionResult::$aiInvoked`, que `CodeExtractor` marca cuando invoca al parser semántico. `visualFallbackUsed` es `true` si al menos un producto no tiene `rawCodes`. `aiModel` solo se registra si `aiInvoked` es `true`; en modo determinista/offline queda `null`.
3. **`productSuccessRate`:** usa `matchedUnits / expectedUnits` calculados por `OrderValidator` (SKU correcto, lote exigido correcto y no caducado, hasta el máximo por línea). `ORDER_NOT_FOUND` y pedidos sin unidades => `0.0`.
4. **Completitud de atributos:** cada producto aporta `campos_presentes / 3` (`batchOrSerial`, `manufacturingDate`, `expirationDate`); los valores `null` o en blanco no cuentan. La tasa agregada es la media redondeada a 1 decimal.
5. **Dimensiones e imagen:** se obtienen con `getimagesize()` de forma best-effort; si el fichero no es una imagen legible, `imageWidth`/`imageHeight` quedan a `null` sin romper la auditoría.
6. **`extractionMs`:** mide la llamada completa a `CodeExtractorInterface::extract()`. `cropMs`, `zbarMs` y `aiMs` quedan a `0.0` como limitación documentada de la PoC.
7. **Persistencia:** `config/logging.json` decide `enabled`, `file_path` y `include_raw_codes`. Si `enabled: false`, se inyecta `NullAuditLogger` y no se escribe nada.

## 5. Criterios de Aceptación (Tests obligatorios)
1. **Cálculo de porcentaje con rescate visual de IA:** Si una foto tiene 1 código de pedido + 2 códigos de producto leídos por los decoders deterministas y 1 producto extra rescatado visualmente por Gemini (4 elementos en total, 3 deterministas), `deterministicBarcodeSuccessRate` es `75.0` y `hybridBarcodeSuccessRate` es `100.0`.
2. **Cálculo de porcentaje de productos frente al pedido:** Si un pedido espera 4 unidades totales y se validan correctamente 3, `productSuccessRate` es `75.0`.
3. **Log ante fallo de extracción:** Si una foto no tiene código de pedido, se escribe igualmente una entrada válida en `var/log/scan_audit.jsonl` con `overallStatus: "extraction_failed"` y `orderNumber: null`.
4. **Formato JSONL válido:** Tras procesar las 6 imágenes de muestra, el fichero de auditoría contiene exactamente 6 líneas, y cada línea es decodificable con `json_decode(..., JSON_THROW_ON_ERROR)`. En la Fase 3 se verifica con `ai.enabled: false`; la ejecución con Gemini real y sus tasas híbridas se comprueban en la Fase 4. *Nota: `sample_001`–`sample_003` son las originales; el cliente añadió `sample_004`–`sample_006` durante la Fase 3.*
5. **Tests unitarios obligatorios:** `MetricsCalculatorTest` (tasas 75/100, producto 3 de 4, sin división por cero, completitud), `LoggingConfigTest` (config real y errores), `JsonLinesAuditLoggerTest` (append, tipos, unicode, `include_raw_codes`) y `CaptureAuditLogFactoryTest` (mapeo válido, fallo de extracción, IDs únicos, producto faltante).
6. **E2E offline del CLI:** con `ai.enabled: false` y `ai.fallback_only: true`, `scan:process` procesa las 6 muestras sin red, escribe 6 líneas y devuelve exit code `1` si alguna falla.

## 6. Orden actualizado de ejecución
- Actualizar `AGENTS.md`: Añadir `ScanOrderIa\Telemetry` en la sección de arquitectura y `specs/004-telemetry-logging.md` en la estructura.
- **Fase 0:** Levantar el entorno Docker (`Dockerfile`, `docker-compose.yml`, `Makefile`, `composer.json`, `phpstan.neon`, `.php-cs-fixer.dist.php`).
- **Fases 1 a 4:** Implementar tests y código módulo a módulo (Capture → Extraction → Validation → Telemetry) más el comando CLI final.
- **Estado Fase 3:** Telemetría implementada con `MetricsCalculator`, `LoggingConfig`, `CaptureAuditLogFactory`, `JsonLinesAuditLogger`, `NullAuditLogger`, `config/logging.json` y tests unitarios/integración. Verificado con `make check` en modo offline.
- **Estado Fase 4:** pendiente de ejecutar el flujo híbrido real y registrar las tasas con Gemini.
