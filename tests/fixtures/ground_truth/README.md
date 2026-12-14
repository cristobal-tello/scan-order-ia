# Ground truth de validación (Fase 3)

Mapeo entre las 6 muestras de `tests/fixtures/samples/` y los pedidos de
`tests/fixtures/orders.json`. Los números de pedido se obtuvieron decodificando
el código `CODE-39` de cada fotografía con `zbarimg`; los SKU se han tomado de
los códigos GTIN/EAN visibles en las cajas o, cuando la caja solo muestra un QR,
de la descripción de la línea de factura.

> **Estado:** hipótesis de trabajo pendiente de reconciliar con los datos del
> programa de producción (paso adicional §10 del plan de Fase 3). Los SKU, lotes y
> caducidades se actualizarán cuando el cliente aporte esa información.

| Muestra | Pedido | Estado esperado | Líneas esperadas | Notas |
|---|---|---|---|---|
| `sample_001.jpg` | `265495312` | `VALID` | `0730822254878` × 1 | Caja FreshLook de 90 lentillas; caducidad `2033-05-31`; lote `C4101956`. |
| `sample_002.jpg` | `260456203` | `VALID` | `00088299019888` × 1, `00088299019250` × 1 | Dos cajas Acuvue Moist 30 lentes (+1.25 LOW y +1.75 MID); caducidad `2031-07-01`. |
| `sample_003.jpg` | `266578566` | `INVALID` (`EXPIRED_PRODUCT` × 2) | `08457688187294` × 1, `08457688181924` × 1 | Cajas con caducidades `2026-09-16` y `2026-10-05`, anteriores a la fecha de referencia `2026-12-14`. |
| `sample_004.jpg` | — | Fallo de extracción | — | No hay `CODE-39` de pedido en la región superior derecha; el flujo termina en `OrderCodeNotFoundException` y no llega a validación. |
| `sample_005.jpg` | `269695803` | `VALID` | `888290921713` × 1 | Acuvue Oasys Max 1 Day Multifocal (90 lentillas); caducidad `2031-09-01`; lote `J0041K6 100`. |
| `sample_006.jpg` | `260232850` | `VALID` | `ACUVUE-OASYS-MULTIFOCAL-5.00-MID` × 1, `ACUVUE-OASYS-MULTIFOCAL-3.00-HIGH` × 1 | Dos cajas Acuvue Oasys Multifocal de 6 lentillas; caducidades `2031-07-01` y `2031-06-01`. La caja solo muestra QR, por lo que el SKU se deriva de la línea de factura. |

## Criterio de comparación

- Fecha de referencia usada en los tests de integración: `2026-12-14`.
- La caducidad se compara por día (`Y-m-d`); el mismo día de la referencia no se considera caducado.
- Los SKU se comparan con `trim` + `strtoupper`; la canonicalización GTIN-14 (longitudes 8/12/13/14) queda pendiente de implementar en el paso adicional de Fase 3.
- `sample_004` no se incluye en el test de validación porque falla antes, en extracción.
