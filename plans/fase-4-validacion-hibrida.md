# Fase 4 — Validación Híbrida Real y Cierre de la PoC

- **Estado:** Pendiente de inicio
- **Rama prevista:** `feature/phase-4-hybrid-validation` (crear desde `feature/phase-3-cli` una vez integrada la Fase 3, o desde `main` tras el merge)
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

- [ ] **Clave real de Gemini:** `GEMINI_API_KEY` válida, con red disponible y cuota suficiente.
      La clave placeholder `your-api-key-here` provoca HTTP 400 y no permite validar nada.
- [ ] **Fase 3 integrada:** commit/PR de `feature/phase-3-cli` revisado y mergeado (o al menos
      con el árbol de trabajo congelado y `make check` verde).
- [ ] **Deuda de Fase 3:** crear `tests/Unit/Console/ProcessCaptureCommandTest.php` según el
      plan `plans/fase-3-equipo-c-cli.md` §4.3 (exit codes, JSON, tabla, lote, `--help`).
      Para aislarlo sin disco ni red hará falta inyectar en el comando las dependencias
      (factoría de servicios, resolvedor de targets y ejecutor del caso de uso).
- [ ] **Decisiones de negocio confirmadas** (ver §6): lotes esperados, privacidad de
      `include_raw_codes`, valor por defecto de `fallback_only` y obligatoriedad de la API key
      en modo offline.

## 2. Alcance

### 2.1. Canonicalización de GTIN/SKU

**Problema:** `OrderValidator` compara con `strtoupper(trim(...))`. Si el pedido guarda un
GTIN-14 (`00088299019888`) y Gemini devuelve un UPC-A de 12 dígitos (`088299019888`) o un
EAN-13 (`0088299019888`), el SKU no coincide y se generan falsos `MISSING_PRODUCT` y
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
- No se valida el dígito de control en esta fase; se documenta como posible mejora futura.

### 2.2. Ejecución híbrida real

- Ejecutar las 6 muestras con `ai.enabled: true`, `ai.fallback_only: false` y una clave válida.
- Procesar una muestra individual (`sample_001.jpg`) y el lote completo.
- Verificar en `var/log/scan_audit.jsonl`:
  - 6 líneas JSONL válidas,
  - `aiInvoked: true` en las muestras que requieren IA,
  - `aiModel` poblado solo cuando corresponda,
  - tiempos `cropMs`/`zbarMs`/`aiMs` (si Extracción ya expone instrumentación) o su limitación.
- Documentar el modelo exacto usado y la fecha de la ejecución.

### 2.3. Reconciliación de fixtures

- Comparar los SKU, lotes, fechas de fabricación y caducidades devueltos por Gemini con
  `tests/fixtures/orders.json` y `tests/fixtures/ground_truth/README.md`.
- Corregir `orders.json` con los valores reales confirmados (sin inventar códigos).
- Completar `expected_batch` cuando el lote sea legible y verificable; si no lo es, mantener
  `null` y documentarlo.
- Actualizar la tabla de ground truth con: muestra, pedido, SKU, lote, caducidad, estado
  esperado y observaciones.
- Añadir o ajustar los tests de regresión para que reflejen los valores confirmados.

### 2.4. Cierre de decisiones pendientes

- Lotes esperados por línea de pedido.
- `include_raw_codes` por defecto y tratamiento de privacidad en auditoría.
- `fallback_only` por defecto en producción.
- ¿La API key sigue siendo obligatoria con `ai.enabled: false`?
- Clasificación de errores de autenticación de Gemini (401/403): ¿`configuration_error`,
  `extraction_failed` o un estado propio?

## 3. Fuera de alcance

- Nuevos módulos de dominio o cambios de arquitectura.
- Cámara física, interfaz web o integración con ERP.
- Instrumentación fina de `zbarimg`/IA más allá de lo que ya exponga Extracción.
- Optimización de rendimiento o despliegue en producción.

## 4. Plan de trabajo (test primero)

### 4.1. `SkuNormalizer` + tests

- [ ] `tests/Unit/Validation/SkuNormalizerTest.php`:
  - `trim` y mayúsculas en SKU alfanumérico,
  - `088299019888` (12) → `00088299019888`,
  - `0088299019888` (13) → `00088299019888`,
  - `8829901988` (10, no GTIN) permanece igual,
  - GTIN-14 ya canónico no cambia,
  - `null`/vacío.
- [ ] `tests/Unit/Validation/OrderValidatorTest.php`: pedido con GTIN-14 contra extracción
      UPC-A/EAN-13 ⇒ sin discrepancias.
- [ ] `tests/Unit/Validation/JsonOrderRepositoryTest.php`: claves normalizadas al cargar.
- [ ] `tests/Unit/Telemetry/CaptureAuditLogFactoryTest.php`: agrupación por SKU canónico.
- [ ] Implementar `SkuNormalizer` y sustituir `strtoupper(trim(...))` en los tres puntos.

### 4.2. Ejecución híbrida real

- [ ] Configurar `GEMINI_API_KEY` válida fuera del repositorio.
- [ ] Ejecutar `make console ARGS="scan:process sample_001.jpg --format=json"`.
- [ ] Ejecutar el lote completo y guardar salida JSON + JSONL como evidencia.
- [ ] Revisar `aiInvoked`, `aiModel`, tasas y estados.
- [ ] Repetir tras cada ajuste de fixtures.

### 4.3. Fixtures y ground truth

- [ ] Actualizar `tests/fixtures/orders.json` con los valores confirmados.
- [ ] Actualizar `tests/fixtures/ground_truth/README.md` con la evidencia.
- [ ] Añadir/ajustar tests de regresión de las 6 muestras.
- [ ] Verificar que `sample_004` sigue fallando en Extracción (`OrderCodeNotFoundException`)
      y que `sample_006` usa SKU semánticos, no GTIN.

### 4.4. Documentación y cierre

- [ ] Actualizar el estado de las specs 002, 002a, 003, 004 y 005 de
      “verificado offline” a “verificado híbrido”.
- [ ] Actualizar `AGENTS.md` con el estado final de fases.
- [ ] Decidir el destino de `plans/` (commitear como histórico o eliminar).
- [ ] `make check` verde.
- [ ] Commit/PR de cierre en inglés.

## 5. Criterios de aceptación

1. **GTIN:** un pedido con GTIN-14 valida correctamente una extracción UPC-A/EAN-13 del mismo
   producto y no genera discrepancias de SKU.
2. **Híbrido real:** las 6 muestras se procesan con Gemini real sin excepciones no capturadas
   y generan 6 entradas JSONL válidas.
3. **Fixtures:** los SKU, lotes y caducidades de `orders.json` coinciden con lo observado en la
   ejecución real y están documentados en ground truth.
4. **Regresión:** `make check` sigue verde y no depende de red; el E2E real se ejecuta solo con
   `RUN_E2E=1` y clave válida, y se marca como *skipped* si faltan.
5. **Estados esperados:** `sample_001` válida; `sample_004` `extraction_failed`; el resto con el
   estado que resulte de la reconciliación y documentado.
6. **Cierre:** specs y AGENTS.md reflejan la verificación híbrida y las decisiones de negocio.

## 6. Decisiones pendientes de confirmar

| Decisión | Opciones | Responsable |
|---|---|---|
| Canonicalización GTIN | longitudes 8/12/13/14 → 14; otras longitudes intactas | Producto/Técnico |
| Lotes esperados | completar `expected_batch` o dejar `null` | Cliente |
| `include_raw_codes` | `true` (trazabilidad) o `false` (privacidad) | Cliente |
| `fallback_only` por defecto | `true` (coste) o `false` (cobertura) | Producto |
| API key en offline | obligatoria o solo si `ai.enabled: true` | Técnico |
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

- [ ] `SkuNormalizer` implementado y cubierto por tests.
- [ ] GTIN 12/13/14 validado contra pedidos.
- [ ] 6 muestras procesadas con Gemini real y evidencia guardada.
- [ ] `orders.json` y ground truth reconciliados.
- [ ] Specs 002, 002a, 003, 004 y 005 en “verificado híbrido”.
- [ ] `AGENTS.md` actualizado.
- [ ] `make check` verde.
- [ ] Commit/PR de cierre.
