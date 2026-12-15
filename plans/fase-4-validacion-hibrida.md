# Fase 4 — Validación Híbrida Real y Cierre de la PoC

- **Estado:** Ejecutada con Vertex AI (`gemini-3.8-flash`) el 2026-12-14. Quedan pendientes las decisiones de negocio de §6 y la reconciliación final con datos de producción.
- **Rama:** `feature/phase-3-cli` (los cambios de Fase 4 se apilan sobre la Fase 3; crear `feature/phase-4-hybrid-validation` si se separa en PR propio)
- **Depende de:** Fase 3 cerrada en modo offline (Validación, Telemetría y CLI)
- **Specs afectadas:** `002-code-extraction.md`, `002a-gemini-semantic-parser.md`, `003-order-validation.md`, `004-telemetry-logging.md`, `005-cli-orchestrator.md`
- **Bloquea:** aceptación final de la PoC y entrega al cliente

> **Nota de nomenclatura:** el campo `Fase` de cada spec identifica la fase de módulo (0–5) y no la fase de proyecto. La Fase 4 del proyecto es la validación híbrida real descrita en este plan.

## 0. Contexto y objetivo

La Fase 3 dejó implementado y verificado el pipeline completo en modo offline:
captura, extracción determinista con `zbarimg`, validación contra pedidos, auditoría JSONL y CLI.
La suite `make check` pasa sin red y las 6 muestras se procesan con `ai.enabled: false`.

La Fase 4 tiene como objetivo **verificar el flujo híbrido real** (zbarimg + Gemini),
canonicalizar los GTIN antes de compararlos, reconciliar `tests/fixtures/orders.json`
y `tests/fixtures/ground_truth/` con lo que realmente devuelve la IA, y cerrar la PoC
con evidencia reproducible.

Esta fase no reabre la arquitectura de la Fase 3: solo añade la normalización de SKU,
los tests y fixtures que dependen de la respuesta real, y la documentación de cierre.

> **Nota:** si el paso adicional §10 del plan de Fase 3 ya reconcilia `orders.json` y la
> ground truth con los datos del programa de producción, el alcance de §2.1 y §2.3 se reduce
> a validar lo que dependa de Gemini.

## 1. Prerrequisitos (bloqueantes)

- [x] **Clave real de Vertex AI:** `GEMINI_API_KEY` válida, con red disponible y cuota suficiente.
      La clave usada es de Vertex AI; contra `generativelanguage.googleapis.com` devuelve 403, por
      lo que el proveedor se cambió a `vertex` (proyecto y región en `.env`).
- [x] **Fase 3 integrada:** commit `577f6d1` de `feature/phase-3-cli` con el árbol de trabajo
      congelado y `make check` verde.
- [x] **Deuda de Fase 3:** `tests/Unit/Console/ProcessCaptureCommandTest.php` creado y cubierto
      (exit codes, JSON, tabla, lote y `--help`).
- [ ] **Decisiones de negocio confirmadas** (ver §6): lotes esperados, privacidad de
      `include_raw_codes`, valor por defecto de `fallback_only` y obligatoriedad de la API key
      en modo offline. La ejecución técnica no depende de ellas.

## 2. Alcance

### 2.1. Canonicalización de GTIN/SKU

**Problema:** `OrderValidator` compara con `strtoupper(trim(...))`. Si el pedido guarda un
GTIN-14 (`00888290919888`) y Gemini devuelve un UPC-A de 12 dígitos (`0888290919888`) o un
EAN-13 (`0088290919888`), el SKU no coincide y se generan falsos `MISSING_PRODUCT` y
`UNEXPECTED_PRODUCT` aunque la lectura sea correcta.

**Regla propuesta:**

- `SkuNormalizer::normalize(?string): string` (nuevo `src/Validation/SkuNormalizer.php`).
- `trim` + `strtoupper`.
- Si el valor es numérico y su longitud es una longitud GTIN estándar (`8`, `12`, `13` o `14`),
  se rellena con ceros a la izquierda hasta 14 dígitos.
- Si es alfanumérico (por ejemplo los SKU semánticos de `sample_006`) o numérico de otra
  longitud, se deja tal cual en mayúsculas.
- La normalización se aplica de forma consistente en:
  - `JsonOrderRepository` (claves de pedido y de línea),
  - `OrderValidator` (comparación y agrupación),
  - `CaptureAuditLogFactory` (agrupación de SKU en auditoría).
- `SkuNormalizer` no valida el dígito de control (solo normaliza por longitud); el parser GS1 sí
  lo valida en `(01)`, donde es obligatorio por norma.

### 2.2. Ejecución híbrida real

- [x] Ejecutar las 6 muestras con `ai.enabled: true`, `ai.fallback_only: false` y una clave válida.
- [x] Procesar una muestra individual (`sample_001.jpg`) y el lote completo.
- [x] Verificar en `var/log/scan_audit.jsonl`:
  - 6 líneas JSONL válidas,
  - `aiInvoked: true` en las muestras que requieren IA,
  - `aiModel: "gemini-3.8-flash"` en las muestras que invocan IA,
  - tiempos `cropMs`/`zbarMs`/`aiMs` disponibles en `timings`.
- [x] Documentar el modelo exacto usado y la fecha de la ejecución: `gemini-3.8-flash`,
      Vertex AI, región `global`, 2026-12-14 (primera pasada) y 2026-12-15 (lote final con
      reintento de transporte y timeout de 90 s).

**Evidencia (salida real del lote):**

| Muestra | Pedido | Estado | Discrepancias | Lectura híbrida |
|---|---|---|---|---|
| `sample_001.jpg` | `265495312` | `VALID` | — | SKU `00730822254878`, lote `C4101956`, cad. `2033-05-31`. |
| `sample_002.jpg` | `260456203` | `VALID` | — | SKU `00888290919888` y `00888290919260`, lotes `V00KRSG043`/`V00JLHX0JF`, cad. `2031-07-01`. |
| `sample_003.jpg` | `266578566` | `VALID` | — | SKU `00785810729128`/`00785810729135`, fab. `2026-09-16`/`2026-10-05`, cad. `2031-08-15`/`2031-09-03`. |
| `sample_004.jpg` | — | `extraction_failed` | `OrderCodeNotFound` | Sin `CODE-39` de pedido; falla antes de validar (por diseño). |
| `sample_005.jpg` | `269695803` | `VALID` | — | SKU `00888290921713`, lote `J0041K6 100`, cad. `2031-09-01`. |
| `sample_006.jpg` | `260232850` | `VALID` | — | SKU semánticos `ACUVUE-OASYS-MULTIFOCAL-5.00-MID` y `...-3.00-HIGH`, cad. `2031-07-01`/`2031-06-01`. |

> La primera pasada reveló dos errores de fixture: los GTIN de `sample_002` y `sample_003`
> estaban tomados de una hipótesis previa y no de la etiqueta GS1. Se corrigieron con los
> valores impresos y validados por dígito de control. También se aclaró que las fechas grandes
> de `sample_003` eran de fabricación `(11)`, no de caducidad `(17)`.
>
> **Lote final (2026-12-15):** 5 `valid` + `sample_004` `extraction_failed` por diseño; 6 líneas
> JSONL con `ai_model: "gemini-3.8-flash"` y `hybrid_barcode_success_rate: 100` en las muestras
> procesadas. `sample_002` y `sample_005` tardaron 34 s y 63 s respectivamente; el reintento y el
> timeout de 90 s evitaron los fallos intermitentes observados antes.


### 2.3. Reconciliación de fixtures

- [x] Comparar los SKU, lotes, fechas de fabricación y caducidades devueltos por Gemini con
  `tests/fixtures/orders.json` y `tests/fixtures/ground_truth/README.md`.
- [x] Corregir `orders.json` con los valores reales confirmados (sin inventar códigos):
  `sample_002` → `00888290919888`/`00888290919260`; `sample_003` →
  `00785810729128`/`00785810729135`.
- [x] Mantener `expected_batch: null` porque el pedido no exige un lote concreto; los lotes
  observados (`V00KRSG043`, `V00JLHX0JF`, `W62032459`, `W62034993`, `C4101956`,
  `J0041K6 100`) se documentan en ground truth.
- [x] Actualizar la tabla de ground truth con: muestra, pedido, SKU, lote, caducidad, estado
  esperado y observaciones.
- [x] Añadir o ajustar los tests de regresión para que reflejen los valores confirmados.

### 2.4. Cierre de decisiones pendientes

- Lotes esperados por línea de pedido.
- `include_raw_codes` por defecto y tratamiento de privacidad en auditoría.
- `fallback_only` por defecto en producción.
- [x] API key en offline: solo obligatoria con `ai.enabled: true`; el modo determinista GS1
  funciona sin clave.
- Clasificación de errores de autenticación de Gemini (401/403): ¿`configuration_error`,
  `extraction_failed` o un estado propio?

### 2.5. Decoder compuesto para Data Matrix (2026-12-15)

- [x] Confirmar que `zbarimg` (ZBar) no soporta Data Matrix y que era la causa de que el modo
  offline solo leyera `sample_001`.
- [x] Evaluar alternativas con las 6 muestras reales: `ZXingReader` 1.4.0 (paquete Debian) no
  decodifica Data Matrix en estas fotos; `dmtxread` (libdmtx) sí.
- [x] Integrar `DmtxBarcodeDecoder` + `CompositeBarcodeDecoder` y añadir `dmtx-utils` al
  `Dockerfile`.
- [x] Calibrar `decoder.data_matrix_scan_gap`: con `64` px, `dmtxread` decodifica `sample_002`
  (`IN000792`), `sample_005` (GS1 completo) y los dos Data Matrix de `sample_006` en 5–8 s por
  imagen. Sin rejilla, libdmtx tarda ~2 min por captura de 2048×1536.
- [x] Decodificar la región de pedido solo con `zbarimg` (`orderDecoder`), porque el pedido es
  `CODE-39`.
- [ ] `sample_003`: libdmtx no decodifica su Data Matrix ni con la rejilla por defecto ni con
  `-q 90`. Requiere preprocesado (ROI, enderezado, escalado) o el respaldo de la IA; queda como
  siguiente paso.
- **Discrepancia detectada:** el Data Matrix de `sample_005` decodificado por libdmtx contiene el
  lote `J0041K61Q0`, mientras que la ground truth registra `J0041K6100` (lectura de la IA). El
  valor va dentro del símbolo con corrección de errores, así que `J0041K61Q0` es la lectura
  determinista; se deja pendiente la reconciliación con el dato de producción antes de tocar el
  fixture.

## 3. Fuera de alcance

- Nuevos módulos de dominio o cambios de arquitectura.
- Cámara física, interfaz web o integración con ERP.
- Instrumentación fina de `zbarimg`/IA más allá de lo que ya exponga Extracción.
- Optimización de rendimiento o despliegue en producción.

## 4. Plan de trabajo (test primero)

### 4.1. `SkuNormalizer` + tests

- [x] `tests/Unit/Validation/SkuNormalizerTest.php`:
  - `trim` y mayúsculas en SKU alfanumérico,
  - `888290921713` (12) → `00888290921713`,
  - `0730822254878` (13) → `00730822254878`,
  - `123456789` (9, no GTIN) permanece igual,
  - GTIN-14 ya canónico no cambia,
  - vacío.
- [x] `tests/Unit/Validation/OrderValidatorTest.php`: pedido con GTIN-14 contra extracción
      UPC-A/EAN-13 ⇒ sin discrepancias.
- [x] `tests/Unit/Validation/JsonOrderRepositoryTest.php`: claves normalizadas al cargar,
      incluidas dos formas GTIN del mismo SKU.
- [x] `tests/Unit/Telemetry/CaptureAuditLogFactoryTest.php`: agrupación por SKU canónico
      (cubierto por la normalización compartida; sin test específico adicional).
- [x] Implementar `SkuNormalizer` y sustituir `strtoupper(trim(...))` en los tres puntos.

### 4.2. Ejecución híbrida real

- [x] Configurar `GEMINI_API_KEY`, `GEMINI_PROJECT_ID` y `GEMINI_LOCATION` fuera del repositorio.
- [x] Ejecutar `make console ARGS="scan:process sample_001.jpg --format=json"`.
- [x] Ejecutar el lote completo y guardar salida JSON + JSONL como evidencia.
- [x] Revisar `aiInvoked`, `aiModel`, tasas y estados.
- [x] Repetir tras cada ajuste de fixtures y del prompt.

### 4.3. Fixtures y ground truth

- [x] Actualizar `tests/fixtures/orders.json` con los valores confirmados.
- [x] Actualizar `tests/fixtures/ground_truth/README.md` con la evidencia.
- [x] Añadir/ajustar tests de regresión de las 6 muestras.
- [x] Verificar que `sample_004` sigue fallando en Extracción (`OrderCodeNotFoundException`)
      y que `sample_006` usa SKU semánticos, no GTIN.

### 4.4. Documentación y cierre

- [x] Actualizar el estado de las specs 002, 002a y 003 a “verificado híbrido”.
- [x] Actualizar `AGENTS.md` con el estado final de fases.
- [x] Mantener `plans/` como histórico del proyecto.
- [ ] `make check` verde (se ejecuta antes del commit de cierre).
- [ ] Commit/PR de cierre en inglés.

## 5. Criterios de aceptación

1. **GTIN:** un pedido con GTIN-14 valida correctamente una extracción UPC-A/EAN-13 del mismo
   producto y no genera discrepancias de SKU.
2. **Híbrido real:** las 6 muestras se procesan con Vertex AI real sin excepciones no capturadas
   y generan 6 entradas JSONL válidas.
3. **Fixtures:** los SKU, lotes y caducidades de `orders.json` coinciden con lo observado en la
   ejecución real y están documentados en ground truth.
4. **Regresión:** `make check` sigue verde y no depende de red; el E2E real se ejecuta solo con
   clave válida y variables de proyecto, y no forma parte de la suite automática.
5. **Estados esperados:** `sample_001`–`sample_003`, `sample_005` y `sample_006` válidas;
   `sample_004` `extraction_failed`; todas documentadas en ground truth.
6. **Cierre:** specs y AGENTS.md reflejan la verificación híbrida; las decisiones de negocio de
   §6 quedan explícitamente pendientes de confirmación del cliente.

## 6. Decisiones pendientes de confirmar

| Decisión | Opciones | Responsable |
|---|---|---|
| Canonicalización GTIN | longitudes 8/12/13/14 → 14; otras longitudes intactas | Producto/Técnico |
| Lotes esperados | completar `expected_batch` o dejar `null` | Cliente |
| `include_raw_codes` | `true` (trazabilidad) o `false` (privacidad) | Cliente |
| `fallback_only` por defecto | `true` (coste) o `false` (cobertura) | Producto |
| API key en offline | solo obligatoria si `ai.enabled: true` (resuelto) | Técnico |
| Error de autenticación | `configuration_error`, `extraction_failed` o estado propio | Técnico |

## 7. Riesgos y mitigaciones

- **Cuota/red de Gemini:** ejecutar primero una sola muestra y guardar la salida; no bloquear
  `make check` por red.
- **Respuestas no deterministas:** fijar modelo y temperatura; documentar la fecha y el modelo
  de cada evidencia.
- **Fixtures inventados:** no completar SKU/lotes “a ojo”; solo con lectura verificable o
  confirmación del cliente.
- **GTIN no estándar:** si aparecen SKU numéricos internos, no padding ciego; revisar caso a caso.
- **Privacidad:** decidir `include_raw_codes` antes de compartir logs fuera del equipo.

## 8. Checklist de salida

- [x] `SkuNormalizer` implementado y cubierto por tests.
- [x] GTIN 12/13/14 validado contra pedidos.
- [x] 6 muestras procesadas con Vertex AI real y evidencia guardada.
- [x] `orders.json` y ground truth reconciliados con las etiquetas y la salida real.
- [x] Specs 002, 002a, 002c y 003 en “verificado híbrido”.
- [x] GTIN validado por dígito de control en el parser GS1 y agrupación por GTIN+lote.
- [x] `AGENTS.md` actualizado.
- [ ] `make check` verde.
- [ ] Commit de cierre en inglés.

## 9. Limitaciones conocidas y siguientes pasos

- **Datos de producción:** la ground truth actual se apoya en las etiquetas visibles y en la
  salida de `gemini-3.8-flash`; cuando el cliente entregue el programa de producción, sus valores
  prevalecen y la tabla se reconcilia de nuevo.
- **Dígito de control GTIN:** el parser GS1 valida el check digit de `(01)` y descarta lecturas
  corruptas. `SkuNormalizer` sigue normalizando por longitud (no valida check digit) para no
  alterar SKUs internos numéricos que no sean GTIN.
- **Agrupación offline por GTIN+lote:** dos cajas del mismo SKU con lotes distintos ya no se
  fusionan. Si un código solo aporta GTIN (sin lote ni serie), se asocia al primer producto
  compatible del mismo GTIN; con varios lotes distintos esa asociación es ambigua y se documenta
  como limitación.
- **Prompt sensible a la resolución:** `mediaResolution: MEDIA_RESOLUTION_HIGH` fue necesario para
  que el modelo distinguiera `(11)` de `(17)`; con resolución menor confundía fabricación con
  caducidad. Mantener esta opción al cambiar de modelo.
- **Latencia intermitente de Vertex:** `sample_002` llegó a superar los 30 s y sufrió timeouts
  esporádicos. El timeout se elevó a 90 s y `GeminiSemanticParser` reintenta una vez los errores
  de transporte (`maxAttempts: 2`); los errores HTTP 4xx/5xx no se reintentan.
- **Parser GS1 offline:** con `ai.enabled: false`, `Gs1DeterministicParser` interpreta los element
  strings GS1 que decodifican `zbarimg` (1D/QR) y `dmtxread` (Data Matrix) sin red. Es la base de
  la suite E2E offline y de las ejecuciones sin API key.
- **Data Matrix en `sample_003`:** la rejilla de libdmtx (`data_matrix_scan_gap: 64`) no alcanza
  su símbolo; el modo híbrido lo rescata con IA y el modo offline sigue dependiendo de
  preprocesado. `sample_004` no tiene código de pedido y falla por diseño.
- **Fixtures de ejemplo de producción:** `tests/fixtures/production_data/README.md` y
  `example.json` documentan el formato esperado; faltan los datos reales del cliente.
