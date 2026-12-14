# Especificación 002a: GeminiSemanticParser (Implementación real de SemanticParserInterface)

- **Estado:** Implementado / Verificado con dobles de prueba. La llamada real a Gemini con clave válida se verifica en la Fase 4 (ver `plans/fase-4-validacion-hibrida.md`).
- **Fase:** 2
- **Módulo:** `ScanOrderIa\Extraction`
- **Depende de:** Spec 002 (contratos, DTOs y JSON Schema ya definidos)
- **Independiente de:** Spec 002b (ExtractionConfig + ExtractionFactory)

## 1. Objetivo
Implementar `SemanticParserInterface` con una clase `GeminiSemanticParser` que envíe los códigos crudos decodificados y la imagen a la API de Gemini (modelo configurable, por defecto `gemini-2.5-flash`) usando Structured Output (JSON Schema estricto) y devuelva `list<ExtractedProduct>`.

## 2. Requisitos Funcionales

1. **Llamada a la API de Gemini:**
   - Endpoint: `https://generativelanguage.googleapis.com/v1beta/models/{model}:generateContent`
   - Autenticación: header HTTP `x-goog-api-key` con valor de `GEMINI_API_KEY`.
   - La imagen se envía como `inlineData` (base64 + mime type `image/jpeg`).
   - Los códigos crudos se envían como texto en el prompt del sistema, formateados como lista JSON.
   - `generationConfig.temperature` configurable (por defecto `0.0`).
   - `generationConfig.responseMimeType`: `"application/json"`.
   - `generationConfig.responseSchema`: el JSON Schema definido en Spec 002, sección 4 (tipos en mayúsculas: `STRING`, `OBJECT`, `ARRAY`, `nullable: true`, y `extra_attributes` como array de objetos key-value).

2. **Prompt del sistema:**
   - Debe instruir al modelo a: analizar la imagen de productos ópticos (lentillas, soluciones, estuches), consolidar códigos de barras y QR que pertenezcan al mismo producto, normalizar fechas a ISO-8601 y extraer atributos adicionales.
   - Cuando `$rawCodes` esté vacío, el prompt debe indicar que intente rescatar productos visualmente desde la imagen.
   - El prompt debe estar en inglés para maximizar la calidad del modelo.

3. **Parseo de respuesta:**
   - Decodificar el JSON de respuesta de Gemini.
   - Mapear cada producto del array `products` a un `ExtractedProduct`.
   - Vincular `matched_raw_values` con los `RawDecodedCode` originales pasados en `$rawCodes` (match por `data`).
   - Mapear `extra_attributes` (recibido como array de objetos con `key` y `value`) a un array asociativo `array<string, scalar>`.
   - Si la respuesta no contiene JSON válido o no cumple el schema, lanzar `AiParsingException`.

4. **Manejo de errores:**
   - Timeout configurable (por defecto 30s) pasado como opción del HTTP client.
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
        private readonly string $model = 'gemini-2.5-flash',
        private readonly float $temperature = 0.0,
        private readonly int $timeoutSeconds = 30,
    ) {}

    /** @param list<RawDecodedCode> $rawCodes
     *  @return list<ExtractedProduct> */
    public function parseProducts(array $rawCodes, string $imagePath): array;
}
```

### 3.2. Estructura de request a Gemini

```json
{
  "contents": [
    {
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

### 4.2. Verificación del request enviado (Request Assertions & Binding)

En los tests 1-3, además de verificar la respuesta, inspeccionar el request del mock para asegurar:
- URL corresponde al endpoint sin query param de api key (`https://generativelanguage.googleapis.com/v1beta/models/{model}:generateContent`).
- Header `x-goog-api-key` contiene la API key correcta.
- Body contiene `inlineData` con base64 de la imagen.
- Body contiene los códigos crudos formateados en el prompt.
- `generationConfig` incluye `temperature`, `responseMimeType` y `responseSchema` (con tipos en UPPERCASE).

## 5. Criterios de Aceptación

1. `GeminiSemanticParser` implementa `SemanticParserInterface`.
2. Los tests unitarios (incluyendo timeout, request assertions de headers/url y binding 3/2) pasan en verde.
3. `make check` (cs + stan + test) pasa sin errores.
4. No se realiza ninguna llamada HTTP real en los tests.
5. El prompt del sistema cubre los casos: códigos crudos presentes y códigos crudos vacíos (rescate visual).
