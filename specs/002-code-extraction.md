# Especificación 002: Extracción Híbrida de Códigos (zbarimg + IA)

- **Estado:** Implementado / Verificado en modo offline e híbrido real con Vertex AI (Fase 4, 2026-12-14). La evidencia híbrida se documenta en `plans/fase-4-validacion-hibrida.md`.
- **Fase:** 2
- **Módulo:** `ScanOrderIa\Extraction`
- **Depende de:** `ScanOrderIa\Capture\CapturedImage` (Spec 001)

## 1. Objetivo
Detectar, decodificar y estructurar todos los códigos de barras 1D y códigos QR presentes en una captura de encuadre fijo (`CapturedImage`) correspondiente a material óptico (cajas de lentillas, cajas de soluciones de mantenimiento, estuches para guardar lentillas, etc.), identificando el código de pedido (`CODE-39` en el cuadrante superior derecho con prefijo de año) y extrayendo los datos de los productos cuyos códigos pueden ubicarse en cualquier cuadrante de la imagen mediante un flujo híbrido (zbarimg + IA con respaldo visual).

## 2. Requisitos Funcionales
1. **Identificación del código de pedido:**
   - El número de pedido se encuentra en un código de barras con simbología `CODE-39` ubicado aproximadamente en el cuadrante superior derecho (región `order_region` calibrada en `config/extraction.json`: `x: 0.40, y: 0.0, width: 0.60, height: 0.50`).
   - Su valor debe comenzar por las 2 últimas cifras del año en curso (ej. `26` en 2026, `27` en 2027). Durante una ventana de transición configurable al inicio de cada año (`transition_days_into_new_year: 30`), se aceptarán también códigos que comiencen por las 2 últimas cifras del año anterior para cubrir pedidos generados en los días previos al cambio de año.
   - **Selección:** Se toma el primer `CODE-39` cuyo valor empiece por el prefijo de año esperado. Si existen dos códigos `CODE-39` válidos distintos, se elige el primero (limitación documentada de la PoC). Si no hay ninguno válido, se lanza `OrderCodeNotFoundException`.
   - **Exclusión:** Todo código detectado en la imagen cuyo `data` coincida exactamente con el número de pedido validado se descarta de la lista de códigos de producto.
2. **Códigos de producto en cualquier cuadrante:**
   - Los códigos de barras y/o códigos QR correspondientes a los productos (cajas de lentillas, soluciones, estuches, etc.) pueden aparecer en cualquiera de los cuatro cuadrantes (arriba-izquierda, arriba-derecha, abajo-izquierda o abajo-derecha), excluyendo el código de pedido validado.
   - Cada producto puede tener un código de barras, un código QR o ambos (incluso separados en la imagen).
3. **Decodificación determinista (`zbarimg`) con bandas horizontales:**
   - Se ejecutará `zbarimg` sobre la imagen completa y adicionalmente en N bandas horizontales configurables (`decoder.bands`, por defecto `10`). Cada banda es una franja horizontal de altura `image_height / bands`.
   - `centerY` de cada código se calcula como el centro de la banda donde se detecta. Si un código solo aparece en la pasada completa pero en ninguna banda, `centerY = 0`.
   - Se deduplican resultados por par `(symbology, data)`: un mismo código detectado en la pasada completa y en una banda cuenta una sola vez, conservando el `centerY` de la banda.
   - Para el recorte de `order_region` se usa `ImageCropperInterface` con Imagick.
4. **Normalización semántica y respaldo visual mediante IA (`fallback_only`):**
   - El comportamiento se controla mediante `ai.enabled` y `ai.fallback_only` en `config/extraction.json`:
     - **`ai.enabled: false`** (Modo determinista / offline): Sustituye el parser de IA por `Gs1DeterministicParser`, que interpreta los códigos crudos como GS1 element strings (`(01)`, `(10)`, `(11)`, `(17)`, `(21)`) sin hacer llamadas de red. Si `zbarimg` no detecta productos, se lanza `NoProductsDetectedException`. Pensado para tests E2E offline y ejecuciones sin API key.
     - **`ai.enabled: true`** (por defecto): Se aplica la política de `fallback_only` descrita a continuación con `GeminiSemanticParser`.
     - **`fallback_only: false`** (Modo híbrido completo - por defecto): Envía los códigos crudos detectados junto con la imagen al proveedor de IA bajo un JSON Schema estricto para consolidar códigos (barras + QR de un mismo producto), normalizar campos y rescatar visualmente códigos o etiquetas no decodificados por `zbarimg`.
     - **`fallback_only: true`** (Modo bajo demanda): Con parser de IA, resuelve localmente los casos simples (SKU = dato crudo) y llama a la IA únicamente si `zbarimg` no detecta códigos o si hay tramas complejas/ambiguas. Con parser determinista, siempre intenta enriquecer los códigos GS1 y recurre al SKU crudo si no obtiene productos.
   - **Regla de Respaldo Visual ante fallo de `zbarimg`:** Si `zbarimg` devuelve una lista vacía (`[]`) para los códigos de producto, el extractor no debe abortar de inmediato; debe invocar a la IA con la imagen para intentar leer e identificar los productos visualmente. Solo si tras ambos pasos no hay productos identificables se lanzará `NoProductsDetectedException`.
   - **Parser GS1 determinista:** `Gs1ElementStringParser` reconoce formatos entre paréntesis (`(01)...(10)...`), concatenados con separador GS (`\x1D`) y prefijos de identificador de simbología (`]d2`, `]Q3`, etc.). Normaliza GTIN a 14 dígitos y fechas `YYMMDD` a `YYYY-MM-DD` (siglo 2000–2099, día `00` → `01`). `Gs1DeterministicParser` agrupa los códigos por GTIN y asocia EAN/UPC planos al GTIN ya detectado. Los valores no numéricos o con longitud no GTIN se descartan. Especificación detallada: `specs/002c-gs1-deterministic-parser.md`.
5. **Campos por producto (dominio óptico):**
   - **Obligatorios:** `sku` (identificador de artículo), `rawCodes` (lista de códigos crudos asociados; puede ser vacía `[]` si fue rescatado exclusivamente por visión IA).
   - **Opcionales (`null` si no constan):**
     - `batchOrSerial`: Número de lote o serie.
     - `manufacturingDate`: Fecha de fabricación normalizada en formato ISO-8601 (`YYYY-MM-DD`).
     - `expirationDate`: Fecha de caducidad normalizada en formato ISO-8601 (`YYYY-MM-DD`).
     - `extraAttributes`: Mapa clave-valor (`array<string, scalar>`) con otros datos relevantes (ej. `category`: `"contact_lenses"` | `"solution"` | `"lens_case"` | `"other"`, `power`, `base_curve`, `diameter`, `volume_ml`, `pack_size`, etc.).

## 3. Contrato Técnico (Interfaces, Config y DTOs)

### 3.1. Esquema de Configuración (`config/extraction.json`)
```json
{
    "order_region": {
        "x": 0.40,
        "y": 0.0,
        "width": 0.60,
        "height": 0.50
    },
    "order_barcode": {
        "symbology": "CODE-39",
        "year_prefix_digits": 2,
        "transition_days_into_new_year": 30
    },
    "decoder": {
        "binary": "zbarimg",
        "timeout_seconds": 10,
        "bands": 10
    },
    "ai": {
        "provider": "vertex",
        "model": "gemini-3.8-flash",
        "project": "",
        "location": "global",
        "enabled": true,
        "fallback_only": false,
        "temperature": 0.0,
        "timeout_seconds": 90
    }
}
```

### 3.2. Contratos PHP (namespace `ScanOrderIa\Extraction`)

> **Nota PHP 8.1:** Todos los DTOs y Value Objects se declaran como `final class` con propiedades `readonly` en el constructor (no `final readonly class`, que requiere PHP 8.2).

**`BoundingBox`** (Value Object `final class` con propiedades `readonly`):
- `public float $x`
- `public float $y`
- `public float $width`
- `public float $height`

**`RawDecodedCode`** (DTO `final class` con propiedades `readonly`):
- `public string $symbology` (Ej. `"QR-Code"`, `"CODE-39"`)
- `public string $data` (Cadena exacta decodificada)
- `public int $centerY` (Centro de la banda horizontal donde se detectó; `0` si solo se detectó en la pasada completa)

**`ExtractedProduct`** (DTO `final class` con propiedades `readonly`):
- `public string $sku`
- `public ?string $batchOrSerial`
- `public ?string $manufacturingDate` (Formato `YYYY-MM-DD` o `null`)
- `public ?string $expirationDate` (Formato `YYYY-MM-DD` o `null`)
- `public array $rawCodes` (`list<RawDecodedCode>`)
- `public array $extraAttributes` (`array<string, scalar>`)

**`ExtractionResult`** (DTO `final class` con propiedades `readonly`):
- `public string $orderNumber`
- `public RawDecodedCode $rawOrderCode`
- `public array $products` (`list<ExtractedProduct>`)
- `public \DateTimeImmutable $extractedAt`
- `public bool $aiInvoked` (`true` solo si el parser semántico configurado es de IA y se invocó; `false` con `Gs1DeterministicParser`/`NullSemanticParser` o cuando `fallback_only: true` evita la llamada)

**`ImageCropperInterface`:**
- `public function crop(string $imagePath, BoundingBox $region): string;` (Devuelve ruta a imagen temporal recortada).

**`BarcodeDecoderInterface`:**
- `public function decode(string $imagePath): array;` (Devuelve `list<RawDecodedCode>`. Ejecuta pasada completa + bandas horizontales, deduplica por `(symbology, data)`).

**`SemanticParserInterface`:**
- `public function parseProducts(array $rawCodes, string $imagePath): array;` (Recibe `list<RawDecodedCode>` —posiblemente vacía— y la ruta a la imagen; devuelve `list<ExtractedProduct>`).
- `public function isAiBacked(): bool;` (`true` para `GeminiSemanticParser`; `false` para los parsers deterministas, de modo que la orquestación y la telemetría distingan el modo offline).

**`CodeExtractorInterface`:**
- `public function extract(CapturedImage $image, ?\DateTimeImmutable $referenceDate = null): ExtractionResult;`

## 4. Esquema JSON de Respuesta de IA (Structured Output)
La implementación de `SemanticParserInterface` debe forzar al modelo de IA a responder estrictamente bajo este contrato JSON:

```json
{
  "type": "OBJECT",
  "required": ["products"],
  "properties": {
    "products": {
      "type": "ARRAY",
      "items": {
        "type": "OBJECT",
        "required": ["sku", "batch_or_serial", "manufacturing_date", "expiration_date", "matched_raw_values", "extra_attributes"],
        "properties": {
          "sku": { "type": "STRING" },
          "batch_or_serial": { "type": "STRING", "nullable": true },
          "manufacturing_date": { "type": "STRING", "nullable": true, "description": "ISO 8601 YYYY-MM-DD" },
          "expiration_date": { "type": "STRING", "nullable": true, "description": "ISO 8601 YYYY-MM-DD" },
          "matched_raw_values": {
            "type": "ARRAY",
            "items": { "type": "STRING" }
          },
          "extra_attributes": {
            "type": "ARRAY",
            "items": {
              "type": "OBJECT",
              "required": ["key", "value"],
              "properties": {
                "key": { "type": "STRING" },
                "value": { "type": "STRING" }
              }
            }
          }
        }
      }
    }
  }
}
```

## 5. Manejo de Errores y Casos Borde
- **Excepciones de dominio** bajo `ScanOrderIa\Extraction\Exception`:
  - `OrderCodeNotFoundException`: No existe un código `CODE-39` válido en `order_region` o su prefijo no coincide con el año en curso (ni con el año anterior dentro de la ventana de transición configurada).
  - `NoProductsDetectedException`: Ni `zbarimg` ni la IA identifican productos en la imagen.
  - `DecoderExecutionException`: Fallo de ejecución o timeout de `zbarimg`.
  - `AiParsingException`: Error de comunicación o respuesta inválida/fuera de esquema de la IA.
- **Limpieza de temporales:** Cualquier recorte temporal generado en disco debe borrarse en un bloque `finally`.
- **Limitación PoC:** Si existen dos códigos `CODE-39` válidos con prefijo de año correcto en `order_region`, se selecciona el primero. Esto se documenta como limitación conocida.

## 6. Criterios de Aceptación (Tests obligatorios)
1. **Validación de pedido CODE-39 y prefijo de año:** Acepta `2612345` en 2026; acepta tanto `26...` como `27...` durante los primeros 30 días de 2027 según `transition_days_into_new_year`; rechaza códigos QR, simbologías no CODE-39 o prefijos fuera de rango lanzando `OrderCodeNotFoundException`.
2. **Exclusión del código de pedido:** El código de pedido validado no aparece en la lista de códigos de producto.
3. **Deduplicación por bandas:** Un código detectado en la pasada completa y en la banda 3 aparece una sola vez en el resultado con `centerY` correspondiente a la banda.
4. **Códigos de producto repartidos en distintos cuadrantes:** Detecta y asocia correctamente códigos situados en cualquiera de los 4 cuadrantes.
5. **Respaldo visual cuando `zbarimg` devuelve `[]`:** Invoca a la IA con la imagen cuando no hay lecturas de `zbarimg` y devuelve los productos rescatados; lanza `NoProductsDetectedException` si la IA tampoco detecta ninguno.
6. **Comportamiento de `fallback_only` y `ai.enabled`:** Respeta tanto `fallback_only: false` como `fallback_only: true`; con `ai.enabled: false` usa `Gs1DeterministicParser`, no realiza llamadas de red y lanza `NoProductsDetectedException` si no hay productos deterministas. Con parser de IA y `fallback_only: true`, no invoca al modelo cuando hay códigos de producto y `aiInvoked` queda en `false`.
7. **Regresión sobre las 6 muestras reales:** Coincidencia con los resultados esperados de las 6 fotos de prueba. La ejecución determinista y el modo offline quedan cubiertos en la Fase 3; la reconciliación con la respuesta real de Gemini y la ground truth definitiva se completan en la Fase 4. *Nota: `sample_001`–`sample_003` son las originales; el cliente añadió `sample_004`–`sample_006` durante la Fase 3.*
