# Especificación 003: Motor de Validación de Pedidos e Inventario

- **Estado:** Implementado / Verificado en integración y en modo offline. Incluye reconciliación con datos de producción.
- **Fase:** 3
- **Módulo:** `ScanOrderIa\Validation`
- **Depende de:** `ScanOrderIa\Extraction\ExtractionResult` y `Gs1DeterministicParser` (Spec 002)

## 1. Objetivo
Cruzar la información extraída de la fotografía (`ExtractionResult`: número de pedido y códigos crudos de producto) contra los datos maestros del pedido esperado (`ExpectedOrder`), determinando si el conjunto de productos fotografiados coincide exactamente con el pedido, o detallando las discrepancias detectadas (productos faltantes, productos sobrantes, lotes incorrectos o artículos caducados).

`OrderValidator` es también el responsable de interpretar los códigos crudos: llama a `Gs1DeterministicParser` sobre `ExtractionResult::$productCodes` para obtener `list<ExtractedProduct>` antes de cruzar el pedido.

> **Regla de simbologías y proximidad:** la validación solo consume códigos de producto `DataMatrix`, `EAN` (`EAN-13`/`EAN-8`) y `CODE-128`; QR, UPC y cualquier otra simbología están prohibidos y no deben llegar en `productCodes`. El `CODE-39` se usa exclusivamente para identificar el pedido en Extracción. En cada caja, el `DataMatrix` y el `EAN` del mismo producto están siempre físicamente próximos entre sí; esta invariante es la base para asociar lote/caducidad al GTIN del EAN cuando el Data Matrix no incluye `(01)`.

## 2. Requisitos Funcionales
1. **Desacoplamiento de la fuente de pedidos (`OrderRepositoryInterface`):**
   - El motor de validación no debe acoplarse a una base de datos concreta ni a un ERP específico.
   - En esta Prueba de Concepto (PoC), la implementación será `JsonOrderRepository`, que lee los pedidos desde un archivo JSON (`orders.json` en el directorio de configuración; `config/orders.json` por defecto), dejando preparada la interfaz para conectarse en el futuro a la API o base de datos del sistema de inventario del cliente. Los tests copian `tests/fixtures/orders.json` a un directorio temporal.
2. **Interpretación de códigos crudos de producto:**
   - Antes de validar, `OrderValidator` ejecuta `Gs1DeterministicParser::parseProducts($extractionResult->productCodes)`.
   - Solo se aceptan códigos de producto `DataMatrix`, `EAN` (`EAN-13`/`EAN-8`) y `CODE-128`; cualquier otra simbología está prohibida y se ignora o rechaza según el contrato de Extracción.
   - Si el parser devuelve productos, se usan como `extractedProducts`.
   - Si el parser devuelve `[]`, se construye un `ExtractedProduct` por cada código crudo usando `data` como `sku` y `[$code]` como `rawCodes`.
   - Esta interpretación es siempre determinista y no realiza llamadas de red.
3. **Validación de existencia del pedido:**
   - Buscar el `orderNumber` (extraído del código de barras superior derecho) en `OrderRepositoryInterface`.
   - Si el pedido no existe, el resultado debe reflejar el estado `ORDER_NOT_FOUND` sin lanzar excepciones no controladas.
4. **Cotejo de líneas y cantidades por SKU:**
   - Agrupar los `ExtractedProduct` por su `sku` normalizado para calcular las unidades detectadas de cada artículo en la captura (por si aparecen varias unidades físicas de un mismo SKU).
   - Comparar contra las líneas esperadas del pedido (`ExpectedOrderLine`):
     - **Coincidencia exacta:** Todos los SKUs y cantidades coinciden.
     - **Faltantes (`MISSING_PRODUCT`):** Algún SKU del pedido no aparece en la foto o tiene menos unidades de las solicitadas.
     - **Sobrantes / No esperados (`UNEXPECTED_PRODUCT`):** Aparece un SKU que no pertenece al pedido o con más unidades de las solicitadas.
     - **Cantidad distinta (`QUANTITY_MISMATCH`):** El SKU existe en ambos lados pero el número de unidades difiere (de menos o de más).
5. **Control de lote y caducidad (Trazabilidad):**
   - Si una línea del pedido exige un lote específico (`expectedBatch`), verificar que todas las unidades del SKU lo cumplen (`BATCH_MISMATCH` si alguna difiere o no tiene lote).
   - Si el producto extraído incluye `expirationDate`, comprobar que no sea anterior a la fecha de referencia de validación (`referenceDate`). Si está caducado, marcar la incidencia `EXPIRED_PRODUCT`.
6. **Estado global determinista (`ValidationStatus`):**
   - El informe final (`ValidationReport`) debe emitir un estado global (`VALID` únicamente cuando no existe ninguna discrepancia; `INVALID` en cualquier otro caso, acompañado de la lista tipada de discrepancias).

## 3. Contrato Técnico (Interfaces, Config y DTOs)

### 3.1. Esquema de Datos de Pedidos (`config/orders.json`)
```json
{
    "orders": {
        "265495312": {
            "order_number": "265495312",
            "customer_reference": "SAMPLE-001",
            "lines": [
                {
                    "sku": "00730822254878",
                    "quantity": 3,
                    "expected_batch": "C4101956",
                    "expected_expiration_date": "2033-05-31",
                    "expected_manufacturing_date": "2026-06-06"
                }
            ]
        }
    }
}
```

> El fixture `tests/fixtures/orders.json` contiene 18 pedidos que cubren las 25 muestras de `tests/fixtures/samples/`. Los batch values de las 9 órdenes originales están curados para coincidir con la salida del parser GS1 (sin sufijo AI 8014). Los pedidos con SKU duplicado con distintos lotes (ej. `262160459`) usan `expected_batch: null` para evitar falsos `BATCH_MISMATCH`.

### 3.2. Contratos PHP (namespace `ScanOrderIa\Validation`)

**`ValidationStatus`** (Enum string):
- `case VALID = 'valid';`
- `case INVALID = 'invalid';`

**`DiscrepancyType`** (Enum string):
- `case ORDER_NOT_FOUND = 'order_not_found';`
- `case MISSING_PRODUCT = 'missing_product';`
- `case UNEXPECTED_PRODUCT = 'unexpected_product';`
- `case QUANTITY_MISMATCH = 'quantity_mismatch';`
- `case BATCH_MISMATCH = 'batch_mismatch';`
- `case EXPIRED_PRODUCT = 'expired_product';`

**`ExpectedOrderLine`** (DTO `final class` con propiedades `readonly`):
- `public string $sku`
- `public int $quantity`
- `public ?string $expectedBatch`
- `public ?string $expectedExpirationDate` (formato `YYYY-MM-DD` o `null`)
- `public ?string $expectedManufacturingDate` (formato `YYYY-MM-DD` o `null`)

**`ExpectedOrder`** (DTO `final class` con propiedades `readonly`):
- `public string $orderNumber`
- `public array $lines` (`list<ExpectedOrderLine>`)

**`ValidationDiscrepancy`** (DTO `final class` con propiedades `readonly`):
- `public DiscrepancyType $type`
- `public ?string $sku`
- `public string $message`
- `public array $context` (`array<string, scalar|null>`, ej. `['expected' => 2, 'actual' => 1]`)

**`ValidationReport`** (DTO `final class` con propiedades `readonly`):
- `public string $orderNumber`
- `public ValidationStatus $status`
- `public bool $isValid`
- `public array $extractedProducts` (`list<ExtractedProduct>`)
- `public array $discrepancies` (`list<ValidationDiscrepancy>`)
- `public \DateTimeImmutable $validatedAt`
- `public int $expectedUnits` (suma de cantidades esperadas del pedido; `0` si el pedido no existe)
- `public int $matchedUnits` (unidades detectadas que coinciden en SKU, lote exigido y no están caducadas, hasta el máximo esperado por línea)
- `public ?ExpectedOrder $expectedOrder` (pedido consultado; `null` si no existe)

**`OrderRepositoryInterface`:**
- `public function findByOrderNumber(string $orderNumber): ?ExpectedOrder;`

**`OrderValidatorInterface`:**
- `public function validate(ExtractionResult $extractionResult, ?\DateTimeImmutable $referenceDate = null): ValidationReport;`

**`OrderValidator`** (implementación `final class`):
- Constructor: `OrderRepositoryInterface $orderRepository`, `Gs1DeterministicParser $productParser = new Gs1DeterministicParser()`.
- Flujo: parsea `productCodes` con `Gs1DeterministicParser`; si devuelve `[]`, usa el fallback de SKU crudo; busca el pedido; cruza líneas, lotes y caducidad; devuelve `ValidationReport`.

**`SkuNormalizer`** (utilidad `final class`):
- `public static function normalize(string $value): string`
- Aplica `strtoupper(trim())`. Si el resultado es numérico y su longitud es `8`, `12`, `13` o `14`, lo rellena con ceros a la izquierda hasta `14` (GTIN-14). En cualquier otro caso, devuelve el valor normalizado sin cambios.
- No valida el dígito de control: esa comprobación se hace en el parser GS1 (`Gs1ElementStringParser`), para no alterar SKUs internos numéricos que no sean GTIN.

## 4. Manejo de Errores y Casos Borde
- **Normalización de claves:** La comparación de `orderNumber`, `sku` y `batch` debe ignorar espacios en blanco laterales (`trim`) y ser insensible a mayúsculas/minúsculas (`strtoupper`) para evitar falsos negativos por diferencias de formato entre códigos de barras y ERP.
- **Canonicalización GTIN:** los SKU numéricos con longitud GTIN estándar (`8`, `12`, `13` o `14`) se normalizan a GTIN-14 con ceros a la izquierda antes de comparar. Sin esta regla, un EAN-13 devuelto por el decodificador no coincide con el GTIN-14 del pedido y produce falsos `MISSING_PRODUCT`/`UNEXPECTED_PRODUCT`. Esta regla se aplica solo a SKU; `orderNumber` y `batch` mantienen `strtoupper(trim(...))` para no alterar códigos internos numéricos.
- **Múltiples discrepancias simultáneas:** El validador no debe detenerse en el primer error; debe evaluar todas las líneas y devolver la lista completa de discrepancias en un único `ValidationReport`.

### 4.1. Decisiones de interpretación

1. **SKU ausente vs. cantidad distinta:**
   - SKU esperado que no aparece en la captura => `MISSING_PRODUCT`.
   - SKU detectado que no pertenece al pedido => `UNEXPECTED_PRODUCT`.
   - SKU presente en ambos lados con cantidad distinta (de menos **o** de más) => `QUANTITY_MISMATCH` con contexto `['expected' => n, 'actual' => m]`.
2. **Lotes:** solo se comprueban si `expectedBatch !== null`. Se comparan todas las unidades detectadas de ese SKU; si alguna no coincide (incluido lote `null`), se emite **una** discrepancia `BATCH_MISMATCH` por SKU con el lote esperado y los detectados en `context`.
3. **Caducidad:** comparación por fecha (`Y-m-d`), sin horas. `expirationDate < referenceDate` => `EXPIRED_PRODUCT`; el mismo día no está caducado. Una fecha con formato inválido se ignora (se trata como metadato ausente).
4. **Normalización:** `orderNumber`, `sku` y `batch` se comparan con `strtoupper(trim(...))`. La agrupación usa la clave normalizada, pero el informe conserva los `ExtractedProduct` originales y su orden.
5. **Orden determinista del informe:** primero `ORDER_NOT_FOUND` (si aplica), después las líneas del pedido en su orden, después los SKU sobrantes ordenados alfabéticamente.
6. **Líneas duplicadas:** un pedido con el mismo SKU repetido (normalizado) o dos pedidos cuya clave normalizada coincida se considera fixture inválido y lanza `OrderRepositoryException`.
7. **Productos no interpretables:** si `ExtractionResult::$productCodes` está vacío o el parser no reconoce GS1, se usa el fallback de SKU crudo. Un código de producto sin GS1 (p. ej. un EAN-13 plano) se compara por su dato normalizado con `SkuNormalizer`.
8. **Canonicalización GTIN:** se aplica de forma consistente en repositorio, validador y auditoría.
9. **Simbologías prohibidas y proximidad:** QR, UPC y cualquier simbología distinta de `DataMatrix`/`EAN`/`CODE-128` no se interpretan como producto. Cuando un `DataMatrix` aporta lote/caducidad sin `(01)` GTIN, su asociación con el `EAN` debe basarse en la proximidad espacial de ambos códigos dentro de la misma caja.

## 5. Criterios de Aceptación
1. **Pedido 100% válido:** Todos los SKUs, cantidades y lotes coinciden y ningún producto está caducado. Devuelve `status === ValidationStatus::VALID`, `isValid === true` y `discrepancies === []`.
2. **Pedido inexistente:** `findByOrderNumber()` devuelve `null`. Devuelve `ValidationStatus::INVALID` con una única discrepancia de tipo `DiscrepancyType::ORDER_NOT_FOUND`.
3. **Producto faltante y sobrante en la misma captura:** El pedido espera `[SKU-A (x1), SKU-B (x1)]` pero la foto contiene `[SKU-A (x1), SKU-C (x1)]`. Devuelve `INVALID` con dos discrepancias: `MISSING_PRODUCT` (SKU-B) y `UNEXPECTED_PRODUCT` (SKU-C).
4. **Discrepancia de cantidad:** El pedido espera 2 unidades de SKU-A y solo se detecta 1. Devuelve `INVALID` con `QUANTITY_MISMATCH` (`expected: 2, actual: 1`).
5. **Producto caducado:** El producto tiene `expirationDate = '2026-01-15'` y `referenceDate = '2026-12-13'`. Devuelve `INVALID` con `EXPIRED_PRODUCT` para ese SKU.
6. **Integración con el parser GS1:** Un `ExtractionResult` con códigos GS1 crudos produce los `ExtractedProduct` esperados (SKU GTIN-14, lote, fechas); si los códigos no son GS1, el validador usa el dato crudo como SKU.
7. **Validación integral E2E sobre las 25 muestras:** Al ejecutar el flujo completo desde las 25 imágenes de muestra con `--reference-date=2026-12-15` contra el `orders.json` del `configDir` (18 pedidos), los informes generados se comparan con los resultados esperados documentados en `tests/fixtures/ground_truth/README.md`. Las 9 muestras originales: 5 `valid`, 4 `invalid`, 0 `extraction_failed`. Las 16 muestras adicionales: 8 `valid`, 8 `invalid`, 0 `extraction_failed`. Total: 13 `valid`, 12 `invalid`.
8. **Canonicalización GTIN:** un SKU EAN-13 extraído de la captura coincide con una línea GTIN-14 del pedido, y viceversa, sin generar `MISSING_PRODUCT` ni `UNEXPECTED_PRODUCT`.
