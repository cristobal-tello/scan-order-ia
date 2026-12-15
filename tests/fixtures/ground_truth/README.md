# Ground truth de validación (Fase 3 y Fase 4)

Mapeo entre las 9 muestras de `tests/fixtures/samples/` y los pedidos de
`tests/fixtures/orders.json`. Los números de pedido se obtuvieron decodificando
el código `CODE-39` de cada fotografía con `zbarimg`. Los SKU se tomaron de los
códigos GS1 visibles en las cajas (`(01)`), normalizados a GTIN-14; cuando la caja
solo muestra un Data Matrix, el SKU se deriva de la línea de factura.

> **Estado:** valores confirmados con datos del programa de producción del cliente
> (scanner convencional, recibidos 2026-12-15). La tabla de producción es la fuente
> preferente; los valores anteriores (derivados de inspección visual + Vertex AI
> `gemini-3.8-flash`) se sustituyen cuando difieren. Fixtures en
> `tests/fixtures/production_data/sample_*.json`.

| Muestra | Pedido | Estado esperado | Líneas esperadas | Notas |
|---|---|---|---|---|
| `sample_001.jpg` | `265495312` | `VALID` | `00730822254878` × 3 | Caja FreshLook de 90 lentillas; GTIN `(01)00730822254878`; fabricación `2026-06-06`; caducidad `2033-05-31`; lote `C4101956`. Producción indica `product_quantity=3`; solo 1 unidad visible en la foto. |
| `sample_002.jpg` | `260456203` | `VALID` | `00888290919888` × 1, `00888290919260` × 1 | Dos cajas Acuvue Moist 30 lentes. Lotes según scanner: `V00KRS6043` y `V00JLHX0JF80147339`; fabricación `2026-07-19` y `2026-07-30`; caducidad `2031-07-01`. Nota: el lote `V00JLHX0JF80147339` incluye sufijo `80147339` que podría ser un AI de GS1 mal separado (antes se observaba solo `V00JLHX0JF`). El lote `V00KRS6043` difiere de la lectura visual anterior (`V00KRSG043`, `G` vs `6`). |
| `sample_003.jpg` | `266578566` | `VALID` | `00785810729128` × 1, `00785810729135` × 1 | Dos cajas Acuvue Oasys de 90 lentillas. Lotes según scanner: `W62032459` y `W62034993`; fabricación `2026-09-16` y `2026-10-05`; caducidad `2031-08-15` y `2031-09-03`. Coincide con la observación visual previa. |
| `sample_004.jpg` | `269374166` | Fallo de extracción | `00733905818653` × 1 | Producción confirma pedido `269374166` y producto GTIN `00733905818653`; lote `529330011100000139`; fabricación `2025-07-17`; caducidad `2030-07-01`. El pipeline no extrae el `CODE-39` de la imagen (`OrderCodeNotFoundException`), pero el pedido existe en `orders.json` para referencia. |
| `sample_005.jpg` | `269695803` | `VALID` | `00888290921713` × 1 | Acuvue Oasys Max 1 Day Multifocal (90 lentillas); GTIN `(01)00888290921713`; fabricación `2026-09-01`; caducidad `2031-09-01`; lote según scanner: `J0041K61Q080147339` (antes se observaba `J0041K6100`; el sufijo `80147339` podría ser un AI de GS1 mal separado). |
| `sample_006.jpg` | `260232850` | `VALID` | `00888290753383` × 1, `00888290752850` × 1 | Dos cajas Acuvue Oasys Multifocal de 6 lentillas. SKUs confirmados por producción: `00888290753383` y `00888290752850`. Lotes: `B01B8TV2P180147339` y `B01B9Z01N380147339`; fabricación `2026-06-30` y `2026-07-01`; caducidad `2031-06-01` y `2031-07-01`. Líneas de `orders.json` actualizadas. |
| `sample_007.jpg` | `264792062` | Fallo de extracción | `00195573556921` × 1, `00195573589608` × 1 | Producción confirma pedido `264792062` con 2 productos distintos. Lotes: `R47730641` y `R47730642`; caducidad `2030-10-31`; fabricación no disponible. Pipeline offline: `dmtxread` timeout (30 s). |
| `sample_008.jpg` | `268636202` | Fallo de extracción | `00885956795848` × 1 | Producción confirma pedido `268636202`. Lote: `DV0981050`; caducidad `2031-11-30`; fabricación no disponible. Pipeline offline: sin productos detectados por decodificador. |
| `sample_009.jpg` | `268050790` | Fallo de extracción | `00829196875939` × 2 | Producción confirma pedido `268050790` con 2 unidades del mismo SKU y lote (`CY0919952`); caducidad `2031-11-30`; fabricación no disponible. Pipeline offline: `CODE-39` de pedido no encontrado en la región de orden. |

## Criterio de comparación

- Fecha de referencia usada en los tests de integración: `2026-12-14`.
- La caducidad se compara por día (`Y-m-d`); el mismo día de la referencia no se considera caducado.
- Los SKU se normalizan con `SkuNormalizer`: `trim`, mayúsculas y, si el valor es numérico de
  longitud GTIN estándar (`8`, `12`, `13` o `14`), relleno con ceros a la izquierda hasta GTIN-14.
- El dígito de control GTIN no se valida en esta fase; se deja como mejora futura documentada.
- `sample_004`, `sample_007`, `sample_008` y `sample_009` no se incluyen en el test de
  validación porque fallan antes, en extracción. Los pedidos de producción constan en
  `orders.json` y en los fixtures de `production_data/` para referencia.
- Los lotes, fechas de caducidad y fechas de fabricación de la tabla proceden del scanner
  convencional del cliente (2026-12-15). `expected_batch`, `expected_expiration_date` y
  `expected_manufacturing_date` están poblados en `orders.json` con estos valores para
  habilitar la validación de trazabilidad completa. Los datos originales constan también
  en `tests/fixtures/production_data/sample_*.json`.
- Algunos lotes del scanner incluyen el sufijo `80147339`, que probablemente corresponde a un
  Application Identifier GS1 (posiblemente AI 8014) mal separado del campo de lote (AI 10).
  El parser GS1 determinista debería segmentar esto correctamente cuando procese los Data Matrix
  crudos.
