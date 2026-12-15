# Especificación 000: Entorno Aislado, Estructura y Calidad Base

- **Estado:** Implementado / Verificado
- **Fase:** 0
- **Módulo:** Infraestructura, CI Local y Convenciones (`scan-order-ia`)

## 1. Objetivo
Establecer un entorno de desarrollo y ejecución 100% aislado mediante Docker para el proyecto `scan-order-ia`, asegurando que el runtime de PHP 8.1+, las dependencias del sistema para visión artificial (`imagick`, `zbar-tools` y `dmtx-utils`) y las herramientas de análisis estático y testing estén estandarizadas y automatizadas mediante Makefile sin instalar nada en el sistema anfitrión.

## 2. Requisitos Funcionales
1. **Aislamiento total mediante contenedores:**
   - El sistema anfitrión únicamente requiere Docker, Docker Compose y Make.
   - Todas las ejecuciones de PHP, Composer, PHPUnit, PHPStan y PHP-CS-Fixer se realizarán dentro del servicio `app`.
2. **Soporte nativo de procesamiento de imagen y decodificación:**
   - La imagen Docker debe incluir PHP 8.1 CLI (Debian Bookworm), la extensión `ext-imagick` habilitada para recortes rápidos por regiones de interés (ROI), el paquete `zbar-tools` (`zbarimg`) para códigos 1D y QR y el paquete `dmtx-utils` (`dmtxread`, libdmtx) para Data Matrix. `zbarimg` no soporta Data Matrix; ambos motores se combinan en `CompositeBarcodeDecoder`. Si la decodificación determinista falla, el modo híbrido recurre al respaldo visual de la IA.
3. **Estructura de directorios SDD:**
   - Separación estricta entre especificaciones (`specs/`), configuración (`config/`), código fuente bajo PSR-4 (`src/` -> `ScanOrderIa\`) y suite de pruebas con muestras reales (`tests/` -> `ScanOrderIa\Tests\`).
4. **Puerta de calidad automatizada (`make check`):**
   - Ninguna fase posterior se considerará completada si no supera en una sola ejecución: revisión de estilo PSR-12 (`php-cs-fixer`), análisis estático en nivel máximo (`phpstan` nivel 9) y tests (`phpunit`).

## 3. Contrato Técnico (Estructura y Archivos Base)

### 3.1. Árbol de directorios del repositorio
```plaintext
scan-order-ia/
├── AGENTS.md
├── Dockerfile
├── docker-compose.yml
├── Makefile
├── composer.json
├── phpstan.neon
├── .php-cs-fixer.dist.php
├── .env.example
├── .gitignore
├── config/
│   ├── devices.json
│   └── extraction.json
├── specs/
│   ├── 000-project-setup.md
│   ├── 001-image-capture.md
│   ├── 002-code-extraction.md
│   ├── 003-order-validation.md
│   ├── 004-telemetry-logging.md
│   └── 005-cli-orchestrator.md
├── src/
│   ├── Application/
│   ├── Capture/
│   ├── Console/
│   ├── Extraction/
│   ├── Telemetry/
│   └── Validation/
└── tests/
    ├── Unit/
    ├── Integration/
    └── fixtures/
        ├── orders.json
        └── samples/
```

> Nota: `tests/fixtures/orders.json` se incorporará en la Fase 3 (ver `specs/003-order-validation.md`); en la Fase 0 el directorio solo contiene `samples/`.

### 3.2. Requisitos de `composer.json`
- **Nombre del paquete:** `poc/scan-order-ia`
- **PHP mínimo:** `^8.1`
- **Extensiones obligatorias:** `ext-imagick`, `ext-json`
- **Dependencias de producción:**
  - `symfony/console` (`^6.4`) para el punto de entrada CLI.
  - `symfony/process` (`^6.4`) para la ejecución controlada y con timeout de `zbarimg` y `dmtxread`.
  - `symfony/http-client` (`^6.4`) para llamadas a la API del proveedor de IA.
  - `vlucas/phpdotenv` (`^5.6`) para la carga de `.env` desde `bin/console` (ver Spec 005).
- **Dependencias de desarrollo:**
  - `phpunit/phpunit` (`^10.5`)
  - `phpstan/phpstan` (`^1.12`)
  - `friendsofphp/php-cs-fixer` (`^3.68`)
- **Autoload PSR-4:**
  - `"ScanOrderIa\\": "src/"`
  - `"ScanOrderIa\\Tests\\": "tests/"`

### 3.3. Comandos obligatorios en Makefile
- `make build`: Construye la imagen Docker con PHP 8.1, Imagick, zbar-tools y dmtx-utils.
- `make install`: Instala dependencias de Composer dentro del contenedor.
- `make test`: Ejecuta `vendor/bin/phpunit`.
- `make stan`: Ejecuta `vendor/bin/phpstan analyse` (nivel 9 sobre `src` y `tests`).
- `make cs`: Verifica estilo PSR-12 y `declare(strict_types=1);` en modo `--dry-run`.
- `make cs-fix`: Aplica correcciones automáticas de formato.
- `make check`: Ejecuta secuencialmente `cs`, `stan` y `test`.

### 3.4. Gestión de variables de entorno y secretos
- Las credenciales externas (como `GEMINI_API_KEY`) deben definirse en `.env` (excluido en `.gitignore`) y documentarse sin valores reales en `.env.example`.

## 4. Criterios de Aceptación (Verificación de Fase 0)
1. **Construcción limpia:** `make build` finaliza con código de salida 0.
2. **Binarios operativos en contenedor:** Ejecutar `docker compose run --rm app zbarimg --version`, `docker compose run --rm app dmtxread --version` y `docker compose run --rm app php -m | grep imagick` confirman que los componentes están disponibles.
3. **Autoload y calidad operativos:** `make install` genera `vendor/autoload.php` sin errores y `make check` se ejecuta correctamente sobre la estructura inicial.
