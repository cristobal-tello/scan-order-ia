# Fase 3 — Equipo A: Módulo de Validación

- **Estado:** Implementado y verificado con tests unitarios y modo offline. Incluye el paso adicional §10 de reconciliación con datos de producción, que puede adelantar la canonicalización GTIN y los fixtures definitivos desde la Fase 4. Lo que no cubra producción se cierra en la Fase 4 (`plans/fase-4-validacion-hibrida.md`).
- **Spec:** `specs/003-order-validation.md`
- **Módulo:** `ScanOrderIa\Validation`
- **Rama base de la fase:** `feature/phase-3` (ya creada desde `feature/phase-2-extraction`)
- **Rama de trabajo:** `feature/phase-3-validation` (crear desde `feature/phase-3`)
- **Depende de:** `ScanOrderIa\Extraction\ExtractionResult` y `ExtractedProduct` (Spec 002, ya implementados)
- **Bloquea a:** Equipo B (necesita `ValidationReport`) y Equipo C (necesita `OrderValidatorInterface` y los pedidos de prueba)

## 0. Regla de oro

Nada se implementa antes de tener su test rojo. Cada tarea de este plan se entrega con:

1. Test escrito y fallando (o justificación de por qué no aplica).
2. Implementación mínima.
3. `make check` verde (`cs` + `stan` + `test`).

No tocar `src/Extraction/`, `tests/Unit/Extraction/` ni los ficheros de otros equipos (`src/Telemetry/`, `src/Console/`, `src/Application/`). Si se detecta un defecto en Extracción, se documenta y se avisa; no se corrige desde esta rama.

## 1. Preparación

- [ ] Leer `specs/003-order-validation.md` completa y `AGENTS.md` (reglas de inmutabilidad y PHP 8.1).
- [ ] Crear la rama desde la base de la fase: `git switch feature/phase-3 && git switch -c feature/phase-3-validation`.
- [ ] Ejecutar `make check` antes de escribir nada y guardar la salida como línea base.
- [ ] Confirmar con el responsable del proyecto esta decisión (afecta al contrato):
  - `tests/fixtures/orders.json` será la fuente de pedidos de la PoC; no se crea `config/orders_mock.json` duplicado.
- [ ] Trabajar con las **6 muestras canónicas** (`sample_001.jpg` … `sample_006.jpg`). Las muestras `001`–`003` son las originales y el cliente añadió `004`–`006` durante esta fase; la spec ya está actualizada.

## 2. Contratos a implementar (congelados por la spec)

Crear en `src/Validation/`:

| Fichero | Tipo |
|---|---|
| `ValidationStatus.php` | Enum string (`VALID`, `INVALID`) |
| `DiscrepancyType.php` | Enum string (6 casos de la spec) |
| `ExpectedOrderLine.php` | DTO `final` + `readonly` |
| `ExpectedOrder.php` | DTO `final` + `readonly` |
| `ValidationDiscrepancy.php` | DTO `final` + `readonly` |
| `ValidationReport.php` | DTO `final` + `readonly` |
| `OrderRepositoryInterface.php` | Puerto |
| `JsonOrderRepository.php` | Adaptador |
| `OrderValidatorInterface.php` | Puerto |
| `OrderValidator.php` | Servicio de dominio |
| `Exception/OrderRepositoryException.php` | Excepción de dominio |

Notas de implementación:

- PHP 8.1: `final class` con propiedades `readonly`, **no** `final readonly class`.
- `ValidationReport`: calcular `status` e `isValid` dentro del constructor a partir de `$discrepancies` (`[]` ⇒ `VALID`/`true`), para que nunca puedan quedar incoherentes. Añadir PHPDoc `list<...>` en todos los arrays.
- Los DTOs no leen ficheros, no formatean fechas y no lanzan excepciones de infraestructura.
- `JsonOrderRepository` recibe la ruta en el constructor (no la hardcodea) y normaliza las claves al cargar (`trim` + `strtoupper`).

## 3. Decisiones de interpretación (documentarlas en la spec)

La spec deja varios puntos ambiguos. Antes de programar, añadir una sección **“Decisiones de interpretación”** a `specs/003-order-validation.md` con esta propuesta:

1. **SKU ausente vs. cantidad distinta**
   - SKU que no aparece en la captura ⇒ `MISSING_PRODUCT`.
   - SKU que aparece en la captura pero no en el pedido ⇒ `UNEXPECTED_PRODUCT`.
   - SKU presente en ambos lados con cantidad distinta (de menos **o de más**) ⇒ `QUANTITY_MISMATCH` con contexto `['expected' => n, 'actual' => m]`.
   - Motivo: el enum ya separa “producto” de “cantidad” y el criterio de aceptación 4 exige `QUANTITY_MISMATCH` para 2 esperadas / 1 detectada.
2. **Lotes**
   - Solo se comprueba si `expectedBatch !== null`.
   - Se comparan los lotes de todas las unidades extraídas de ese SKU (normalizados). Si **alguna** unidad no coincide (incluido lote `null` cuando el pedido lo exige), se emite **una** discrepancia `BATCH_MISMATCH` por SKU, con el lote esperado y los detectados en `context`.
3. **Caducidad**
   - Comparación por fecha (`Y-m-d`), sin horas: `expirationDate < referenceDate->format('Y-m-d')` ⇒ `EXPIRED_PRODUCT`.
   - `expirationDate === referenceDate` **no** está caducado.
   - Fecha con formato inválido: se ignora (se trata como metadato ausente) y se documenta. No inventar discrepancias nuevas fuera del enum.
4. **Normalización**
   - `orderNumber`, `sku` y `batch` se comparan con `strtoupper(trim(...))`.
   - La agrupación por SKU usa la clave normalizada, pero el informe conserva los `ExtractedProduct` originales.
5. **Orden determinista del informe**
   - Primero `ORDER_NOT_FOUND` (si aplica), después las líneas del pedido en su orden, después los SKUs sobrantes ordenados alfabéticamente. Así el E2E compara listas sin ambigüedad.
6. **Líneas duplicadas en el pedido**
   - Si el JSON trae el mismo SKU repetido, se suman cantidades al agregar (y se documenta). Alternativa aceptable: lanzar `OrderRepositoryException` por fixture inválido; elegir una y no improvisar después.

## 4. Tests primero (obligatorio)

### 4.1. `tests/Unit/Validation/JsonOrderRepositoryTest.php`

- [ ] Carga el fixture real y devuelve un `ExpectedOrder` con sus líneas.
- [ ] Devuelve `null` si el pedido no existe.
- [ ] Lanza `OrderRepositoryException` si el fichero no existe.
- [ ] Lanza `OrderRepositoryException` si el JSON está corrupto.
- [ ] Lanza `OrderRepositoryException` si falta la clave `orders`.
- [ ] Lanza `OrderRepositoryException` si una línea no trae `sku` o `quantity` válidos.
- [ ] `findByOrderNumber(' ord-2026-001 ')` encuentra `ORD-2026-001` (normalización).

### 4.2. `tests/Unit/Validation/OrderValidatorTest.php`

Cubrir, como mínimo, los 5 criterios de aceptación de la spec más estos bordes:

- [ ] **Criterio 1:** pedido 100 % válido ⇒ `VALID`, `isValid === true`, `discrepancies === []`.
- [ ] **Criterio 2:** pedido inexistente ⇒ `INVALID` + una sola discrepancia `ORDER_NOT_FOUND`.
- [ ] **Criterio 3:** `[SKU-A, SKU-B]` esperados vs `[SKU-A, SKU-C]` detectados ⇒ `MISSING_PRODUCT` (B) y `UNEXPECTED_PRODUCT` (C).
- [ ] **Criterio 4:** 2 esperadas de SKU-A, 1 detectada ⇒ `QUANTITY_MISMATCH` con `expected: 2, actual: 1`.
- [ ] **Criterio 5:** `expirationDate = 2026-01-15` y `referenceDate = 2026-12-13` ⇒ `EXPIRED_PRODUCT`.
- [ ] Precio de la decisión 1: SKU presente con 1 unidad de más ⇒ `QUANTITY_MISMATCH` (`expected: 1, actual: 2`), **no** `UNEXPECTED_PRODUCT`.
- [ ] `BATCH_MISMATCH`: lote esperado `LOT-99A`, detectado `LOT-00B`.
- [ ] Lote esperado `null` ⇒ no se comprueba lote.
- [ ] Producto sin `expirationDate` (`null`) ⇒ no caducado.
- [ ] Caducidad justo el día de referencia ⇒ válido.
- [ ] Varias discrepancias simultáneas ⇒ se devuelven todas (no cortocircuitar).
- [ ] Normalización de SKU y lote (`' sku-1001 '` vs `sku-1001`).
- [ ] `validatedAt` poblado y `extractedProducts` contiene la lista original.
- [ ] El validador no muta ni ordena la lista de productos extraídos del resultado.

### 4.3. `tests/Integration/Validation/ValidationRegressionTest.php`

- [ ] Con el `orders.json` real y un `ExtractionResult` construido para cada muestra canónica, el informe coincide con el estado esperado documentado en el fixture.
- [ ] Pedido válido, pedido con faltante/sobrante y pedido caducado, usando exactamente las líneas del JSON (no datos inventados inline).

## 5. Fixtures y ground truth (requisito bloqueante de fase)

> `tests/fixtures/orders.json` es **MUST**: sin los pedidos reales de las 6 muestras, los criterios E2E de las specs 003, 004 y 005 no se pueden cumplir y la fase no se puede cerrar.

- [ ] Crear `tests/fixtures/orders.json` con el esquema exacto de la spec (`orders` → `order_number`, `customer_reference`, `lines` → `sku`, `quantity`, `expected_batch`).
- [ ] Incluir los pedidos reales de las **6 muestras**:
  - Muestra 1 (`sample_001`): pedido 100 % válido.
  - Muestra 2 (`sample_002`): pedido con faltante/sobrante.
  - Muestra 3 (`sample_003`): pedido con caducidad o lote incorrecto.
  - Muestras 4–6 (`sample_004`–`sample_006`, añadidas por el cliente): pedido correspondiente y estado esperado de cada una.
  - Pedidos adicionales para los tests unitarios (cantidad, lote, caducado, desconocido).
- [ ] Obtener los números de pedido reales de las fotos antes de inventarlos. Dentro del contenedor:
  `make test` no sirve para esto; usar `docker compose run --rm app sh -c "zbarimg --quiet tests/fixtures/samples/sample_001.jpg"` (repetir para las 6 muestras, `001`–`006`).
- [ ] Documentar el mapeo muestra → pedido → estado esperado en `tests/fixtures/ground_truth/README.md` (o en el propio `orders.json` bajo una clave `_meta` si se prefiere; no mezclar con el esquema que consume el repositorio).
- [ ] No duplicar el JSON en `config/`. El Equipo C recibirá la ruta `tests/fixtures/orders.json` como valor por defecto del bootstrap.

## 6. Implementación (después de los tests)

1. [ ] Enums y DTOs.
2. [ ] `JsonOrderRepository`:
   - Leer con `file_get_contents`, validar `false`, `json_decode(..., true, 512, JSON_THROW_ON_ERROR)`.
   - Validar estructura y tipos; cualquier anomalía ⇒ `OrderRepositoryException` con mensaje accionable.
   - Indexar por `strtoupper(trim(order_number))` al construir, no en cada búsqueda.
3. [ ] `OrderValidator::validate()`:
   - Si no hay pedido ⇒ informe `INVALID` con `ORDER_NOT_FOUND` y `extractedProducts` igualmente poblados.
   - Agregar detectados por SKU normalizado.
   - Recorrer líneas esperadas y generar discrepancias según las decisiones del punto 3.
   - Recorrer SKUs sobrantes.
   - Construir `ValidationReport` con `new \DateTimeImmutable()`.
4. [ ] PHPDoc de arrays (`list<ExpectedOrderLine>`, `list<ValidationDiscrepancy>`, `array<string, scalar|null>`) para que PHPStan nivel 9 no necesite `@phpstan-ignore`.

## 7. Criterios de aceptación (mapeo explícito)

| Criterio de la spec | Test |
|---|---|
| 1. Pedido válido | `OrderValidatorTest::testValidOrder...` |
| 2. Pedido inexistente | `OrderValidatorTest::testOrderNotFound...` |
| 3. Faltante + sobrante | `OrderValidatorTest::testMissingAndUnexpected...` |
| 4. Cantidad | `OrderValidatorTest::testQuantityMismatch...` |
| 5. Caducado | `OrderValidatorTest::testExpiredProduct...` |
| 6. E2E 6 muestras | `ValidationRegressionTest` (datos reales) — el flujo completo lo cierra el Equipo C |

## 8. Entrega y calidad

- [ ] `make check` verde sin tests saltados ni “risky”.
- [ ] Actualizar `specs/003-order-validation.md`: estado → “Implementado / Verificado” y sección de decisiones.
- [ ] Actualizar `AGENTS.md`: añadir `ScanOrderIa\Validation` y el fixture `orders.json` en la estructura.
- [ ] Commits atómicos en inglés, p. ej. `feat(validation): add order domain contracts`, `feat(validation): add json order repository`, `feat(validation): implement order validator`, `test(validation): cover acceptance criteria`.
- [ ] Push de la rama y PR a `main` (o a la rama de integración que se acuerde), describiendo decisiones y limitaciones.

## 9. Checklist de revisión (para cuando el equipo termine)

- [ ] Existen los 11 ficheros de `src/Validation/` y ninguno usa `final readonly class`.
- [ ] `tests/fixtures/orders.json` es válido y sus pedidos están vinculados a muestras reales.
- [ ] `grep -r "phpstan-ignore" src/Validation tests/Unit/Validation tests/Integration/Validation` no devuelve nada.
- [ ] Los 5 criterios de aceptación tienen test con nombre reconocible.
- [ ] `make check` verde en local y en el PR.
- [ ] La spec actualizada contiene las decisiones de interpretación (cantidad, lote, caducidad, normalización).
- [ ] No hay cambios fuera de `src/Validation/`, `tests/**/Validation/`, `tests/fixtures/orders.json`, `tests/fixtures/ground_truth/`, `specs/003-*` y `AGENTS.md`.

## 10. Paso adicional (Fase 3): reconciliación con datos de producción

> **Origen:** el cliente puede aportar, por cada foto, el contenido escaneado por el programa que ya está en producción (Data Matrix y otros códigos; el cliente los llama «QR» por error) y los campos que ese programa interpreta. Esta información es la **fuente preferente** para cerrar los fixtures, por delante de la lectura manual y de la respuesta de Gemini.

### 10.1. Entrada esperada

Un registro por muestra (JSON o CSV), con:

- `sample`: `sample_001.jpg` … `sample_006.jpg`.
- `production_result`: `valid` / `invalid` / `error` y mensaje, si existe.
- `codes`: lista de códigos leídos, cada uno con:
  - `symbology`: `DataMatrix`, `CODE-39`, `EAN-13`, `UPC-A`, `GS1-128`, etc.
  - `raw`: payload literal completo, sin truncar ni resumir.
  - `role`: `order` o `product`.
  - `parsed`: `order_number`, `sku`, `gtin`, `batch`, `manufacturing_date`, `expiration_date`, `description`, `quantity` (o `null` si producción no lo interpreta).

Reglas:

- Enviar el payload crudo tal cual, especialmente si es una URL, JSON o base64.
- Fechas en formato `YYYY-MM-DD`.
- Si una foto tiene varios códigos, incluirlos todos.
- No incluir datos personales del cliente; solo pedido, producto, lote y fechas.

### 10.2. Ubicación y privacidad

- Si el cliente autoriza su uso como fixture anonimizado: `tests/fixtures/production_data/`.
- Si no lo autoriza: `var/production_data/` (ignorado por Git) y solo se commitean los fixtures derivados (`orders.json` y ground truth) sin datos sensibles.
- Nunca commitear payloads con datos personales, direcciones, importes o identificadores de cliente.

### 10.3. Tareas

- [ ] Recibir y validar los registros de las 6 muestras; documentar las que falten.
- [ ] Contrastar `order_number` y `sku`/`gtin` con `tests/fixtures/orders.json`.
- [ ] Actualizar `orders.json` con los valores confirmados: `sku`, `quantity` y `expected_batch` cuando producción lo aporte. No inventar valores ausentes.
- [ ] Actualizar `tests/fixtures/ground_truth/README.md` con el mapeo real y la comparación producción vs. pipeline actual.
- [ ] Implementar o ajustar `SkuNormalizer` según los formatos reales (GTIN-8/12/13/14) y aplicarlo en repositorio, validador y auditoría.
- [ ] Añadir tests de regresión con los valores confirmados, sin red.
- [ ] Comparar, por muestra, qué campos aporta producción, cuáles el pipeline determinista y cuáles requieren Gemini.
- [ ] Actualizar las specs 003/004/005 y el plan de Fase 4 con lo que quede realmente pendiente.
- [ ] `make check` verde.

### 10.4. Criterios de aceptación del paso

1. Las 6 muestras tienen datos de producción registrados o una justificación documentada de su ausencia.
2. `orders.json` y ground truth coinciden con los datos de producción; no queda ningún valor inventado.
3. Los tests de validación usan los SKU/lotes/fechas confirmados y pasan sin red.
4. Se documenta explícitamente qué campos dependen todavía de Gemini.
5. `make check` sigue verde.

### 10.5. Impacto en la decisión de licencia

La tabla de comparación debe responder:

- ¿Qué porcentaje de los datos necesarios ya vienen en el Data Matrix/códigos de producción?
- ¿Qué añade el pipeline determinista?
- ¿Qué queda exclusivamente para Gemini?

Si producción ya cubre pedido, SKU, lote y fechas en la mayoría de muestras, la licencia de Gemini puede no ser necesaria o quedar reducida a un respaldo visual. Si el Data Matrix solo contiene un identificador, Gemini o una consulta al ERP siguen siendo necesarios.
