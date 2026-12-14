# Fase 3 — Equipo B: Telemetría y Auditoría

- **Estado:** Implementado y verificado en modo offline. Las métricas con Gemini real se completan en la Fase 4 (`plans/fase-4-validacion-hibrida.md`).
- **Spec:** `specs/004-telemetry-logging.md`
- **Módulo:** `ScanOrderIa\Telemetry`
- **Rama base de la fase:** `feature/phase-3` (ya creada desde `feature/phase-2-extraction`)
- **Rama de trabajo:** `feature/phase-3-telemetry` (crear desde `feature/phase-3`)
- **Depende de:** `CapturedImage` (Spec 001), `ExtractionResult` (Spec 002), `ValidationReport` (Spec 003, Equipo A)
- **Bloquea a:** Equipo C (el orquestador necesita `AuditLoggerInterface` y la fábrica de `CaptureAuditLog`)

## 0. Regla de oro

Test primero, implementación después, `make check` verde en cada entrega. No tocar `src/Validation/`, `src/Extraction/`, `src/Console/`, `src/Application/` ni los tests de otros equipos. Si un contrato ajeno no encaja, se documenta como riesgo y se acuerda el cambio antes de editar.

## 1. Preparación y desbloqueo

- [ ] Leer `specs/004-telemetry-logging.md` y `specs/005-cli-orchestrator.md` (para entender cómo se consumirá la telemetría).
- [ ] `git switch feature/phase-3 && git switch -c feature/phase-3-telemetry`.
- [ ] `make check` como línea base.
- [ ] Acordar con el Equipo A la forma exacta de `ValidationReport` (`orderNumber`, `status`, `isValid`, `extractedProducts`, `discrepancies`, `validatedAt`).
- [ ] Acordar con el Equipo C el API público que consumirá:
  - `AuditLoggerInterface::log(CaptureAuditLog $entry): void`
  - Una fábrica `CaptureAuditLogFactory` (nombre a acordar) que reciba imagen, extracción, validación, timings, error y contadores, y devuelva el DTO.
  - Publicar la firma en el PR/issue antes de implementarla para que C programe contra ella.
- [ ] No empezar por la fábrica: el 70 % del trabajo (DTOs, métricas, config y logger) es independiente de A y C. Empezar por ahí.

## 2. Huecos de contrato detectados (resolver antes de codificar)

La spec 004 no es autoconsistente con la 002/005. El equipo debe plantear estas decisiones al responsable y **actualizar las specs afectadas** en la misma rama (o abrir PR separado si se prefiere):

1. **Falta `extractionMs` en `StageTimings`.** La spec 005 exige medir `captureMs`, `extractionMs`, `validationMs` y `totalMs`, pero `StageTimings` solo define `captureMs`, `cropMs`, `zbarMs`, `aiMs`, `validationMs`, `totalMs`.
   - Propuesta: añadir `float $extractionMs` a `StageTimings` (spec 004) y dejar `cropMs`, `zbarMs`, `aiMs` a `0.0` hasta que Extracción exponga instrumentación fina. Documentar la limitación.
2. **Falta el agregado `attributeCompletenessRate` en `CaptureAuditLog`.** La sección 2.2 lo exige, pero el DTO de la sección 3.2 no lo tiene.
   - Propuesta: añadir `float $attributeCompletenessRate` (media de `metadataCompletenessPercentage` de los productos; `0.0` si no hay productos).
3. **`RawDecodedCode` no distingue origen.** La telemetría pide `source` (`zbarimg` vs `ai_visual`) y tasas híbridas, pero el DTO de Extracción no lleva procedencia ni códigos rescatados por IA.
   - Propuesta mínima para la PoC: `MetricsCalculator` recibe contadores explícitos (`deterministicCount`, `consolidatedCount`, `expectedCount`). La fábrica los estima desde `ExtractionResult` y documenta la aproximación. Si se quiere exactitud real, se acuerda con Extracción añadir `source` a `RawDecodedCode` y una lista de códigos rescatados a `ExtractionResult`; **no hacerlo unilateralmente**.
4. **`productSuccessRate` cuando no hay pedido.** El DTO declara `float`, la spec permite `null`.
   - Propuesta: `0.0` y documentarlo; no cambiar el DTO a `?float` salvo acuerdo con C.
5. **Config inválida.** La spec solo define `AuditLogWriteException`.
   - Propuesta: `\InvalidArgumentException` para configuración inválida; reservar `AuditLogWriteException` para fallos de escritura. Si se prefiere excepción de dominio, añadir `InvalidLoggingConfigException` a la spec.

Dejar estas decisiones escritas en `specs/004-telemetry-logging.md` antes de implementar.

## 3. Contratos a implementar

Crear en `src/Telemetry/`:

| Fichero | Tipo |
|---|---|
| `StageTimings.php` | DTO `final` + `readonly` |
| `BarcodeAuditEntry.php` | DTO `final` + `readonly` |
| `ProductAuditEntry.php` | DTO `final` + `readonly` |
| `CaptureAuditLog.php` | DTO `final` + `readonly` |
| `MetricsCalculator.php` | Servicio puro |
| `AuditLoggerInterface.php` | Puerto |
| `JsonLinesAuditLogger.php` | Adaptador |
| `LoggingConfig.php` | Config tipada (`final`) |
| `CaptureAuditLogFactory.php` | Fábrica/mapper |
| `NullAuditLogger.php` | Adaptador no-op (`enabled: false`) |
| `Exception/AuditLogWriteException.php` | Excepción de dominio |

Notas:

- PHP 8.1: `final class` + propiedades `readonly`.
- Los DTOs incluyen un `toArray(): array` puro (sin I/O) para que el logger serialice; las fechas se serializan con `\DateTimeInterface::ATOM`.
- `MetricsCalculator` no debe depender de DTOs de otros módulos: recibe enteros/flotantes y devuelve flotantes. Así se testea sin A ni C.
- `LoggingConfig::fromFile()` / `fromArray()` siguiendo el patrón ya usado en `ExtractionConfig` (validación estricta de tipos, `config/logging.json`).
- `JsonLinesAuditLogger` recibe `LoggingConfig`; crea el directorio si falta (`mkdir(..., 0777, true)` con comprobación), escribe **una** línea con `file_put_contents($path, $json . PHP_EOL, FILE_APPEND | LOCK_EX)` y comprueba el retorno. `json_encode(..., JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)`.
- `CaptureAuditLogFactory` genera `executionId` único sin dependencias nuevas (`bin2hex(random_bytes(16))` o UUID v4 propio), y mapea estados: `valid`, `invalid`, `extraction_failed`.

## 4. Tests primero (obligatorio)

### 4.1. `tests/Unit/Telemetry/MetricsCalculatorTest.php`

- [ ] **Criterio 1:** 1 pedido + 2 productos leídos por zbarimg + 1 producto rescatado por IA (4 consolidados, 3 deterministas) ⇒ `deterministicReadRate = 75.0` y `hybridReadRate = 100.0`.
- [ ] **Criterio 2:** pedido con 4 unidades esperadas y 3 válidas ⇒ `productSuccessRate = 75.0`.
- [ ] Sin códigos ⇒ `deterministicReadRate = 0.0`, `hybridReadRate = 0.0` (sin división por cero).
- [ ] Sin pedido de referencia ⇒ `productSuccessRate = 0.0`.
- [ ] `attributeCompletenessRate`: 0 productos ⇒ `0.0`; un producto con 0/3 campos ⇒ `0.0`; con 1/3 ⇒ `33.3`; con 3/3 ⇒ `100.0`; media de dos productos (`0 %` y `100 %`) ⇒ `50.0`.
- [ ] Redondeo a 1 decimal y comparación con `assertEqualsWithDelta(..., 0.01)` para evitar problemas de flotantes.
- [ ] Límites: 100 % exacto, nunca > 100.0, nunca < 0.0.

### 4.2. `tests/Unit/Telemetry/LoggingConfigTest.php`

- [ ] Carga `config/logging.json` real.
- [ ] `enabled`, `channel`, `file_path`, `include_raw_codes` con los tipos correctos.
- [ ] Fichero inexistente, JSON corrupto, clave ausente o tipo incorrecto ⇒ excepción acordada en el punto 2.5.
- [ ] `enabled: false` produce configuración válida.

### 4.3. `tests/Unit/Telemetry/JsonLinesAuditLoggerTest.php`

- [ ] Crea el directorio de salida si no existe.
- [ ] Escribe una línea por `log()` y hace append (dos entradas ⇒ dos líneas).
- [ ] Cada línea es decodificable con `json_decode(..., true, 512, JSON_THROW_ON_ERROR)`.
- [ ] Los campos serializados conservan tipos (tasas como número, `aiInvoked` como booleano, `timestamp` ISO-8601).
- [ ] Caracteres unicode y barras no se escapan de forma ilegible (`JSON_UNESCAPED_*`).
- [ ] Ruta no escribible ⇒ `AuditLogWriteException` (usar directorio temporal con permisos restringidos; limpiar en `finally`).
- [ ] `NullAuditLogger` no crea fichero ni lanza excepciones.

### 4.4. `tests/Unit/Telemetry/CaptureAuditLogFactoryTest.php`

- [ ] Flujo válido ⇒ `overallStatus = 'valid'`, tasas coherentes, `orderNumber` poblado, productos y códigos mapeados.
- [ ] `ValidationStatus::INVALID` ⇒ `overallStatus = 'invalid'`.
- [ ] Extracción fallida (`$extraction = null`, `$validation = null`, error poblado) ⇒ `overallStatus = 'extraction_failed'`, `orderNumber = null`, tasas `0.0`, `aiInvoked`/`visualFallbackUsed` según flags, y entrada válida.
- [ ] `executionId` distinto en dos invocaciones y no vacío.
- [ ] `include_raw_codes: false` ⇒ no se incluyen valores crudos en la serialización.
- [ ] `attributeCompletenessRate` agregado correcto.

### 4.5. `tests/Integration/Telemetry/JsonLinesAuditLoggerTest.php`

- [ ] **Criterio 3 + 4:** simular 6 capturas (una de ellas fallida) ⇒ el fichero contiene exactamente 6 líneas válidas, y la fallida tiene `overallStatus: "extraction_failed"` y `orderNumber: null`.
- [ ] Añadir un test que valide que un fallo de escritura no deja una línea JSON truncada.

## 5. Fixtures

- [ ] Crear `config/logging.json` con el esquema exacto de la spec.
- [ ] Añadir `var/log/` a `.gitignore` si no está ya (el fichero generado no se commitea).
- [ ] Usar directorios temporales en los tests (`sys_get_temp_dir()`), nunca escribir en `var/log/` real durante PHPUnit.
- [ ] Si se necesita una muestra de `ExtractionResult`/`ValidationReport` para la fábrica, construirla en el test con los DTOs reales; no copiar JSON de otros equipos.

## 6. Implementación (orden)

1. [ ] DTOs + `toArray()` + tests de serialización implícitos en el logger.
2. [ ] `LoggingConfig` + tests.
3. [ ] `MetricsCalculator` + tests (independiente de todo).
4. [ ] `JsonLinesAuditLogger` + `NullAuditLogger` + tests.
5. [ ] `CaptureAuditLogFactory` + tests (requiere A; si A aún no está en la rama base, rebasar `feature/phase-3` cuando lo esté).
6. [ ] PHPDoc de arrays para PHPStan 9 (`list<BarcodeAuditEntry>`, `array<string, mixed>` en `toArray()`).

## 7. Criterios de aceptación (mapeo)

| Criterio de la spec | Test |
|---|---|
| 1. Rescate visual de IA (75/100) | `MetricsCalculatorTest` |
| 2. Productos 3 de 4 (75) | `MetricsCalculatorTest` |
| 3. Log ante fallo de extracción | `CaptureAuditLogFactoryTest` + integración |
| 4. 6 líneas JSONL válidas | `tests/Integration/Telemetry/JsonLinesAuditLoggerTest` |

## 8. Entrega y calidad

- [ ] `make check` verde sin skips.
- [ ] Actualizar `specs/004-telemetry-logging.md`: estado, huecos resueltos (`extractionMs`, `attributeCompletenessRate`, `NullAuditLogger`, config inválida) y limitación de procedencia de códigos.
- [ ] Actualizar `AGENTS.md`: añadir `ScanOrderIa\Telemetry` y `config/logging.json`, y el fichero de auditoría en `var/log/`.
- [ ] Commits en inglés: `feat(telemetry): add audit dtos`, `feat(telemetry): add metrics calculator`, `feat(telemetry): add jsonl audit logger`, `feat(telemetry): map pipeline results to audit log`.
- [ ] Push + PR con la firma pública que consumirá el Equipo C.

## 9. Checklist de revisión

- [ ] Existen los 11 ficheros y ningún DTO usa `final readonly class`.
- [ ] `MetricsCalculator` no importa clases de `Validation` ni `Extraction` (test de pureza visual/revisión).
- [ ] `JsonLinesAuditLogger` escribe una línea JSON por entrada y soporta append concurrente básico (`LOCK_EX`).
- [ ] Hay test explícito para cada uno de los 4 criterios de aceptación.
- [ ] `config/logging.json` coincide con la spec.
- [ ] `make check` verde.
- [ ] La spec 004 actualizada refleja los campos nuevos y las limitaciones.
- [ ] No hay cambios en `src/Validation/`, `src/Application/`, `src/Console/` ni en sus tests.
