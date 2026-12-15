# Especificación 002b: ExtractionConfig + ExtractionFactory

- **Estado:** Implementado / Verificado
- **Fase:** 2
- **Módulo:** `ScanOrderIa\Extraction`
- **Depende de:** Spec 002 (contratos, DTOs y config/extraction.json ya definidos)
- **Independiente de:** Spec 002a (GeminiSemanticParser)

## 1. Objetivo
Crear las clases `ExtractionConfig` y `ExtractionFactory` que lean y validen `config/extraction.json` y construyan un `CodeExtractor` completamente cableado con todas sus dependencias, eliminando la construcción manual de objetos dispersa en tests o en el futuro CLI.

## 2. Requisitos Funcionales

1. **`ExtractionConfig` (Value Object inmutable):**
   - Lee y valida `config/extraction.json`.
   - Expone todos los valores de configuración como propiedades tipadas y readonly.
   - Valida al construirse:
     - `order_region`: `x`, `y`, `width`, `height` deben ser `float` en rango `[0.0, 1.0]`.
     - `order_barcode.symbology`: string no vacío.
     - `order_barcode.year_prefix_digits`: entero positivo.
     - `order_barcode.transition_days_into_new_year`: entero >= 0.
     - `decoder.binary`: string no vacío.
     - `decoder.timeout_seconds`: entero positivo.
     - `decoder.bands`: entero positivo.
     - `ai.provider`: string no vacío; valores soportados `gemini` y `vertex`.
     - `ai.model`: string no vacío.
     - `ai.project`: string opcional (por defecto `""`); obligatorio cuando `ai.provider` es `vertex`.
     - `ai.location`: string opcional (por defecto `"global"`); usado por `vertex`.
     - `ai.fallback_only`: booleano.
     - `ai.temperature`: float en rango `[0.0, 2.0]`.
     - `ai.timeout_seconds`: entero positivo.
   - Lanza `InvalidConfigException` si el archivo no existe, no es JSON válido o algún campo no pasa validación.

2. **`ExtractionFactory`:**
   - Método estático `fromConfigFile(string $configPath, HttpClientInterface $httpClient, string $apiKey, ?string $project = null, ?string $location = null): CodeExtractor`.
   - Internamente:
     1. Crea `ExtractionConfig` desde el archivo.
     2. Instancia `ImagickImageCropper`.
     3. Instancia `ZbarBarcodeDecoder` con `binary`, `timeoutSeconds` y `bands` del config.
     4. Instancia `SemanticParserInterface`:
        - Con `ai.enabled: false`, `Gs1DeterministicParser` (sin red, spec 002c).
        - Con `ai.enabled: true` y `ai.provider: "gemini"`, `GeminiSemanticParser` con el endpoint de Gemini Developer API.
        - Con `ai.enabled: true` y `ai.provider: "vertex"`, `GeminiSemanticParser` con el endpoint de Vertex AI; requiere `project` resuelto (config o parámetro) no vacío.
        - Cualquier otro proveedor lanza `InvalidConfigException`.
     5. Instancia `OrderCodeValidator` con `symbology`, `yearPrefixDigits` y `transitionDays` del config.
     6. Instancia `BoundingBox` con `order_region` del config.
     7. Construye y retorna `CodeExtractor` con `fallbackOnly` del config.
   - El `HttpClientInterface`, el `apiKey`, `project` y `location` se reciben por parámetro (no se leen del config ni del entorno dentro de la factory). `project` y `location` son opcionales y, si se pasan, prevalecen sobre `ai.project` y `ai.location`.

3. **Excepción de dominio:**
   - `InvalidConfigException` bajo `ScanOrderIa\Extraction\Exception`, extiende `ExtractionException`.

## 3. Contrato Técnico

### 3.1. Clase `ExtractionConfig`

```php
namespace ScanOrderIa\Extraction;

final class ExtractionConfig
{
    // Order region
    public readonly float $orderRegionX;
    public readonly float $orderRegionY;
    public readonly float $orderRegionWidth;
    public readonly float $orderRegionHeight;

    // Order barcode
    public readonly string $orderBarcodeSymbology;
    public readonly int $yearPrefixDigits;
    public readonly int $transitionDays;

    // Decoder
    public readonly string $decoderBinary;
    public readonly int $decoderTimeoutSeconds;
    public readonly int $decoderBands;

    // AI
    public readonly string $aiProvider;
    public readonly string $aiModel;
    public readonly string $aiProject;
    public readonly string $aiLocation;
    public readonly bool $aiFallbackOnly;
    public readonly float $aiTemperature;
    public readonly int $aiTimeoutSeconds;

    /** @throws Exception\InvalidConfigException */
    public static function fromFile(string $path): self;

    /** @param array<string, mixed> $data
     *  @throws Exception\InvalidConfigException */
    public static function fromArray(array $data): self;
}
```

### 3.2. Clase `ExtractionFactory`

```php
namespace ScanOrderIa\Extraction;

use Symfony\Contracts\HttpClient\HttpClientInterface;

final class ExtractionFactory
{
    public static function fromConfigFile(
        string $configPath,
        HttpClientInterface $httpClient,
        string $apiKey,
        ?string $project = null,
        ?string $location = null,
    ): CodeExtractor;
}
```

### 3.3. Mapeo config JSON -> ExtractionConfig

| Clave JSON                              | Propiedad                | Tipo    | Validación                  |
|-----------------------------------------|--------------------------|---------|-----------------------------|
| `order_region.x`                        | `$orderRegionX`          | `float` | `[0.0, 1.0]`               |
| `order_region.y`                        | `$orderRegionY`          | `float` | `[0.0, 1.0]`               |
| `order_region.width`                    | `$orderRegionWidth`      | `float` | `[0.0, 1.0]`               |
| `order_region.height`                   | `$orderRegionHeight`     | `float` | `[0.0, 1.0]`               |
| `order_barcode.symbology`               | `$orderBarcodeSymbology` | `string`| No vacío                    |
| `order_barcode.year_prefix_digits`      | `$yearPrefixDigits`      | `int`   | `> 0`                       |
| `order_barcode.transition_days_into_new_year` | `$transitionDays`  | `int`   | `>= 0`                      |
| `decoder.binary`                        | `$decoderBinary`         | `string`| No vacío                    |
| `decoder.timeout_seconds`               | `$decoderTimeoutSeconds` | `int`   | `> 0`                       |
| `decoder.bands`                         | `$decoderBands`          | `int`   | `> 0`                       |
| `ai.provider`                           | `$aiProvider`            | `string`| No vacío                    |
| `ai.model`                              | `$aiModel`               | `string`| No vacío                    |
| `ai.project`                            | `$aiProject`             | `string`| Opcional; por defecto `""`  |
| `ai.location`                           | `$aiLocation`            | `string`| Opcional; por defecto `"global"` |
| `ai.fallback_only`                      | `$aiFallbackOnly`        | `bool`  | Booleano estricto           |
| `ai.temperature`                        | `$aiTemperature`         | `float` | `[0.0, 2.0]`               |
| `ai.timeout_seconds`                    | `$aiTimeoutSeconds`      | `int`   | `> 0`                       |

## 4. Estrategia de Testing

### 4.1. Tests unitarios de ExtractionConfig (`tests/Unit/Extraction/ExtractionConfigTest.php`)

1. **Config válida desde array:** Pasar el array equivalente a `config/extraction.json`, verificar todas las propiedades.
2. **Config válida desde archivo:** Usar `config/extraction.json` real, verificar que carga sin error.
3. **Archivo inexistente:** `fromFile('/no/existe.json')` lanza `InvalidConfigException`.
4. **JSON inválido (sintaxis rota):** Archivo temporal con `{broken`, lanza `InvalidConfigException`.
5. **order_region.x fuera de rango (1.5):** Lanza `InvalidConfigException`.
6. **order_region.x negativo (-0.1):** Lanza `InvalidConfigException`.
7. **decoder.bands cero:** Lanza `InvalidConfigException`.
8. **decoder.binary vacío:** Lanza `InvalidConfigException`.
9. **ai.temperature fuera de rango (3.0):** Lanza `InvalidConfigException`.
10. **ai.provider vacío:** Lanza `InvalidConfigException`.
11. **Clave faltante (sin sección `ai`):** Lanza `InvalidConfigException`.
12. **ai.project y ai.location opcionales:** Sin claves, `$aiProject` es `""` y `$aiLocation` es `"global"`.
13. **ai.project y ai.location explícitos:** Se leen y exponen correctamente.

### 4.2. Tests unitarios de ExtractionFactory (`tests/Unit/Extraction/ExtractionFactoryTest.php`)

1. **Factory construye CodeExtractor desde config real:** `fromConfigFile` con `config/extraction.json`, un `MockHttpClient` y un api key dummy retorna una instancia de `CodeExtractor`.
2. **Provider desconocido:** Config con `ai.provider: "openai"` lanza `InvalidConfigException`.
3. **Provider Vertex AI:** Config con `ai.provider: "vertex"` y `project: "test-project"` construye el `CodeExtractor` sin error.
4. **Vertex sin proyecto:** Config con `ai.provider: "vertex"` y sin `ai.project` (ni parámetro) lanza `InvalidConfigException`.

> **Nota:** Los tests de factory no necesitan ejecutar el `CodeExtractor` resultante, solo verificar que se construye sin error y es del tipo correcto. Los tests funcionales del extractor completo se abordan en la tarea 3 (e2e, fuera del alcance de esta spec).

## 5. Criterios de Aceptación

1. `ExtractionConfig::fromFile()` carga y valida `config/extraction.json` sin errores.
2. `ExtractionConfig::fromArray()` rechaza datos inválidos con `InvalidConfigException` descriptiva.
3. `ExtractionFactory::fromConfigFile()` retorna un `CodeExtractor` funcional.
4. Los 19 tests unitarios (15 config + 4 factory) pasan en verde.
5. `make check` (cs + stan + test) pasa sin errores.
6. No se introduce ninguna dependencia nueva en `composer.json`.
