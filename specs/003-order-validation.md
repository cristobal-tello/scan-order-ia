# Especificación 003: Motor de Validación de Pedidos e Inventario

- **Estado:** Implementado / Verificado en unitarios y en modo offline. Incluye el paso adicional de reconciliación con datos de producción (Fase 3). Lo que no cubra producción se completa en la Fase 4 (ver `plans/fase-4-validacion-hibrida.md`).
- **Fase:** 3
- **Módulo:** `ScanOrderIa\Validation`
- **Depende de:** `ScanOrderIa\Extraction\ExtractionResult` (Spec 002)

## 1. Objetivo
Cruzar la información extraída de la fotografía (`ExtractionResult`: número de pedido y lista de productos identificados con su SKU, lote y fechas) contra los datos maestros del pedido esperado (`ExpectedOrder`), determinando si el conjunto de productos fotografiados coincide exactamente con el pedido, o detallando las discrepancias detectadas (productos faltantes, productos sobrantes o artículos caducados).

## 2. Requisitos Funcionales
1. **Desacoplamiento de la fuente de pedidos (`OrderRepositoryInterface`):**
   - El motor de validación no debe acoplarse a una base de datos concreta ni a un ERP específico.
   - En esta Prueba de Concepto (PoC), la implementación será `JsonOrderRepository`, que leerá los pedidos de prueba desde un archivo estructurado (`config/orders_mock.json` o `tests/fixtures/orders.json`), dejando preparada la interfaz para conectarse en el futuro a la API o base de datos del sistema de inventario del cliente.
2. **Validación de existencia del pedido:**
   - Buscar el `orderNumber` (extraído del código de barras superior derecho) en `OrderRepositoryInterface`.
   - Si el pedido no existe, el resultado debe reflejar el estado `ORDER_NOT_FOUND` sin lanzar excepciones no controladas.
3. **Cotejo de líneas y cantidades por SKU:**
   - Agrupar los `ExtractedProduct` por su `sku` para calcular las unidades detectadas de cada artículo en la captura (por si aparecen varias unidades físicas de un mismo SKU).
   - Comparar contra las líneas esperadas del pedido (`ExpectedOrderLine`):
     - **Coincidencia exacta:** Todos los SKUs y cantidades coinciden.
     - **Faltantes (`MISSING_ITEMS`):** Algún SKU del pedido no aparece en la foto o tiene menos unidades de las solicitadas.
     - **Sobrantes / No esperados (`UNEXPECTED_ITEMS`):** Aparece un SKU que no pertenece al pedido o con más unidades de las solicitadas.
4. **Control de lote y caducidad (Trazabilidad):**
   - Si una línea del pedido exige un lote específico (`expectedBatch`), verificar que el producto escaneado coincida con dicho lote (`BATCH_MISMATCH` si difiere).
   - Si el producto extraído incluye `expirationDate`, comprobar que no sea anterior a la fecha de referencia de validación (`referenceDate`). Si está caducado, marcar la incidencia `EXPIRED_PRODUCT`.
5. **Estado global determinista (`ValidationStatus`):**
   - El informe final (`ValidationReport`) debe emitir un estado global (`VALID` únicamente cuando no existe ninguna discrepancia ni alerta crítica; `INVALID` en cualquier otro caso, acompañado de la lista tipada de discrepancias).

## 3. Contrato Técnico (Interfaces, Config y DTOs)

### 3.1. Esquema de Datos de Pedidos Mock (`tests/fixtures/orders.json`)
```json
{
    "orders": {
        "ORD-2026-001": {
            "order_number": "ORD-2026-001",
            "customer_reference": "CLIENTE-A",
            "lines": [
                {
                    "sku": "SKU-1001",
                    "quantity": 1,
                    "expected_batch": null,
                    "expected_expiration_date": null,
                    "expected_manufacturing_date": null
                },
                {
                    "sku": "SKU-2045",
                    "quantity": 2,
                    "expected_batch": "LOT-99A",
                    "expected_expiration_date": "2031-07-01",
                    "expected_manufacturing_date": "2026-07-19"
                }
            ]
        }
    }
}
```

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

**`SkuNormalizer`** (utilidad `final class`):
- `public static function normalize(string $value): string`
- Aplica `strtoupper(trim())`. Si el resultado es numérico y su longitud es `8`, `12`, `13` o `14`, lo rellena con ceros a la izquierda hasta `14` (GTIN-14). En cualquier otro caso, devuelve el valor normalizado sin cambios.
- No valida el dígito de control: esa comprobación se hace antes, en el parser GS1 de `(01)` (spec 002c), para no alterar SKUs internos numéricos que no sean GTIN.

## 4. Manejo de Errores y Casos Borde
- **Excepciones de dominio** bajo `ScanOrderIa\Validation\Exception`:
  - `OrderRepositoryException`: Error de lectura, permisos o JSON corrupto en el repositorio de pedidos.
- **Normalización de claves:** La comparación de `orderNumber`, `sku` y `batch` debe ignorar espacios en blanco laterales (`trim`) y ser insensible a mayúsculas/minúsculas (`strtoupper`) para evitar falsos negativos por diferencias de formato entre códigos de barras y ERP.
- **Canonicalización GTIN (Fase 3, paso adicional):** los SKU numéricos con longitud GTIN estándar (`8`, `12`, `13` o `14`) se normalizan a GTIN-14 con ceros a la izquierda antes de comparar. Sin esta regla, un UPC-A/EAN-13 devuelto por la IA no coincide con el GTIN-14 del pedido y produce falsos `MISSING_PRODUCT`/`UNEXPECTED_PRODUCT`. Esta regla se aplica solo a SKU; `orderNumber` y `batch` mantienen `strtoupper(trim(...))` para no alterar códigos internos numéricos. La fuente preferente para confirmar los formatos y valores reales es el programa de producción; Gemini solo cubre lo que producción no aporte.
- **Múltiples discrepancias simultáneas:** El validador no debe detenerse en el primer error; debe evaluar todas las líneas y devolver la lista completa de discrepancias en un único `ValidationReport`.

### 4.1. Decisiones de interpretación (Fase 3)

1. **SKU ausente vs. cantidad distinta:**
   - SKU esperado que no aparece en la captura ⇒ `MISSING_PRODUCT`.
   - SKU detectado que no pertenece al pedido ⇒ `UNEXPECTED_PRODUCT`.
   - SKU presente en ambos lados con cantidad distinta (de menos **o de más**) ⇒ `QUANTITY_MISMATCH` con contexto `['expected' => n, 'actual' => m]`.
2. **Lotes:** solo se comprueban si `expectedBatch !== null`. Se comparan todas las unidades detectadas de ese SKU; si alguna no coincide (incluido lote `null`), se emite **una** discrepancia `BATCH_MISMATCH` por SKU con el lote esperado y los detectados en `context`.
3. **Caducidad:** comparación por fecha (`Y-m-d`), sin horas. `expirationDate < referenceDate` ⇒ `EXPIRED_PRODUCT`; el mismo día no está caducado. Una fecha con formato inválido se ignora (se trata como metadato ausente).
4. **Normalización:** `orderNumber`, `sku` y `batch` se comparan con `strtoupper(trim(...))`. La agrupación usa la clave normalizada, pero el informe conserva los `ExtractedProduct` originales y su orden.
5. **Orden determinista del informe:** primero `ORDER_NOT_FOUND` (si aplica), después las líneas del pedido en su orden, después los SKU sobrantes ordenados alfabéticamente.
6. **Líneas duplicadas:** un pedido con el mismo SKU repetido (normalizado) o dos pedidos cuya clave normalizada coincida se considera fixture inválido y lanza `OrderRepositoryException`.
7. **Muestra sin pedido:** `sample_004.jpg` no contiene código de pedido válido; el flujo falla en Extracción (`OrderCodeNotFoundException`) y no genera `ValidationReport`.
8. **Canonicalización GTIN:** se aplica la regla de §4 (longitudes 8/12/13/14 → GTIN-14) de forma consistente en repositorio, validador y auditoría. El resto de SKU se comparan en mayúsculas y sin espacios. Los formatos y valores reales se confirman con los datos del programa de producción (paso adicional de Fase 3); Gemini solo cubre lo que producción no aporte.

## 5. Criterios de Aceptación (Tests obligatorios)
1. **Pedido 100% válido:** Todos los SKUs, cantidades y lotes coinciden y ningún producto está caducado. Devuelve `status === ValidationStatus::VALID` y `discrepancies === []`.
2. **Pedido inexistente:** `findByOrderNumber()` devuelve `null`. Devuelve `ValidationStatus::INVALID` con una única discrepancia de tipo `DiscrepancyType::ORDER_NOT_FOUND`.
3. **Producto faltante y sobrante en la misma captura:** El pedido espera `[SKU-A (x1), SKU-B (x1)]` pero la foto contiene `[SKU-A (x1), SKU-C (x1)]`. Devuelve `INVALID` con dos discrepancias: `MISSING_PRODUCT` (SKU-B) y `UNEXPECTED_PRODUCT` (SKU-C).
4. **Discrepancia de cantidad:** El pedido espera 2 unidades de SKU-A y solo se detecta 1. Devuelve `INVALID` con `QUANTITY_MISMATCH` (`expected: 2, actual: 1`).
5. **Producto caducado:** El producto tiene `expirationDate = '2026-01-15'` y `referenceDate = '2026-12-13'`. Devuelve `INVALID` con `EXPIRED_PRODUCT` para ese SKU.
6. **Validación integral E2E sobre las 6 muestras:** Al ejecutar el flujo completo desde las 6 imágenes de muestra (`sample_001`–`sample_006`) contra `tests/fixtures/orders.json`, los informes generados coinciden con los resultados esperados de la PoC. La ground truth se reconcilia primero con los datos del programa de producción (paso adicional de Fase 3); lo que no cubra producción se verifica en modo offline y, si depende de IA, en la Fase 4. *Nota: `sample_001`–`sample_003` son las originales; el cliente añadió `sample_004`–`sample_006` durante la Fase 3.*
7. **Canonicalización GTIN:** un SKU EAN-13 extraído de la captura coincide con una línea GTIN-14 del pedido, y viceversa, sin generar `MISSING_PRODUCT` ni `UNEXPECTED_PRODUCT`.

> **Requisito de cierre:** `tests/fixtures/orders.json` contiene los números de pedido reales de las 6 muestras. Los SKU, lotes y caducidades se confirman contra la respuesta real de Gemini en la Fase 4; hasta entonces, los valores del fixture son la hipótesis de trabajo documentada en `tests/fixtures/ground_truth/README.md`.
