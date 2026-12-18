# Especificación 000: Entorno Aislado, Estructura y Calidad Base

- **Estado:** Implementado / Verificado
- **Fase:** 0
- **Módulo:** Infraestructura, CI Local y Convenciones (`scan-order-ia`)

## 1. Objetivo
Establecer un entorno de desarrollo y ejecución 100% aislado mediante Docker para el proyecto `scan-order-ia`, asegurando que el runtime de PHP 8.1+, las dependencias del sistema para visión artificial (`imagick`, `zxing-cpp` vía Python) y las herramientas de análisis estático y testing estén estandarizadas y automatizadas mediante Makefile sin instalar nada en el sistema anfitrión.

## 2. Requisitos Funcionales
1. **Aislamiento total mediante contenedores:**
   - El sistema anfitrión únicamente requiere Docker, Docker Compose y Make.
   - Todas las ejecuciones de PHP, Composer, PHPUnit, PHPStan y PHP-CS-Fixer se realizarán dentro del servicio `app`.
2. **Soporte nativo de procesamiento de imagen y decodificación:**
   - La imagen Docker debe incluir PHP 8.1 CLI (Debian Bookworm), la extensión `ext-imagick` habilitada para recortes rápidos por regiones de interés (ROI), `python3-pip` + `python3-pil` + `zxing-cpp` (Python) para decodificación determinista vía `bin/zxing-decode.py` limitada a las simbologías permitidas: `CODE-39` (exclusivamente para el número de pedido), `DataMatrix`, `EAN` (`EAN-13`/`EAN-8`) y `CODE-128` (para productos). QR, UPC y cualquier otra simbología están prohibidos y no deben decodificarse.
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
├── .gitignore
├── bin/
│   ├── console
│   └── zxing-decode.py
├── config/
│   ├── devices.json
│   ├── extraction.json  (incluye product_symbologies)
│   └── logging.json
├── specs/
│   ├── 000-project-setup.md
│   ├── 001-image-capture.md
│   ├── 002-code-extraction.md
│   ├── 003-order-validation.md
│   ├── 004-telemetry-logging.md
│   ├── 005-cli-orchestrator.md
│   └── 006-datamatrix-first-extraction.md
├── src/
│   ├── Application/
│   ├── Capture/
│   ├── Console/
│   ├── Extraction/
│   ├── Telemetry/
│   └── Validation/
└── tests/
    ├── Integration/
    │   ├── Console/
    │   │   └── ScanProcessTest.php
    │   └── Extraction/
    │       └── DeterministicRegressionTest.php
    └── fixtures/
        ├── orders.json
        ├── ground_truth/
        ├── production_data/
        └── samples/
```

### 3.2. Requisitos de `composer.json`
- **Nombre del paquete:** `poc/scan-order-ia`
- **PHP mínimo:** `^8.1`
- **Extensiones obligatorias:** `ext-imagick`, `ext-json`
- **Dependencias de producción:**
  - `symfony/console` (`^6.4`) para el punto de entrada CLI.
  - `symfony/process` (`^6.4`) para la ejecución controlada y con timeout de `bin/zxing-decode.py`.
- **Dependencias de desarrollo:**
  - `phpunit/phpunit` (`^10.5`)
  - `phpstan/phpstan` (`^1.12`)
  - `friendsofphp/php-cs-fixer` (`^3.68`)
- **Autoload PSR-4:**
  - `"ScanOrderIa\\": "src/"`
  - `"ScanOrderIa\\Tests\\": "tests/"`

### 3.3. Comandos obligatorios en Makefile
- `make build`: Construye la imagen Docker con PHP 8.1, Imagick, Python3 y zxing-cpp.
- `make install`: Instala dependencias de Composer dentro del contenedor.
- `make test`: Ejecuta `vendor/bin/phpunit`.
- `make stan`: Ejecuta `vendor/bin/phpstan analyse` (nivel 9 sobre `src` y `tests`).
- `make cs`: Verifica estilo PSR-12 y `declare(strict_types=1);` en modo `--dry-run`.
- `make cs-fix`: Aplica correcciones automáticas de formato.
- `make check`: Ejecuta secuencialmente `cs`, `stan` y `test`.

## 4. Criterios de Aceptación (Verificación de Fase 0)
1. **Construcción limpia:** `make build` finaliza con código de salida 0.
2. **Binarios operativos en contenedor:** Ejecutar `docker compose run --rm app python3 -c "import zxingcpp; print('OK')"` y `docker compose run --rm app php -m | grep imagick` confirman que los componentes están disponibles.
3. **Autoload y calidad operativos:** `make install` genera `vendor/autoload.php` sin errores y `make check` se ejecuta correctamente sobre la estructura inicial.
