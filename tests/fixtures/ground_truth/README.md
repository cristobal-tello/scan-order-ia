# Ground truth de validación (Fase 3 y Fase 4)

Mapeo entre las 9 muestras de `tests/fixtures/samples/` y los pedidos de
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

| Muestra | Pedido | Producción | Pipeline offline | Líneas esperadas | Notas |
|---|---|---|---|---|---|
| `sample_001.jpg` | `265495312` | `VALID` | `INVALID` (`BATCH_MISMATCH`) | `00730822254878` × 3 | Caja FreshLook de 90 lentillas; GTIN `(01)00730822254878`; fabricación `2026-06-06`; caducidad `2033-05-31`; lote `C4101956`. Producción indica `product_quantity=3`; solo 1 unidad visible en la foto. El pipeline solo lee un EAN-13 plano sin lote ni fechas, por lo que falla el lote esperado. |
| `sample_002.jpg` | `260456203` | `VALID` | `INVALID` (`MISSING_PRODUCT` × 2, `UNEXPECTED_PRODUCT`) | `00888290919888` × 1, `00888290919260` × 1 | Dos cajas Acuvue Moist 30 lentes. Lotes según scanner: `V00KRS6043` y `V00JLHX0JF80147339`; fabricación `2026-07-19` y `2026-07-30`; caducidad `2031-07-01`. ZXing-C++ solo decodifica un Data Matrix no GS1 (`IN000792`), que no coincide con las líneas del pedido. |
| `sample_003.jpg` | `266578566` | `VALID` | `INVALID` (`MISSING_PRODUCT` × 2) | `00785810729128` × 1, `00785810729135` × 1 | Dos cajas Acuvue Oasys de 90 lentillas. Lotes según scanner: `W62032459` y `W62034993`; fabricación `2026-09-16` y `2026-10-05`; caducidad `2031-08-15` y `2031-09-03`. ZXing-C++ no decodifica sus Data Matrix; la extracción devuelve el pedido sin códigos de producto. |
| `sample_004.jpg` | `269374166` | `VALID` | `INVALID` (`MISSING_PRODUCT`) | `00733905818653` × 1 | Producción confirma pedido `269374166` y producto GTIN `00733905818653`; lote `529330011100000139`; fabricación `2025-07-17`; caducidad `2030-07-01`. `CODE-39` detectado tras preprocesamiento de imagen; sin códigos de producto detectados. |
| `sample_005.jpg` | `269695803` | `VALID` | `VALID` | `00888290921713` × 1 | Acuvue Oasys Max 1 Day Multifocal (90 lentillas); GTIN `(01)00888290921713`; fabricación `2026-09-01`; caducidad `2031-09-01`; lote GS1 `J0041K61Q0`. El scanner convencional reporta `J0041K61Q080147339` (posible AI 8014 mal separado); el parser GS1 usa el separador GS y `orders.json` espera `J0041K61Q0`. |
| `sample_006.jpg` | `260232850` | `VALID` | `VALID` | `00888290753383` × 1, `00888290752850` × 1 | Dos cajas Acuvue Oasys Multifocal de 6 lentillas. SKUs confirmados por producción: `00888290753383` y `00888290752850`. Lotes GS1: `B01B8TV2P1` y `B01B9Z01N3` (el scanner convencional añade el sufijo `80147339`); fabricación `2026-06-30` y `2026-07-01`; caducidad `2031-06-01` y `2031-07-01`. `orders.json` espera los lotes sin el sufijo AI 8014. |
| `sample_007.jpg` | `264792062` | `VALID` | `INVALID` (`BATCH_MISMATCH` × 2) | `00195573556921` × 1, `00195573589608` × 1 | Producción confirma pedido `264792062` con 2 productos distintos. Lotes: `R47730641` y `R47730642`; caducidad `2030-10-31`; fabricación no disponible. productos detectados como EAN-13 por ZXing-C++, sin lote ni caducidad. |
| `sample_008.jpg` | `268636202` | `VALID` | `INVALID` (`MISSING_PRODUCT`) | `00885956795848` × 1 | Producción confirma pedido `268636202`. Lote: `DV0981050`; caducidad `2031-11-30`; fabricación no disponible. `CODE-39` y EAN-13 detectados tras preprocesamiento (threshold). No está cubierta por `DeterministicRegressionTest`; verificada por `ScanProcessTest` en lote. |
| `sample_009.jpg` | `268050790` | `VALID` | `INVALID` (`QUANTITY_MISMATCH`, `BATCH_MISMATCH`) | `00829196875939` × 2 | Producción confirma pedido `268050790` con 2 unidades del mismo SKU y lote (`CY0919952`); caducidad `2031-11-30`; fabricación no disponible. `CODE-39` detectado tras preprocesamiento de imagen (enhance + threshold). Solo 1 EAN-13 detectado de 2 esperados (los EAN-13 idénticos se deduplicaron), sin lote ni caducidad. |

**Resumen del pipeline determinista:** 2 `VALID` (`sample_005`, `sample_006`),
7 `INVALID` (`sample_001`–`sample_004`, `sample_007`–`sample_009`),
0 `extraction_failed`. Las 9 muestras extraen código de pedido.
`DeterministicRegressionTest` cubre `sample_001`–`sample_007` y `sample_009` (8 tests).
`ScanProcessTest` procesa las 9 en lote y espera 2 `valid` / 7 `invalid`.

## Criterio de comparación

- Fecha de referencia usada en los tests de integración: `2026-12-14`.
- La caducidad se compara por día (`Y-m-d`); el mismo día de la referencia no se considera caducado.
- Los SKU se normalizan con `SkuNormalizer`: `trim`, mayúsculas y, si el valor es numérico de
  longitud GTIN estándar (`8`, `12`, `13` o `14`), relleno con ceros a la izquierda hasta GTIN-14.
- El parser GS1 (`Gs1ElementStringParser`) valida el dígito de control GTIN en `(01)`;
  `SkuNormalizer` solo normaliza por longitud y no valida el dígito de control.
- El parser GS1 determina los lotes y fechas de los Data Matrix GS1. Los códigos 1D planos
  (EAN-13) no aportan lote ni caducidad y generan `BATCH_MISMATCH` cuando el pedido exige lote.
- `sample_003`, `sample_004` y `sample_008` extraen pedido pero devuelven
  `productCodes = []`; la validación informa productos faltantes (`INVALID`).
  `sample_004` y `sample_008` requieren preprocesado de imagen.
  `sample_008` no está cubierta por `DeterministicRegressionTest` pero sí por
  `ScanProcessTest` en lote. `sample_007` y `sample_009` extraen EAN-13 vía
  ZXing-C++ (con preprocesado en 009), pero su validación es `INVALID` por
  ausencia de lote/caducidad y, en `sample_009`, por cantidad.
- Los lotes, fechas de caducidad y fechas de fabricación de la tabla proceden del scanner
  convencional del cliente (2026-12-15). `expected_batch`, `expected_expiration_date` y
  `expected_manufacturing_date` están poblados en `orders.json` con estos valores para
  habilitar la validación de trazabilidad completa. Los datos originales constan también
  en `tests/fixtures/production_data/sample_*.json`.
- Algunos lotes del scanner convencional incluyen el sufijo `80147339`, que corresponde al
  Application Identifier GS1 AI 8014, mal separado del campo de lote (AI 10). El parser GS1
  determinista segmenta esto correctamente: el separador FNC1 (GS, 0x1D) presente en la salida
  de ZXing-C++ delimita el lote. Los valores de `expected_batch` en `orders.json` reflejan los
  lotes GS1 correctamente parseados (sin el sufijo AI 8014). Los datos originales del scanner
  convencional constan en `tests/fixtures/production_data/sample_*.json`.
