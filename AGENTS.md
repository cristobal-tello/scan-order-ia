# AGENTS.md - Scan Order IA (PoC)

## 1. Propósito del Proyecto
Prueba de Concepto (PoC) en PHP 8.1+ para el reconocimiento automático de códigos de barras 1D y códigos QR en capturas de encuadre fijo, extracción estructurada de atributos de producto (SKU, lote/serie, fechas de fabricación y caducidad) mediante decodificación determinista + IA, y validación contra un pedido de referencia.

## 2. Metodología: Spec-Driven Development (SDD)
Ninguna funcionalidad o clase de dominio debe implementarse sin su especificación previa aprobada en `specs/`.
1. **Especificar (`specs/NNN-nombre.md`):** Definir contratos, entradas, salidas, casos borde y criterios de aceptación.
2. **Tests de Aceptación / Fixtures (`tests/`):** Crear los tests y casos *Ground Truth* basados en las especificaciones antes de escribir la lógica.
3. **Implementar (`src/`):** Escribir el código mínimo y limpio que satisfaga la especificación.
4. **Verificar:** Ejecutar `make check` (tests + PHPStan + CS-Fixer). Una tarea no está terminada si falla alguna comprobación.

## 3. Reglas de Arquitectura y Código
- **Aislamiento total:** Todo comando PHP, Composer o herramienta CLI se ejecuta dentro del contenedor Docker mediante `Makefile`. Nunca asumir librerías instaladas en el host.
- **Tipado estricto:** `declare(strict_types=1);` obligatorio en todos los archivos PHP.
- **Inmutabilidad:** Los DTOs, Value Objects y resultados de extracción/validación deben ser inmutables (`final readonly` en PHP 8.2+ o clases `final` con propiedades `readonly` en PHP 8.1).
- **Puertos y Adaptadores:**
  - La captura de imágenes depende exclusivamente de `ScanOrderIa\Capture\ImageSourceInterface`.
  - La extracción de códigos depende de `ScanOrderIa\Extraction\CodeExtractorInterface`.
  - La consulta de pedidos depende de `ScanOrderIa\Validation\OrderRepositoryInterface`.
- **Encuadre fijo (Regiones de Interés - ROI):**
  - El código de barras del número de pedido siempre se ubica en el cuadrante superior derecho.
  - Los códigos (barras y/o QR) de los productos se ubican secuencialmente desde el lado superior izquierdo hacia abajo y derecha.
  - Estas coordenadas porcentuales deben ser configurables y nunca estar hardcodeadas en el dominio.

## 4. Estándares de Calidad
- **Estilo:** PSR-12 verificado con `php-cs-fixer`.
- **Análisis estático:** `phpstan` en nivel 9 (`max`). Prohibido usar `@phpstan-ignore` sin justificación documentada.
- **Testing:** `phpunit` 10.5+. Las 3 imágenes de muestra en `tests/fixtures/samples/` actúan como suite de regresión obligatoria.

## 5. Convenciones de Nomenclatura
- Namespace raíz: `ScanOrderIa\` mapeado a `src/`.
- Namespace de tests: `ScanOrderIa\Tests\` mapeado a `tests/`.
- Idioma del código (clases, métodos, variables, commits): **Inglés**.
- Idioma de documentación (`specs/`, `AGENTS.md`): **Español**.