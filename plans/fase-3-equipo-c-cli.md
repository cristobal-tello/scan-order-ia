# Fase 3 — Equipo C: Orquestador y CLI

- **Estado:** Implementado y verificado en modo offline. El E2E híbrido real se valida en la Fase 4 (`plans/fase-4-validacion-hibrida.md`).
- **Cobertura de tests:** `tests/Unit/Console/ProcessCaptureCommandTest.php` implementado y en verde; el caso `--config-dir` inexistente se cubre además en `tests/Integration/Console/ScanProcessTest.php`.
- **Spec:** `specs/005-cli-orchestrator.md`
- **Módulos:** `ScanOrderIa\Application` (caso de uso) y `ScanOrderIa\Console` (CLI)
- **Rama base de la fase:** `feature/phase-3` (ya creada desde `feature/phase-2-extraction`)
- **Rama de trabajo:** `feature/phase-3-cli` (crear desde `feature/phase-3`)
- **Depende de:** `Capture` (Spec 001), `Extraction` (Spec 002), Validación (Equipo A, Spec 003), Telemetría (Equipo B, Spec 004)
- **Cierra la fase:** es el equipo que demuestra el flujo E2E sobre las muestras

## 0. Regla de oro

Test primero, `make check` verde, sin tocar módulos ajenos. El Equipo C **no implementa** validación ni telemetría: las consume. Mientras A y B no estén en `feature/phase-3`, se programa contra sus interfaces y se usan dobles de test. Única excepción: el puerto `BatchImageSourceInterface` en Captura (decisión 2.1), necesario para el modo lote.

## 1. Preparación

- [ ] Leer `specs/005-cli-orchestrator.md` y las secciones públicas de las specs 001–004.
- [ ] `git switch feature/phase-3 && git switch -c feature/phase-3-cli`.
- [ ] `make check` como línea base.
- [ ] Acordar con B el API público de telemetría (fábrica de `CaptureAuditLog` y `AuditLoggerInterface`).
- [ ] Acordar con A la ruta y formato de `tests/fixtures/orders.json`.
- [ ] Acordar el reparto de `StageTimings`: B añade `extractionMs`; C rellena `cropMs`, `zbarMs` y `aiMs` con `0.0` y lo documenta (no hay instrumentación fina dentro de Extracción).

## 2. Huecos y decisiones de integración (resolver antes de programar)

1. **Listado de imágenes en modo lote.** Decidido: se añade en Captura el puerto opcional `BatchImageSourceInterface` (extiende `ImageSourceInterface`) con `listImages(): array`. Solo lo implementa `FilesystemImageSource`; `CameraImageSource` no. El CLI comprueba la capacidad (`instanceof`) y, si no existe, procesa una única captura. La spec 001 ya recoge el contrato y su criterio 12. Esto es la **única** modificación permitida fuera de los módulos del Equipo C.
2. **Lectura de `.env`.** Decidido en la spec 005: se añade `vlucas/phpdotenv` (`^5.6`) a `composer.json`. Bajo Docker Compose `env_file: .env` ya inyecta `GEMINI_API_KEY`, pero el binario debe cargar `.env` si existe, sin sobrescribir el entorno del proceso y tolerando que no exista. Actualizar `composer.lock` dentro del contenedor y la spec 000 con la nueva dependencia.
3. **Orden de pedidos.** `--config-dir` debe ser autocontenido para los tests de integración. Regla decidida: si existe `{config-dir}/orders.json`, se usa; si no, se usa `tests/fixtures/orders.json`. Documentarlo.
4. **Falta `GEMINI_API_KEY`.** Tratarlo como error de configuración: mensaje claro en stderr y `Command::INVALID` (2) antes de procesar. No generar auditoría de una captura que no se ha intentado.
5. **Salida JSON en lote.** Un único objeto JSON para un `target`; un array JSON para lote. Sin líneas extra en stdout; errores solo en stderr. Documentar y testear.
6. **Fallos de captura.** Se propagan al comando, que informa en stderr y devuelve 1; **no** se genera `CaptureAuditLog` (spec 005 §4).

## 3. Contratos a implementar

| Fichero | Tipo |
|---|---|
| `src/Capture/BatchImageSourceInterface.php` | Puerto opcional (ampliación spec 001) |
| `src/Capture/FilesystemImageSource.php` | Añadir `listImages()` e implementar el puerto |
| `src/Application/PipelineExecutionResult.php` | DTO `final` + `readonly` |
| `src/Application/ProcessCaptureUseCase.php` | Servicio `final` |
| `src/Console/ProcessCaptureCommand.php` | Comando Symfony |
| `src/Console/TargetResolver.php` (o `TargetResolverInterface`) | Resolución de target/lote, inyectable y testeable |
| `src/Console/Bootstrap.php` (nombre a acordar) | Wiring de dependencias desde `--config-dir` |
| `bin/console` | Entrypoint ejecutable (`#!/usr/bin/env php`, `chmod +x`) |

Notas:

- `ProcessCaptureUseCase` recibe por constructor las 4 dependencias de dominio (`ImageSourceInterface`, `CodeExtractorInterface`, `OrderValidatorInterface`, `AuditLoggerInterface`) + la fábrica de telemetría acordada con B. Nada de `new` de infraestructura dentro del caso de uso.
- Medir con `hrtime(true)`; convertir a ms con `(hrtime(true) - $start) / 1_000_000`. `totalMs` incluye capture + extraction + validation + auditoría.
- El caso de uso captura `OrderCodeNotFoundException`, `NoProductsDetectedException`, `DecoderExecutionException` y `AiParsingException` (todas de `ScanOrderIa\Extraction\Exception`), registra auditoría `extraction_failed` con tasas `0.0`, `errorMessage` poblado y devuelve `PipelineExecutionResult` con `isSuccess = false`. No relanza.
- `CaptureFailedException` / `InvalidCaptureConfigException` **sí** se propagan (sin auditoría).
- `PipelineExecutionResult`: `isSuccess` es `true` solo si `$validationReport?->isValid === true`.
- `ProcessCaptureCommand` valida `--format` contra `table|json`; cualquier otro valor ⇒ `Command::INVALID` (2) y mensaje en stderr.
- Códigos de salida: `0` si todas las capturas son válidas; `1` si alguna es inválida o falló la extracción; `2` si falla configuración/parámetros/API key.

## 4. Tests primero (obligatorio)

### 4.1. `tests/Unit/Capture/BatchImageSourceTest.php`

- [ ] `listImages()` devuelve todas las imágenes válidas en orden alfabético.
- [ ] Excluye extensiones no permitidas (`.txt`).
- [ ] Devuelve `[]` si el directorio no contiene imágenes válidas.
- [ ] Lanza `CaptureException` si el directorio no existe.
- [ ] `FilesystemImageSource` implementa `BatchImageSourceInterface`; `CameraImageSource` no.

### 4.2. `tests/Unit/Application/ProcessCaptureUseCaseTest.php`

Con mocks de `ImageSourceInterface`, `CodeExtractorInterface`, `OrderValidatorInterface` y `AuditLoggerInterface`:

- [ ] **Criterio 1:** extracción + validación válidas ⇒ `isSuccess === true`, `validationReport->status === VALID`, `auditLogger->log()` invocado exactamente una vez, `errorMessage === null`.
- [ ] Fallo por cada una de las 4 excepciones de extracción ⇒ no se propaga, `isSuccess === false`, `errorMessage` poblado, auditoría `extraction_failed` registrada exactamente una vez, tasas `0.0`.
- [ ] Fallo de captura ⇒ la excepción se propaga y **no** se invoca `AuditLoggerInterface`.
- [ ] Timings: `captureMs`, `extractionMs`, `validationMs`, `totalMs` ≥ 0 y `totalMs` ≥ suma de las fases; `cropMs`/`zbarMs`/`aiMs` = `0.0`.
- [ ] `target` específico se pasa a `ImageSourceInterface::capture()`.
- [ ] No se valida si la extracción falla (el validador no se invoca).

### 4.3. `tests/Unit/Console/ProcessCaptureCommandTest.php`

Usar `CommandTester` + mocks/stubs del caso de uso y del resolvedor de targets. No tocar red ni disco real.

- [x] **Criterio 2:** un target que produce extracción fallida ⇒ exit code `1`, mensaje legible, sin excepción no capturada.
- [x] **Criterio 3:** `--format=json` con un resultado válido ⇒ stdout es un JSON decodificable, sin texto adicional, exit `0`.
- [x] `--format=json` con resultado inválido ⇒ JSON válido y exit `1`.
- [x] `--format=xml` ⇒ exit `2`.
- [x] `--config-dir` inexistente o sin ficheros requeridos ⇒ exit `2`, mensaje en stderr. (Cubierto también en `ScanProcessTest`.)
- [x] Lote de 3 resultados (válido, extracción fallida, válido) ⇒ procesa los 3, exit `1`, resumen “2 válidas, 1 fallida”.
- [x] Modo tabla: incluye pedido, estado y resumen; no imprime JSON.
- [x] `--help` lista `target`, `--format` y `--config-dir`.

### 4.4. `tests/Integration/Console/ScanProcessTest.php`

- [ ] Ejecución real del binario (`Symfony\Component\Process\Process` o `CommandTester` con wiring real) sobre un `--config-dir` temporal con `ai.fallback_only: true` para evitar red: procesa las 6 muestras canónicas (`sample_001`–`sample_006`), genera 6 líneas válidas en `var/log/scan_audit.jsonl` temporal y devuelve el exit code esperado.
- [ ] **Criterio 4 (E2E real):** con `GEMINI_API_KEY` presente y `RUN_E2E=1`, procesa las 6 muestras con el flujo híbrido completo y genera 6 auditorías. Si falta la variable o el permiso de red, el test se marca como *skipped* con motivo explícito (nunca fallar `make check` por red).
- [ ] `bin/console` existe y tiene permiso de ejecución.
- [ ] El fichero JSONL generado en el test se escribe en un directorio temporal; `var/log/` real no se ensucia.

## 5. Implementación (orden)

1. [ ] Añadir `BatchImageSourceInterface` + `listImages()` en `FilesystemImageSource` (y su test) antes que el resto; es el único cambio permitido en `src/Capture/`.
2. [ ] `PipelineExecutionResult` + `ProcessCaptureUseCase` con sus tests (usando mocks de A y B; si sus clases no están, crear dobles locales de las interfaces ya definidas en spec).
3. [ ] `TargetResolver` (target único o listado vía `BatchImageSourceInterface`) + tests.
4. [ ] `ProcessCaptureCommand` + tests de `CommandTester`.
5. [ ] `Bootstrap`/wiring:
   - Leer `{config-dir}/devices.json` ⇒ `ImageSourceFactory`.
   - `{config-dir}/extraction.json` + `GEMINI_API_KEY` + `HttpClient` de Symfony ⇒ `ExtractionFactory`.
   - `{config-dir}/logging.json` ⇒ logger de B.
   - `orders.json` según la regla del punto 2.3 ⇒ `JsonOrderRepository`.
   - Validar todo antes de procesar; errores ⇒ exit 2.
6. [ ] `bin/console`: autoload, `.env` (según decisión 2.2), `Application`, registrar `ProcessCaptureCommand`, `run()` y `exit()` con el código devuelto.
7. [ ] Añadir target `console` al `Makefile`:
   ```make
console: setup-env
	$(DOCKER_RUN) php bin/console $(ARGS)
   ```
   (uso: `make console ARGS="scan:process sample_001.jpg --format=json"`).
8. [ ] Formato tabla con `Symfony\Component\Console\Helper\Table` y resumen final; en JSON, `json_encode(..., JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)`.

## 6. Criterios de aceptación (mapeo)

| Criterio de la spec | Test |
|---|---|
| 1. E2E exitoso con `sample_01` | `ProcessCaptureUseCaseTest` (éxito) + integración |
| 2. Resiliencia ante fallo de extracción | `ProcessCaptureUseCaseTest` (4 excepciones) |
| 3. Salida `--format=json` | `ProcessCaptureCommandTest` |
| 4. E2E sobre las 6 muestras reales | `ScanProcessTest` (offline con `fallback_only` + E2E opcional) |

## 7. Entrega y calidad

- [ ] `make check` verde sin skips inesperados.
- [ ] `make console ARGS="scan:process --help"` funciona dentro del contenedor.
- [ ] Actualizar `specs/005-cli-orchestrator.md`: estado, decisiones de lote, `.env`, salida JSON en lote, timings.
- [ ] Actualizar `AGENTS.md`: añadir `ScanOrderIa\Application` y `ScanOrderIa\Console`, `bin/console` y el target `console`.
- [ ] Commits en inglés: `feat(application): add pipeline use case`, `feat(console): add scan process command`, `feat(console): wire config bootstrap`, `test(console): cover exit codes and batch mode`.
- [ ] Push + PR final de fase que enlace los PRs de A y B.

## 8. Checklist de revisión

- [ ] El caso de uso no conoce `Symfony Console`, ni argumentos CLI, ni formato de salida.
- [ ] Toda extracción fallida deja una entrada de auditoría; ningún fallo de captura genera auditoría.
- [ ] Los 3 códigos de salida se comprueban en tests (0, 1, 2).
- [ ] `--format=json` no imprime nada más en stdout (comprobado con `assertJson` / `json_decode` estricto).
- [ ] El lote continúa tras un fallo y el resumen es correcto.
- [ ] `bin/console` es ejecutable y funciona con `make console`.
- [ ] `make check` verde.
- [ ] No hay cambios en `src/Validation/`, `src/Telemetry/`, `src/Extraction/` ni `src/Capture/` (salvo el acuerdo explícito del punto 2.1).
