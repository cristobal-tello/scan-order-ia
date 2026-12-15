# Especificación 002a: GeminiSemanticParser (Implementación real de SemanticParserInterface)

- **Estado:** Implementado / Verificado con dobles de prueba y con llamadas reales a Vertex AI (Fase 4). La comparativa completa de las 6 muestras se documenta en `plans/fase-4-validacion-hibrida.md`.
- **Fase:** 2
- **Módulo:** `ScanOrderIa\Extraction`
- **Depende de:** Spec 002 (contratos, DTOs y JSON Schema ya definidos)
- **Independiente de:** Spec 002b (ExtractionConfig + ExtractionFactory)

## 1. Objetivo
Implementar `SemanticParserInterface` con una clase `GeminiSemanticParser` que envíe los códigos crudos decodificados y la imagen a la API de Gemini o a Vertex AI (proveedor y modelo configurables, por defecto `gemini-3.8-flash`) usando Structured Output (JSON Schema estricto) y devuelva `list<ExtractedProduct>`.

## 2. Requisitos Funcionales

1. **Llamada a la API de Gemini o Vertex AI:**
   - Proveedor `gemini`: endpoint `https://generativelanguage.googleapis.com/v1beta/models/{model}:generateContent`.
   - Proveedor `vertex`: endpoint `https://aiplatform.googleapis.com/v1/projects/{project}/locations/{location}/publishers/google/models/{model}:generateContent`.
   - Autenticación: header HTTP `x-goog-api-key` con valor de `GEMINI_API_KEY` en ambos proveedores.
   - El cuerpo incluye `contents[0].role = "user"` (obligatorio en Vertex AI y aceptado por Gemini).
   - Para `vertex`, `project` y `location` son obligatorios; si falta `project`, lanzar `AiParsingException`.
   - La imagen se envía como `inlineData` (base64 + mime type `image/jpeg`).
   - Los códigos crudos se envían como texto en el prompt del sistema, formateados como lista JSON.
   - `generationConfig.temperature` configurable (por defecto `0.0`).
   - `generationConfig.responseMimeType`: `"application/json"`.
   - `generationConfig.responseSchema`: el JSON Schema definido en Spec 002, sección 4 (tipos en mayúsculas: `STRING`, `OBJECT`, `ARRAY`, `nullable: true`, y `extra_attributes` como array de objetos key-value).

2. **Prompt del sistema:**
   - Debe instruir al modelo a: analizar la imagen de productos ópticos (lentillas, soluciones, estuches), consolidar códigos de barras y Data Matrix (2D) que pertenezcan al mismo producto, normalizar fechas a ISO-8601 y extraer atributos adicionales.
   - Si hay un GTIN GS1 `(01)` visible, debe usarlo como SKU (con preferencia sobre el número EAN/UPC legible) y normalizarlo a GTIN-14.
   - Debe distinguir la fecha de fabricación `(11)` (junto al icono de fábrica) de la fecha de caducidad `(17)`; la fecha grande junto al icono de fábrica nunca es la caducidad.
   - Debe transcribir el GTIN dígito a dígito, sin añadir, eliminar ni reordenar dígitos.
   - Si hay `(17)` o `(10)` visibles, debe usarlos como fecha de caducidad y lote/serie.
   - Si el producto no tiene código de barras legible pero la imagen muestra una línea de factura/receta, debe construir un SKU semántico a partir de la familia y los atributos ópticos (potencia, adición), con el patrón `FAMILIA-POTENCIA-ADD` en mayúsculas y separado por guiones.
   - Cuando `$rawCodes` esté vacío, el prompt debe indicar que intente rescatar productos visualmente desde la imagen.
   - El prompt debe estar en inglés para maximizar la calidad del modelo.

3. **Parseo de respuesta:**
   - Decodificar el JSON de respuesta de Gemini.
   - Mapear cada producto del array `products` a un `ExtractedProduct`.
   - Vincular `matched_raw_values` con los `RawDecodedCode` originales pasados en `$rawCodes` (match por `data`).
   - Mapear `extra_attributes` (recibido como array de objetos con `key` y `value`) a un array asociativo `array<string, scalar>`.
   - Si la respuesta no contiene JSON válido o no cumple el schema, lanzar `AiParsingException`.

4. **Manejo de errores:**
   - Timeout configurable (por defecto 90s) pasado como opción del HTTP client.
   - Reintentos configurable (`maxAttempts`, por defecto `2`) solo para errores de transporte
     (timeouts, cortes de conexión). Los errores HTTP 4xx/5xx no se reintentan porque son
     deterministas. El último error de transporte se propaga como `AiParsingException`.
   - Error HTTP (4xx/5xx): lanzar `AiParsingException` con código de estado y cuerpo.
   - JSON inválido o sin clave `products`: lanzar `AiParsingException`.
   - `GEMINI_API_KEY` vacío o no definido: lanzar `AiParsingException` con mensaje descriptivo.

5. **Dependencias:**
   - `Symfony\Contracts\HttpClient\HttpClientInterface` para las peticiones HTTP.
   - No depende de config/factory — recibe sus parámetros por constructor.

## 3. Contrato Técnico

### 3.1. Clase `GeminiSemanticParser`

```php
namespace ScanOrderIa\Extraction;

use Symfony\Contracts\HttpClient\HttpClientInterface;

final class GeminiSemanticParser implements SemanticParserInterface
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $apiKey,
        private readonly string $model = 'gemini-3.8-flash',
        private readonly float $temperature = 0.0,
        private readonly int $timeoutSeconds = 90,
        private readonly string $provider = 'gemini',
        private readonly string $project = '',
        private readonly string $location = 'global',
        private readonly int $maxAttempts = 2,
    ) {}

    /** @param list<RawDecodedCode> $rawCodes
     *  @return list<ExtractedProduct> */
    public function parseProducts(array $rawCodes, string $imagePath): array;

    public function isAiBacked(): bool; // true
}
```

### 3.2. Estructura de request a Gemini

```json
{
  "contents": [
    {
      "role": "user",
      "parts": [
        { "text": "<system prompt con códigos crudos>" },
        { "inlineData": { "mimeType": "image/jpeg", "data": "<base64>" } }
      ]
    }
  ],
  "generationConfig": {
    "temperature": 0.0,
    "responseMimeType": "application/json",
    "responseSchema": { "... JSON Schema de Spec 002 §4 (tipos UPPERCASE) ..." }
  }
}
```

### 3.3. Mapeo respuesta -> ExtractedProduct

| Campo Gemini          | Campo ExtractedProduct | Transformación                                                        |
|-----------------------|------------------------|-----------------------------------------------------------------------|
| `sku`                 | `$sku`                 | Directo                                                               |
| `batch_or_serial`     | `$batchOrSerial`       | `null` si vacío                                                       |
| `manufacturing_date`  | `$manufacturingDate`   | Validar formato `YYYY-MM-DD`, `null` si inválido                      |
| `expiration_date`     | `$expirationDate`      | Validar formato `YYYY-MM-DD`, `null` si inválido                      |
| `matched_raw_values`  | `$rawCodes`            | Filtrar `$rawCodes` originales cuyo `data` esté en esta lista         |
| `extra_attributes`    | `$extraAttributes`     | Convertir array de `[{"key": k, "value": v}]` a `[k => v]`            |

## 4. Estrategia de Testing (sin red)

Todos los tests usan `MockHttpClient` de Symfony. Cero llamadas reales a Gemini.

### 4.1. Tests unitarios (`tests/Unit/Extraction/GeminiSemanticParserTest.php`)

1. **Respuesta válida con 2 productos:** Mock devuelve JSON con 2 productos, verificar que se mapean correctamente a `ExtractedProduct` con todos los campos (incluyendo `extra_attributes` como key-value map).
2. **Respuesta válida con rawCodes vacíos (rescate visual):** Mock devuelve productos aunque `$rawCodes = []`, verificar que `$rawCodes` de cada `ExtractedProduct` es `[]`.
3. **Vinculación de matched_raw_values:** Pasar 3 `RawDecodedCode`, mock devuelve `matched_raw_values: ["code1", "code2"]` para un producto, verificar que `$rawCodes` del producto contiene exactamente los 2 `RawDecodedCode` correspondientes.
4. **Error HTTP 429 (rate limit):** Mock devuelve status 429, verificar `AiParsingException`.
5. **Error HTTP 500:** Mock devuelve status 500, verificar `AiParsingException`.
6. **Respuesta JSON inválida (no es JSON):** Mock devuelve texto plano, verificar `AiParsingException`.
7. **Respuesta JSON sin clave `products`:** Mock devuelve `{"other": []}`, verificar `AiParsingException`.
8. **API key vacía:** Constructor con `apiKey: ''`, verificar `AiParsingException` al llamar `parseProducts`.
9. **Timeout / TransportException:** Mock lanza `TransportExceptionInterface`, verificar `AiParsingException`.
10. **Proveedor Vertex AI:** Constructor con `provider: 'vertex'`, `project: 'test-project'` y `location: 'global'`; el mock verifica la URL de Vertex y que `contents[0].role` sea `"user"`.

### 4.2. Verificación del request enviado (Request Assertions & Binding)

En los tests 1-3 y 10, además de verificar la respuesta, inspeccionar el request del mock para asegurar:
- URL corresponde al endpoint del proveedor sin query param de api key:
  - `gemini`: `https://generativelanguage.googleapis.com/v1beta/models/{model}:generateContent`.
  - `vertex`: `https://aiplatform.googleapis.com/v1/projects/{project}/locations/{location}/publishers/google/models/{model}:generateContent`.
- Header `x-goog-api-key` contiene la API key correcta.
- `contents[0].role` es `"user"`.
- Body contiene `inlineData` con base64 de la imagen.
- Body contiene los códigos crudos formateados en el prompt.
- `generationConfig` incluye `temperature`, `responseMimeType` y `responseSchema` (con tipos en UPPERCASE).

## 5. Criterios de Aceptación

1. `GeminiSemanticParser` implementa `SemanticParserInterface` y soporta los proveedores `gemini` y `vertex`.
2. Los tests unitarios (incluyendo timeout, request assertions de headers/url, binding 3/2 y endpoint de Vertex AI) pasan en verde.
3. `make check` (cs + stan + test) pasa sin errores.
4. No se realiza ninguna llamada HTTP real en los tests.
5. El prompt del sistema cubre los casos: códigos crudos presentes y códigos crudos vacíos (rescate visual).
