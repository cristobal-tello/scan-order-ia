# Ground truth de validación (Fase 3, Fase 4 y Fase 5)

Mapeo entre las 25 muestras de `tests/fixtures/samples/` y los 18 pedidos de
`tests/fixtures/orders.json`. Los números de pedido se obtuvieron decodificando
el código `CODE-39` de cada fotografía con ZXing-C++ (vía `bin/zxing-decode.py`). Los SKU se tomaron de los
códigos GS1 visibles en las cajas (`(01)`), normalizados a GTIN-14; cuando la caja
solo muestra un Data Matrix, el SKU se deriva de la línea de factura.

> **Estado:** valores confirmados con datos del programa de producción del cliente
> (scanner convencional, recibidos 2026-12-15). La columna **Producción** es la
> fuente preferente; la columna **Pipeline offline** indica el resultado esperado
> del flujo determinista actual (`Gs1DeterministicParser` en
> `OrderValidator`). Los valores anteriores se sustituyen cuando difieren. Fixtures en
> `tests/fixtures/production_data/sample_*.json`.

## Muestras originales (sample_001–sample_009)

| Muestra | Pedido | Producción | Pipeline offline | Líneas esperadas | Notas |
|---|---|---|---|---|---|
| `sample_001.jpg` | `265495312` | `VALID` | `INVALID` (`QUANTITY_MISMATCH`, `BATCH_MISMATCH`) | `00730822254878` × 3 | Caja FreshLook de 90 lentillas; GTIN `(01)00730822254878`; fabricación `2026-06-06`; caducidad `2033-05-31`; lote `C4101956`. Producción indica `product_quantity=3`; solo 1 unidad visible en la foto. El pipeline detecta 1 unidad (EAN-13 plano sin lote ni fechas), generando `QUANTITY_MISMATCH` (esperadas 3, detectada 1) y `BATCH_MISMATCH` (lote esperado vs. ausente). |
| `sample_002.jpg` | `260456203` | `VALID` | `INVALID` (`MISSING_PRODUCT` × 2) | `00888290919888` × 1, `00888290919260` × 1 | Dos cajas Acuvue Moist 30 lentes. Lotes según scanner: `V00KRS6043` y `V00JLHX0JF80147339`; fabricación `2026-07-19` y `2026-07-30`; caducidad `2031-07-01`. El decodificador determinista no decodifica los Data Matrix GS1 de las cajas; la extracción devuelve el pedido sin códigos de producto. |
| `sample_003.jpg` | `266578566` | `VALID` | `INVALID` (`MISSING_PRODUCT` × 2) | `00785810729128` × 1, `00785810729135` × 1 | Dos cajas Acuvue Oasys de 90 lentillas. Lotes según scanner: `W62032459` y `W62034993`; fabricación `2026-09-16` y `2026-10-05`; caducidad `2031-08-15` y `2031-09-03`. ZXing-C++ no decodifica sus Data Matrix; la extracción devuelve el pedido sin códigos de producto. |
| `sample_004.jpg` | `269374166` | `VALID` | `INVALID` (`MISSING_PRODUCT`) | `00733905818653` × 1 | Producción confirma pedido `269374166` y producto GTIN `00733905818653`; lote `529330011100000139`; fabricación `2025-07-17`; caducidad `2030-07-01`. `CODE-39` detectado con umbral adaptativo; sin códigos de producto detectados. |
| `sample_005.jpg` | `269695803` | `VALID` | `VALID` | `00888290921713` × 1 | Acuvue Oasys Max 1 Day Multifocal (90 lentillas); GTIN `(01)00888290921713`; fabricación `2026-09-01`; caducidad `2031-09-01`; lote GS1 `J0041K61Q0`. El scanner convencional reporta `J0041K61Q080147339` (posible AI 8014 mal separado); el parser GS1 usa el separador GS y `orders.json` espera `J0041K61Q0`. |
| `sample_006.jpg` | `260232850` | `VALID` | `VALID` | `00888290753383` × 1, `00888290752850` × 1 | Dos cajas Acuvue Oasys Multifocal de 6 lentillas. SKUs confirmados por producción: `00888290753383` y `00888290752850`. Lotes GS1: `B01B8TV2P1` y `B01B9Z01N3` (el scanner convencional añade el sufijo `80147339`); fabricación `2026-06-30` y `2026-07-01`; caducidad `2031-06-01` y `2031-07-01`. `orders.json` espera los lotes sin el sufijo AI 8014. |
| `sample_007.jpg` | `264792062` | `VALID` | `VALID` | `00195573556921` × 1, `00195573589608` × 1 | Producción confirma pedido `264792062` con 2 productos distintos. Lotes: `R47730641` y `R47730642`; caducidad `2030-10-31`; fabricación no disponible. El umbral adaptativo detecta ambos Data Matrix (`(17)301031(10)R47730641` y `(17)301031(10)R47730642`) y ambos EAN-13 (`0195573556921` y `0195573589608`); el `CODE-128` de la etiqueta de envío se filtra por `isProductCode` (no es GTIN válido ni GS1). La asociación por proximidad espacial (`findClosestUnpairedGtinEntry`) empareja correctamente cada DataMatrix con su EAN-13 más cercano dentro de la misma caja, asignando los lotes correctos: `0195573556921` recibe `R47730641` y `0195573589608` recibe `R47730642`. |
| `sample_008.jpg` | `268636202` | `VALID` | `VALID` | `00885956795848` × 1 | Producción confirma pedido `268636202`. Lote: `DV0981050`; caducidad `2031-11-30`; fabricación no disponible. El umbral adaptativo detecta `CODE-39`, el Data Matrix GS1 `(01)00885956795848(17)311130(10)DV0981050` y el EAN-13 `0885956795848`, por lo que el pipeline offline pasa a `VALID`. No está cubierta por `DeterministicRegressionTest`; verificada por `ScanProcessTest` en lote. |
| `sample_009.jpg` | `268050790` | `VALID` | `VALID` | `00829196875939` × 2 | Producción confirma pedido `268050790` con 2 unidades del mismo SKU y lote (`CY0919952`); caducidad `2031-11-30`; fabricación no disponible. La deduplicación position-aware preserva ambos Data Matrix GS1 idénticos `(01)00829196875939(17)311130(10)CY0919952` al estar en cajas físicamente separadas, y `removeSubstringCodes` conserva el EAN-13 `0829196875939` (mismo `data` que un substring del DataMatrix, pero no es subcadena estricta de longitud menor). El parser GS1 agrupa correctamente ambos Data Matrix como 2 unidades del mismo SKU, coincidiendo con las 2 esperadas. |

**Resumen muestras originales:** 5 `VALID` (`sample_005`–`sample_009`),
4 `INVALID` (`sample_001`–`sample_004`),
0 `extraction_failed`. Las 9 muestras extraen código de pedido.

## Muestras adicionales (sample_4451–sample_4475)

Añadidas en la fase 5 con datos de producción. Varias muestras comparten el mismo pedido (distintas fotos de la misma orden). Estados verificados con `--reference-date=2026-12-15`.

| Muestra | Pedido | Pipeline offline | Líneas esperadas | Notas |
|---|---|---|---|---|
| `sample_4451.jpg` | `266296357` | `INVALID` (`BATCH_MISMATCH`, `MISSING_PRODUCT`, `UNEXPECTED_PRODUCT`) | `00829196093975` × 1, `00829196096884` × 1 | Fabricación no disponible. |
| `sample_4452.jpg` | `266553303` | `VALID` | `00829196662041` × 1, `00829196662058` × 1 | Fabricación no disponible. |
| `sample_4453.jpg` | `266553303` | `VALID` | (mismo pedido que sample_4452) | |
| `sample_4454.jpg` | `266553303` | `VALID` | (mismo pedido que sample_4452) | |
| `sample_4455.jpg` | `265495312` | `INVALID` (`QUANTITY_MISMATCH`) | (mismo pedido que sample_001) | `product_quantity=3`; otra foto del mismo pedido. |
| `sample_4456.jpg` | `267555381` | `INVALID` (`MISSING_PRODUCT` × 2) | `00733905562723` × 2, `00733905651755` × 2 | Fabricación `2025-08-20` y `2026-07-18`. El lote de `00733905651755` incluye sufijo AI 8014 (`B01BDRR13H80147339`). |
| `sample_4460.jpg` | `265470738` | `INVALID` (`MISSING_PRODUCT`, `UNEXPECTED_PRODUCT`) | `00829196661587` × 1, `00829196661594` × 1 | Fabricación no disponible. |
| `sample_4461.jpg` | `268153721` | `INVALID` (`MISSING_PRODUCT`, `UNEXPECTED_PRODUCT`) | `00730822601238` × 1 | Fabricación `2025-07-28`. |
| `sample_4464.jpg` | `266945455` | `VALID` | `00888263617612` × 1, `00888263614291` × 1 | Fabricación no disponible. |
| `sample_4465.jpg` | `260456203` | `INVALID` (`MISSING_PRODUCT` × 2) | (mismo pedido que sample_002) | |
| `sample_4466.jpg` | `262160459` | `INVALID` (`QUANTITY_MISMATCH`) | `05051805489823` × 2, `05051805489793` × 2 | SKU `05051805489823` tiene 2 lotes distintos en producción; `expected_batch: null` para evitar falsos `BATCH_MISMATCH`. |
| `sample_4467.jpg` | `262160459` | `VALID` | (mismo pedido que sample_4466) | |
| `sample_4470.jpg` | `260494968` | `INVALID` (`QUANTITY_MISMATCH`, `UNEXPECTED_PRODUCT`) | `00846566843268` × 2 | Lotes conflictivos en producción (10856447 y 10787194); `expected_batch: null`. |
| `sample_4471.jpg` | `266929921` | `VALID` | `00846566843435` × 1, `00846566843442` × 1 | Fabricación `2025-07-26` y `2026-01-26`. |
| `sample_4472.jpg` | `260232850` | `VALID` | (mismo pedido que sample_006) | |
| `sample_4475.jpg` | `269695803` | `VALID` | (mismo pedido que sample_005) | |

**Resumen muestras adicionales:** 8 `VALID` (`sample_4452`–`sample_4454`, `sample_4464`, `sample_4467`, `sample_4471`, `sample_4472`, `sample_4475`),
8 `INVALID` (`sample_4451`, `sample_4455`, `sample_4456`, `sample_4460`, `sample_4461`, `sample_4465`, `sample_4466`, `sample_4470`),
0 `extraction_failed`. Las 16 muestras extraen código de pedido.

**Resumen global (25 muestras):** 13 `VALID`, 12 `INVALID`, 0 `extraction_failed`.

## Criterio de comparación

- **Simbologías permitidas:** solo se decodifican `CODE-39` (exclusivamente para el número de pedido), `DataMatrix`, `EAN` (`EAN-13`/`EAN-8`) y `CODE-128` (para productos). Las simbologías de producto activas son configurables en `product_symbologies` de `extraction.json`; `CODE-128` está deshabilitado en `config/extraction.json`. Los códigos `CODE-128` y `DataMatrix` se filtran mediante `isProductCode`: solo se aceptan los que contienen un GTIN válido o contenido GS1 parseable; las etiquetas de envío/tracking y DataMatrix no-GS1 se excluyen. Los `EAN` pasan sin filtro. QR, UPC y cualquier otra simbología están prohibidos y nunca deben aparecer como códigos de producto.
- **Proximidad DataMatrix-EAN:** en cada caja de producto, el `DataMatrix` y el `EAN` están siempre físicamente próximos entre sí; esta invariante es la base para asociar espacialmente lote/caducidad al GTIN.
- Fecha de referencia usada en los tests de integración: `2026-12-15`.
- La caducidad se compara por día (`Y-m-d`); el mismo día de la referencia no se considera caducado.
- Los SKU se normalizan con `SkuNormalizer`: `trim`, mayúsculas y, si el valor es numérico de
  longitud GTIN estándar (`8`, `12`, `13` o `14`), relleno con ceros a la izquierda hasta GTIN-14.
- El parser GS1 (`Gs1ElementStringParser`) valida el dígito de control GTIN en `(01)`;
  `SkuNormalizer` solo normaliza por longitud y no valida el dígito de control.
- El parser GS1 determina los lotes y fechas de los Data Matrix GS1. Los códigos 1D planos
  (EAN-13) no aportan lote ni caducidad y generan `BATCH_MISMATCH` cuando el pedido exige lote.
- `sample_003` y `sample_004` extraen pedido pero devuelven `productCodes = []`;
  la validación informa productos faltantes (`INVALID`). `sample_004` requiere la
  pasada de umbral adaptativo para el `CODE-39`.
  `sample_008` no está cubierta por `DeterministicRegressionTest` pero sí por
  `ScanProcessTest` en lote; su Data Matrix GS1 y su EAN-13 se detectan con
  umbral adaptativo y la validación es `VALID`.
  `sample_007` extrae ambos Data Matrix y ambos EAN-13; el `CODE-128` de la
  etiqueta de envío se filtra por `isProductCode` (no es GTIN válido ni GS1).
  La asociación por proximidad espacial (`findClosestUnpairedGtinEntry`) empareja
  correctamente cada DataMatrix con su EAN-13 más cercano, asignando los lotes
  correctos. Validación: `VALID`.
  `sample_009` extrae ambos Data Matrix GS1 idénticos (preservados por
  deduplicación position-aware) y el EAN-13. El parser GS1 agrupa correctamente
  ambos Data Matrix como 2 unidades, coincidiendo con las 2 esperadas.
  Validación: `VALID`.
- Los lotes, fechas de caducidad y fechas de fabricación de la tabla proceden del scanner
  convencional del cliente (2026-12-15). `expected_batch`, `expected_expiration_date` y
  `expected_manufacturing_date` están poblados en `orders.json` con estos valores para
  habilitar la validación de trazabilidad completa. Los datos originales constan también
  en `tests/fixtures/production_data/sample_*.json`.
- Algunos lotes del scanner convencional incluyen el sufijo `80147339`, que corresponde al
  Application Identifier GS1 AI 8014, mal separado del campo de lote (AI 10). El parser GS1
  determinista segmenta esto correctamente: el separador FNC1 (GS, 0x1D) presente en la salida
  de ZXing-C++ delimita el lote. Los valores de `expected_batch` en `orders.json` para las
  9 órdenes originales reflejan los lotes GS1 correctamente parseados (sin el sufijo AI 8014).
  Las órdenes nuevas conservan los valores del scanner convencional tal cual. Los datos
  originales constan en `tests/fixtures/production_data/sample_*.json`.
