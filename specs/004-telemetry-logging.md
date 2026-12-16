# Especificación 004: Registro de Auditoría y Métricas por Captura (Logging)

- **Estado:** Implementado / Verificado en modo offline.
- **Fase:** 4
- **Módulo:** `ScanOrderIa\Telemetry`
- **Depende de:** `CapturedImage` (Spec 001), `ExtractionResult` (Spec 002), `ValidationReport` (Spec 003)

## 1. Objetivo
Registrar por cada fotografía procesada un log estructurado (JSON Lines + salida legible opcional) que cuantifique el porcentaje de éxito en la lectura de los códigos permitidos (`CODE-39` para el pedido; `DataMatrix`, `EAN` y `CODE-128` para productos), el porcentaje de éxito en la identificación y cuadre de productos, los tiempos de procesamiento por fase y cualquier indicador relevante para evaluar la viabilidad técnica de la Prueba de Concepto (PoC). QR, UPC y cualquier otra simbología están prohibidos y no deben registrarse como códigos leídos.

## 2. Requisitos Funcionales
1. **Generación de un registro único por captura (`CaptureAuditLog`):**
   - Cada ejecución sobre una imagen debe generar una entrada de log identificada por un `executionId` único (hex de 16 bytes aleatorios), marca de tiempo ISO-8601, nombre del archivo de imagen y dispositivo origen.
2. **Cálculo de porcentajes de éxito (`MetricsCalculator` / `CaptureAuditLogFactory`):**
   - **Éxito de lectura determinista de códigos (`deterministicBarcodeSuccessRate`):** (1 por la extracción + 1 por cada producto con `rawCodes !== []`) / total de unidades consolidadas * 100. El total consolidado es 1 (extracción) + número de productos extraídos. Si no hay unidades, `0.0`.
   - **Éxito híbrido de lectura de códigos (`hybridBarcodeSuccessRate`):** total consolidado / total consolidado * 100. En la PoC se aproxima a `100.0` cuando hay al menos una unidad consolidada y `0.0` cuando no hay ninguna.
   - **Éxito de identificación de productos (`productSuccessRate`):** (`ValidationReport::$matchedUnits` / `ValidationReport::$expectedUnits`) * 100. Si el pedido no existe (`ORDER_NOT_FOUND`) o no hay unidades esperadas, se registra `0.0`.
   - **Completitud de metadatos por producto (`attributeCompletenessRate`):** media de campos opcionales presentes (`batchOrSerial`, `manufacturingDate`, `expirationDate`) sobre los productos extraídos, expresada en porcentaje. Sin productos, `0.0`.
3. **Desglose por código y por producto:**
   - **Por código:** región (`order` o `products`), simbología permitida (`CODE-39` solo en `order`; `DataMatrix`, `EAN-13`, `EAN-8` o `CODE-128` en `products`), valor crudo y origen (`zxing` para todos los códigos deterministas). Nunca se registran simbologías prohibidas como QR o UPC.
   - **Por producto:** SKU, cantidad detectada vs. esperada, porcentaje de coincidencia, porcentaje de completitud de metadatos y estado (`matched`, `missing`, `unexpected`, `quantity_mismatch`, `expired`, `batch_mismatch`).
4. **Datos adicionales de telemetría para la PoC:**
   - Latencia desglosada en milisegundos: `captureMs`, `cropMs`, `zbarMs`, `validationMs`, `totalMs` y `extractionMs`.
   - Indicadores: `visualFallbackUsed` (`bool`), que es `true` si algún producto no tiene `rawCodes`.
   - Metadatos de imagen: dimensiones en píxeles (`width` x `height`) y formato MIME.
5. **Persistencia configurable (`config/logging.json`):**
   - Escritura en archivo en formato JSON Lines (`.jsonl`) (una línea JSON válida por captura en `var/log/scan_audit.jsonl`) para facilitar su posterior análisis estadístico o importación a Excel/BI, con append seguro y bloqueo.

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
- `public float $validationMs`
- `public float $totalMs`
- `public float $extractionMs` (tiempo total de Extracción; `cropMs` y `zbarMs` quedan a `0.0` hasta que Extracción exponga instrumentación fina)
- `toArray(): array<string, float>`

**`BarcodeAuditEntry`** (DTO `final class` con propiedades `readonly`):
- `public string $region` (`"order"` o `"products"`)
- `public string $symbology`
- `public string $rawValue`
- `public string $source` (`"zxing"` para todos los códigos)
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
- `public bool $visualFallbackUsed`
- `public array $barcodes` (`list<BarcodeAuditEntry>`)
- `public array $products` (`list<ProductAuditEntry>`)
- `public StageTimings $timings`
- `public float $attributeCompletenessRate = 0.0`
- `public ?int $imageWidth = null`
- `public ?int $imageHeight = null`
- `public ?string $imageMimeType = null`
- `public ?string $errorMessage = null` (motivo del fallo cuando `overallStatus === 'extraction_failed'`; `null` en capturas exitosas)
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
- `create(CapturedImage $image, ?ExtractionResult $extraction, ?ValidationReport $validation, StageTimings $timings, ?string $errorMessage): CaptureAuditLog`
- Genera `executionId` con `bin2hex(random_bytes(16))`, mapea códigos/productos y calcula las tasas. Los productos se toman de `$validation->extractedProducts`.

**`AuditLoggerInterface`:**
- `public function log(CaptureAuditLog $entry): void;`

**`JsonLinesAuditLogger`** (adaptador): recibe `LoggingConfig` y escribe una línea JSON por entrada con `FILE_APPEND | LOCK_EX`.
**`NullAuditLogger`** (adaptador no-op): se usa cuando `enabled: false`; no crea ficheros.

## 4. Manejo de Errores y Casos Borde
- **Tolerancia a fallos parciales de extracción:** Si el flujo falla en Extracción (`OrderCodeNotFoundException`, `DecoderExecutionException`), el orquestador captura la excepción y registra igualmente un `CaptureAuditLog` con `overallStatus = 'extraction_failed'`, tasas derivadas de la ausencia de productos y el motivo en `errorMessage`, para que ninguna foto quede sin auditar.

### 4.1. Decisiones de interpretación

1. **Procedencia de códigos:** `RawDecodedCode` no distingue origen. Se registra `zxing` como origen para todos los códigos.
2. **`visualFallbackUsed`:** es `true` si al menos un producto tiene `rawCodes === []`.
3. **`productSuccessRate`:** usa `matchedUnits / expectedUnits` calculados por `OrderValidator`. `ORDER_NOT_FOUND` y pedidos sin unidades => `0.0`.
4. **Completitud de atributos:** cada producto aporta `campos_presentes / 3` (`batchOrSerial`, `manufacturingDate`, `expirationDate`); los valores `null` o en blanco no cuentan. La tasa agregada es la media redondeada a 1 decimal.
5. **Dimensiones e imagen:** se obtienen con `getimagesize()` de forma best-effort; si el fichero no es una imagen legible, `imageWidth`/`imageHeight` quedan a `null` sin romper la auditoría.
6. **`extractionMs`:** mide la llamada completa a `CodeExtractorInterface::extract()`. `cropMs` y `zbarMs` quedan a `0.0` como limitación documentada de la PoC.
7. **Persistencia:** `config/logging.json` decide `enabled`, `file_path` y `include_raw_codes`. Si `enabled: false`, se inyecta `NullAuditLogger` y no se escribe nada.

## 5. Criterios de Aceptación
1. **Log ante fallo de extracción:** Si una foto no tiene código de pedido, se escribe igualmente una entrada válida en `var/log/scan_audit.jsonl` con `overallStatus: "extraction_failed"` y `orderNumber: null`.
2. **Formato JSONL válido:** Tras procesar las 9 imágenes de muestra, el fichero de auditoría contiene exactamente 9 líneas, y cada línea es decodificable con `json_decode(..., JSON_THROW_ON_ERROR)`. Se verifica en `tests/Integration/Console/ScanProcessTest.php`.
3. **E2E offline del CLI:** `scan:process` procesa las 9 muestras sin red, escribe 9 líneas JSONL válidas y devuelve exit code `1` si alguna no es válida.
