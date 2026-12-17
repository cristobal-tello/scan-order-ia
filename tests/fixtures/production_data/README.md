# Fixtures de datos de producción (Fase 3, paso adicional §10)

Snapshots anonimizados de lo que el programa en producción lee e interpreta para
cada una de las 9 muestras. Se usan como ground truth de regresión, sin red y sin
depender de servicios externos.

## Ficheros

Un JSON por muestra:

```text
sample_001.json
sample_002.json
...
sample_009.json
```

Cada fichero contiene el payload literal de cada código y los campos que
producción interpreta.

Hay un ejemplo completo y genérico en `example.json`; no corresponde a ninguna
muestra real y sirve como plantilla para el cliente.

## Reglas de anonimización

- **No incluir** nombres, direcciones, teléfonos, emails, importes ni referencias
  de cliente.
- Los números de pedido y los SKU se conservan porque son necesarios para validar.
- Si el payload contiene una URL con token o parámetros sensibles, se sustituyen
  por placeholders manteniendo la estructura.
- Si el payload contiene datos personales codificados (JSON, base64, etc.), se
  decodifica, se sanitiza y se documenta la transformación.
- Los originales sin sanitizar, si existen, se guardan en `var/production_data/`
  (ignorado por Git) y nunca se commitean.

## Metadatos obligatorios

Cada fichero debe incluir:

```json
{
  "source": "programa de produccion",
  "captured_at": "YYYY-MM-DD",
  "anonymized": true,
  "sample": "sample_001.jpg",
  "production_result": "valid",
  "codes": []
}
```

## Relación con el resto de fixtures

- Solo se consideran códigos de producto `DataMatrix`, `EAN` (`EAN-13`/`EAN-8`) y `CODE-128` (filtrado con `isProductCode`: solo GTIN válido o GS1 parseable); QR, UPC y cualquier otra simbología están prohibidos. `CODE-39` se reserva al número de pedido. En cada caja, el `DataMatrix` y el `EAN` están siempre próximos entre sí.
- `tests/fixtures/orders.json` se reconcilia con estos datos.
- `tests/fixtures/ground_truth/README.md` documenta el mapeo y las diferencias
  entre producción y pipeline determinista.
- Los tests de validación consumen estos fixtures y no hacen llamadas de red.

## Política de snapshot

- Los fixtures representan una captura concreta; no se actualizan solos.
- Si producción cambia el formato del Data Matrix, se añade un nuevo snapshot y se
  documenta la fecha.
- Los tests no deben depender de campos volátiles (timestamps, tokens, IDs de
  sesión).

## Autorización

Antes de commitear estos ficheros, el cliente debe confirmar por escrito que los
datos anonimizados pueden formar parte del repositorio y de la suite de tests.
