# Ground truth de validación (Fase 3 y Fase 4)

Mapeo entre las 6 muestras de `tests/fixtures/samples/` y los pedidos de
`tests/fixtures/orders.json`. Los números de pedido se obtuvieron decodificando
el código `CODE-39` de cada fotografía con `zbarimg`. Los SKU se tomaron de los
códigos GS1 visibles en las cajas (`(01)`), normalizados a GTIN-14; cuando la caja
solo muestra un QR, el SKU se deriva de la línea de factura.

> **Estado:** valores verificados contra las etiquetas impresas y la extracción
> híbrida real con Vertex AI (`gemini-3.8-flash`, 2026-12-14). Los datos del
> programa de producción siguen siendo la fuente preferente y, cuando lleguen,
> sustituirán a esta tabla sin cambiar el contrato de validación.

| Muestra | Pedido | Estado esperado | Líneas esperadas | Notas |
|---|---|---|---|---|
| `sample_001.jpg` | `265495312` | `VALID` | `00730822254878` × 1 | Caja FreshLook de 90 lentillas; GTIN impreso `(01)00730822254878`; fabricación `2026-06-06`; caducidad `2033-05-31`; lote `C4101956`. |
| `sample_002.jpg` | `260456203` | `VALID` | `00888290919888` × 1, `00888290919260` × 1 | Dos cajas Acuvue Moist 30 lentes (+1.25 LOW y +1.75 MID). Etiquetas GS1: `(01)00888290919888` y `(01)00888290919260`; fabricación `2026-07-19` y `2026-07-30`; caducidad `2031-07-01`; lotes `V00KRSG043` y `V00JLHX0JF`. |
| `sample_003.jpg` | `266578566` | `VALID` | `00785810729128` × 1, `00785810729135` × 1 | Dos cajas Acuvue Oasys de 90 lentillas. Etiquetas GS1: `(01)00785810729128` y `(01)00785810729135`; fabricación `2026-09-16` y `2026-10-05`; caducidad `2031-08-15` y `2031-09-03`; lotes `W62032459` y `W62034993`. Las fechas grandes junto al icono de fábrica son de fabricación `(11)`, no de caducidad. |
| `sample_004.jpg` | — | Fallo de extracción | — | No hay `CODE-39` de pedido en la región superior derecha; el flujo termina en `OrderCodeNotFoundException` y no llega a validación. |
| `sample_005.jpg` | `269695803` | `VALID` | `00888290921713` × 1 | Acuvue Oasys Max 1 Day Multifocal (90 lentillas); GTIN impreso `(01)00888290921713`; fabricación `2026-09-01`; caducidad `2031-09-01`; lote `J0041K6100`. |
| `sample_006.jpg` | `260232850` | `VALID` | `ACUVUE-OASYS-MULTIFOCAL-5.00-MID` × 1, `ACUVUE-OASYS-MULTIFOCAL-3.00-HIGH` × 1 | Dos cajas Acuvue Oasys Multifocal de 6 lentillas; caducidades `2031-07-01` y `2031-06-01`. La caja solo muestra QR, por lo que el SKU semántico se deriva de la línea de factura (potencia + adición). |

## Criterio de comparación

- Fecha de referencia usada en los tests de integración: `2026-12-14`.
- La caducidad se compara por día (`Y-m-d`); el mismo día de la referencia no se considera caducado.
- Los SKU se normalizan con `SkuNormalizer`: `trim`, mayúsculas y, si el valor es numérico de
  longitud GTIN estándar (`8`, `12`, `13` o `14`), relleno con ceros a la izquierda hasta GTIN-14.
- El dígito de control GTIN no se valida en esta fase; se deja como mejora futura documentada.
- `sample_004` no se incluye en el test de validación porque falla antes, en extracción.
- Los lotes de la tabla son los observados en la fotografía; `expected_batch` permanece `null`
  en `orders.json` porque el pedido no exige un lote concreto. Se completará cuando producción
  confirme esa exigencia.
