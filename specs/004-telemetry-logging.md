# Especificación 004: Registro de Auditoría y Métricas por Captura (Logging)

- **Estado:** Borrador / Lista para implementar
- **Fase:** 4
- **Módulo:** `ScanOrderIa\Telemetry`
- **Depende de:** `CapturedImage` (Spec 001), `ExtractionResult` (Spec 002), `ValidationReport` (Spec 003)

## 1. Objetivo
Registrar por cada fotografía procesada un log estructurado (JSON Lines + salida legible opcional) que cuantifique el porcentaje de éxito en la lectura de códigos de barras/QR, el porcentaje de éxito en la identificación y cuadre de productos, los tiempos de procesamiento por fase y cualquier indicador relevante para evaluar la viabilidad técnica de la Prueba de Concepto (PoC).

## 2. Requisitos Funcionales
1. **Generación de un registro único por captura (`CaptureAuditLog`):**
   - Cada ejecución sobre una imagen debe generar una entrada de log identificada por un `executionId` único (UUID o hash temporal), marca de tiempo ISO-8601, ruta/nombre del archivo de imagen y dispositivo origen.
2. **Cálculo de porcentajes de éxito (`MetricsCalculator`):**
   - **Éxito de lectura determinista de códigos (`deterministicReadRate`):** (Códigos leídos por `zbarimg` / Total de códigos consolidados en la captura) * 100. Si no hay códigos, `0.0`.
   - **Éxito híbrido de lectura de códigos (`hybridReadRate`):** (Total de códigos consolidados tras librería + IA / Total de códigos esperados o detectados) * 100.
   - **Éxito de identificación de productos (`productIdentificationRate`):** (Productos extraídos válidos / Total de líneas o unidades esperadas en el pedido) * 100. Si el pedido no existe (`ORDER_NOT_FOUND`), este porcentaje se registra como `0.0` (o `null` si no hay pedido de referencia).
   - **Completitud de metadatos por producto (`attributeCompletenessRate`):** Porcentaje medio de campos opcionales extraídos (`batchOrSerial`, `manufacturingDate`, `expirationDate`) sobre los productos identificados.
3. **Desglose por código y por producto:**
   - **Por código:** Simbología (`CODE-128`, `QR-Code`, etc.), valor crudo, origen de lectura (`zbarimg` vs `gemini_visual_fallback`), zona (`order_region` vs `products_region`) y estado (`decoded` / `rescued`).
   - **Por producto:** SKU, cantidad detectada vs. esperada, estado de coincidencia (`matched`, `missing`, `unexpected`, `expired`, `batch_mismatch`) y porcentaje de campos de trazabilidad recuperados.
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

**`StageTimings`** (DTO `final readonly`):
- `public float $captureMs`
- `public float $cropMs`
- `public float $zbarMs`
- `public float $aiMs`
- `public float $validationMs`
- `public float $totalMs`

**`BarcodeAuditEntry`** (DTO `final readonly`):
- `public string $region` (`"order"` o `"products"`)
- `public string $symbology`
- `public string $rawValue`
- `public string $source` (`"zbarimg"` o `"ai_visual"`)

**`ProductAuditEntry`** (DTO `final readonly`):
- `public string $sku`
- `public int $detectedQuantity`
- `public int $expectedQuantity`
- `public float $matchPercentage`
- `public float $metadataCompletenessPercentage`
- `public string $status`

**`CaptureAuditLog`** (DTO `final readonly`):
- `public string $executionId`
- `public \DateTimeImmutable $timestamp`
- `public string $imageFile`
- `public string $deviceName`
- `public ?string $orderNumber`
- `public string $overallStatus`
- `public float $deterministicBarcodeSuccessRate`
- `public float $hybridBarcodeSuccessRate`
- `public float $productSuccessRate`
- `public bool $aiInvoked`
- `public bool $visualFallbackUsed`
- `public array $barcodes` (`list<BarcodeAuditEntry>`)
- `public array $products` (`list<ProductAuditEntry>`)
- `public StageTimings $timings`

**`AuditLoggerInterface`:**
- `public function log(CaptureAuditLog $entry): void;`

## 4. Manejo de Errores y Casos Borde
- **Excepciones de dominio** bajo `ScanOrderIa\Telemetry\Exception`:
  - `AuditLogWriteException`: No se puede crear el directorio `var/log/` o escribir en el fichero de salida.
- **Tolerancia a fallos parciales de extracción:** Si el flujo falla en la Fase 2 (ej. `OrderCodeNotFoundException` o `NoProductsDetectedException`), el orquestador debe capturar la excepción y registrar igualmente un `CaptureAuditLog` con `overallStatus = 'extraction_failed'`, las tasas en `0.0` y el motivo del fallo en los metadatos para que ninguna foto quede sin auditar.

## 5. Criterios de Aceptación (Tests obligatorios)
1. **Cálculo de porcentaje con rescate visual de IA:** Si una foto tiene 1 código de pedido + 2 códigos de producto leídos por `zbarimg` y 1 producto extra rescatado visualmente por Gemini (4 elementos en total, 3 por librería), `deterministicBarcodeSuccessRate` es `75.0` y `hybridBarcodeSuccessRate` es `100.0`.
2. **Cálculo de porcentaje de productos frente al pedido:** Si un pedido espera 4 unidades totales y se validan correctamente 3, `productSuccessRate` es `75.0`.
3. **Log ante fallo de extracción:** Si una foto no tiene código de pedido, se escribe igualmente una entrada válida en `var/log/scan_audit.jsonl` con `overallStatus: "extraction_failed"` y `orderNumber: null`.
4. **Formato JSONL válido:** Tras procesar las 3 imágenes de muestra, el fichero `var/log/scan_audit.jsonl` contiene exactamente 3 líneas, y cada línea es decodificable con `json_decode(..., JSON_THROW_ON_ERROR)`.

## 6. Orden actualizado de ejecución
- Actualizar `AGENTS.md`: Añadir `ScanOrderIa\Telemetry` en la sección de arquitectura y `specs/004-telemetry-logging.md` en la estructura.
- **Fase 0:** Levantar el entorno Docker (`Dockerfile`, `docker-compose.yml`, `Makefile`, `composer.json`, `phpstan.neon`, `.php-cs-fixer.dist.php`).
- **Fases 1 a 4:** Implementar tests y código módulo a módulo (Capture → Extraction → Validation → Telemetry) más el comando CLI final.
