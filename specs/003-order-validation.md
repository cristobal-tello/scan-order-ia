# Especificación 003: Motor de Validación de Pedidos e Inventario

- **Estado:** Borrador / Lista para implementar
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
                    "expected_batch": null
                },
                {
                    "sku": "SKU-2045",
                    "quantity": 2,
                    "expected_batch": "LOT-99A"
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

**`ExpectedOrderLine`** (DTO `final readonly`):
- `public string $sku`
- `public int $quantity`
- `public ?string $expectedBatch`

**`ExpectedOrder`** (DTO `final readonly`):
- `public string $orderNumber`
- `public array $lines` (`list<ExpectedOrderLine>`)

**`ValidationDiscrepancy`** (DTO `final readonly`):
- `public DiscrepancyType $type`
- `public ?string $sku`
- `public string $message`
- `public array $context` (`array<string, scalar|null>`, ej. `['expected' => 2, 'actual' => 1]`)

**`ValidationReport`** (DTO `final readonly`):
- `public string $orderNumber`
- `public ValidationStatus $status`
- `public bool $isValid`
- `public array $extractedProducts` (`list<ExtractedProduct>`)
- `public array $discrepancies` (`list<ValidationDiscrepancy>`)
- `public \DateTimeImmutable $validatedAt`

**`OrderRepositoryInterface`:**
- `public function findByOrderNumber(string $orderNumber): ?ExpectedOrder;`

**`OrderValidatorInterface`:**
- `public function validate(ExtractionResult $extractionResult, ?\DateTimeImmutable $referenceDate = null): ValidationReport;`

## 4. Manejo de Errores y Casos Borde
- **Excepciones de dominio** bajo `ScanOrderIa\Validation\Exception`:
  - `OrderRepositoryException`: Error de lectura, permisos o JSON corrupto en el repositorio de pedidos.
- **Normalización de claves:** La comparación de `orderNumber`, `sku` y `batch` debe ignorar espacios en blanco laterales (`trim`) y ser insensible a mayúsculas/minúsculas (`strtoupper`) para evitar falsos negativos por diferencias de formato entre códigos de barras y ERP.
- **Múltiples discrepancias simultáneas:** El validador no debe detenerse en el primer error; debe evaluar todas las líneas y devolver la lista completa de discrepancias en un único `ValidationReport`.

## 5. Criterios de Aceptación (Tests obligatorios)
1. **Pedido 100% válido:** Todos los SKUs, cantidades y lotes coinciden y ningún producto está caducado. Devuelve `status === ValidationStatus::VALID` y `discrepancies === []`.
2. **Pedido inexistente:** `findByOrderNumber()` devuelve `null`. Devuelve `ValidationStatus::INVALID` con una única discrepancia de tipo `DiscrepancyType::ORDER_NOT_FOUND`.
3. **Producto faltante y sobrante en la misma captura:** El pedido espera `[SKU-A (x1), SKU-B (x1)]` pero la foto contiene `[SKU-A (x1), SKU-C (x1)]`. Devuelve `INVALID` con dos discrepancias: `MISSING_PRODUCT` (SKU-B) y `UNEXPECTED_PRODUCT` (SKU-C).
4. **Discrepancia de cantidad:** El pedido espera 2 unidades de SKU-A y solo se detecta 1. Devuelve `INVALID` con `QUANTITY_MISMATCH` (`expected: 2, actual: 1`).
5. **Producto caducado:** El producto tiene `expirationDate = '2026-01-15'` y `referenceDate = '2026-12-13'`. Devuelve `INVALID` con `EXPIRED_PRODUCT` para ese SKU.
6. **Validación integral E2E sobre las 3 muestras:** Al ejecutar el flujo completo desde las 3 imágenes de muestra contra `tests/fixtures/orders.json`, los informes generados coinciden con los resultados esperados de la PoC.
