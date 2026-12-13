# Especificación 002: Extracción Híbrida de Códigos (ROI + zbarimg + IA)

- **Estado:** Borrador / Lista para implementar
- **Fase:** 2
- **Módulo:** `ScanOrderIa\Extraction`
- **Depende de:** `ScanOrderIa\Capture\CapturedImage` (Spec 001)

## 1. Objetivo
Detectar, decodificar y estructurar todos los códigos de barras 1D y códigos QR presentes en una captura de encuadre fijo (`CapturedImage`), separando el código de barras del número de pedido (esquina superior derecha) de los códigos asociados a los productos (columna izquierda de arriba hacia abajo) mediante un flujo híbrido que prioriza librerías deterministas (Imagick + zbarimg) y emplea IA (Gemini) para normalización semántica, agrupación espacial y respaldo visual.

## 2. Requisitos Funcionales
1. **Recorte por Regiones de Interés (ROI) configurables (`config/extraction.json`):**
   - El sistema debe definir mediante coordenadas porcentuales (`x`, `y`, `width`, `height` en rango `0.0` a `1.0`) dos zonas obligatorias:
     - `order_region`: Cuadrante superior derecho (contiene exclusivamente un código de barras 1D con el número de pedido).
     - `products_region`: Franja izquierda de arriba hacia abajo (contiene los códigos 1D y/o QR de los productos).
   - Nunca se deben hardcodear coordenadas en píxeles en el dominio.
2. **Decodificación determinista (`zbarimg`):**
   - Sobre cada recorte generado se ejecutará `zbarimg` para obtener la simbología (`CODE-128`, `EAN-13`, `QR-Code`, etc.), el valor textual crudo exacto y las coordenadas relativas de detección dentro de la imagen.
   - En `order_region`, la extracción del número de pedido es estrictamente determinista vía `zbarimg` (debe ser un código de barras 1D; nunca un QR).
   - En `products_region`, las coordenadas verticales (`Y`) de cada código detectado permitirán agrupar códigos cercanos verticalmente que pertenezcan a un mismo producto (ya que un producto puede tener un código de barras, un QR o ambos) y mantener el orden de lectura de arriba hacia abajo.
3. **Normalización semántica y respaldo visual mediante IA (`fallback_only`):**
   - El comportamiento de la IA se controla mediante el flag booleano `ai.fallback_only` en `config/extraction.json`:
     - **`fallback_only: false`** (Modo híbrido completo - por defecto): Siempre envía los resultados crudos de `zbarimg` (`$rawCodes`) junto con la imagen recortada de `products_region` al proveedor de IA para normalizar tramas (GS1-128, JSON, URLs, texto delimitado), consolidar pares Barras+QR y rescatar visualmente cualquier código que `zbarimg` no haya podido decodificar.
     - **`fallback_only: true`** (Modo bajo demanda): Si `zbarimg` decodifica códigos simples/directos sin ambigüedad, un parser local determinista construye los `ExtractedProduct` sin consumir tokens de IA. La llamada a IA se dispara únicamente cuando `zbarimg` devuelve `[]` (respaldo visual total) o cuando las cadenas crudas requieren interpretación semántica compleja.
   - **Regla de Respaldo Visual ante fallo de `zbarimg`:** Si `zbarimg` devuelve una lista vacía (`[]`) en `products_region`, el extractor no debe abortar inmediatamente; debe invocar `SemanticParserInterface::parseProducts([], $productsRegionImagePath)` para que la IA analice visualmente la imagen recortada. Solo si tanto `zbarimg` como la IA devuelven cero productos se lanzará `NoProductsDetectedException`.
4. **Campos obligatorios y opcionales por producto:**
   - **Obligatorios:** `sku` (identificador de artículo), `rawCodes` (lista de cadenas crudas asociadas a ese producto; puede ser vacía `[]` si el producto fue rescatado exclusivamente por lectura visual de IA).
   - **Opcionales (extraer si están presentes en alguno de los códigos o etiquetas del producto, `null` si no existen):**
     - `batchOrSerial`: Número de lote o número de serie.
     - `manufacturingDate`: Fecha de fabricación normalizada en formato ISO-8601 (`YYYY-MM-DD`).
     - `expirationDate`: Fecha de caducidad normalizada en formato ISO-8601 (`YYYY-MM-DD`).
     - `extraAttributes`: Mapa clave-valor (`array<string, string|int|float|bool>`) para cualquier otro dato codificado relevante (peso, variante, cantidad, proveedor, origen de lectura visual, etc.).

## 3. Contrato Técnico (Interfaces, Config y DTOs)

### 3.1. Esquema de Configuración (`config/extraction.json`)
```json
{
    "roi": {
        "order_region": {
            "x": 0.55,
            "y": 0.0,
            "width": 0.45,
            "height": 0.25
        },
        "products_region": {
            "x": 0.0,
            "y": 0.0,
            "width": 0.55,
            "height": 1.0
        }
    },
    "decoder": {
        "binary": "zbarimg",
        "timeout_seconds": 10
    },
    "ai": {
        "provider": "gemini",
        "model": "gemini-2.5-flash",
        "fallback_only": false,
        "temperature": 0.0,
        "timeout_seconds": 30
    }
}
```

### 3.2. Contratos PHP (namespace `ScanOrderIa\Extraction`)

**`BoundingBox`** (Value Object `final readonly`):
- `public float $x`
- `public float $y`
- `public float $width`
- `public float $height`

**`RawDecodedCode`** (DTO `final readonly`):
- `public string $symbology` (Ej. `"QR-Code"`, `"CODE-128"`)
- `public string $data` (Cadena exacta decodificada)
- `public int $centerY` (Posición vertical relativa para ordenación top-to-bottom)

**`ExtractedProduct`** (DTO `final readonly`):
- `public string $sku`
- `public ?string $batchOrSerial`
- `public ?string $manufacturingDate` (Formato `YYYY-MM-DD` o `null`)
- `public ?string $expirationDate` (Formato `YYYY-MM-DD` o `null`)
- `public array $rawCodes` (`list<RawDecodedCode>`)
- `public array $extraAttributes` (`array<string, scalar>`)

**`ExtractionResult`** (DTO `final readonly`):
- `public string $orderNumber`
- `public RawDecodedCode $rawOrderCode`
- `public array $products` (`list<ExtractedProduct>`)
- `public \DateTimeImmutable $extractedAt`

**`ImageCropperInterface`:**
- `public function crop(string $imagePath, BoundingBox $region): string;` (Devuelve ruta a imagen temporal recortada).

**`BarcodeDecoderInterface`:**
- `public function decode(string $imagePath): array;` (Devuelve `list<RawDecodedCode>`).

**`SemanticParserInterface`:**
- `public function parseProducts(array $rawCodes, string $productsRegionImagePath): array;` (Recibe `list<RawDecodedCode>` —posiblemente vacía— y la ruta al recorte de productos; devuelve `list<ExtractedProduct>`).

**`CodeExtractorInterface`:**
- `public function extract(CapturedImage $image): ExtractionResult;`

## 4. Esquema JSON de Respuesta de IA (Structured Output)
La implementación de `SemanticParserInterface` debe forzar al modelo de IA a responder estrictamente bajo este contrato JSON:

```json
{
  "type": "object",
  "required": ["products"],
  "properties": {
    "products": {
      "type": "array",
      "items": {
        "type": "object",
        "required": ["sku", "batch_or_serial", "manufacturing_date", "expiration_date", "matched_raw_values", "extra_attributes"],
        "properties": {
          "sku": { "type": "string" },
          "batch_or_serial": { "type": ["string", "null"] },
          "manufacturing_date": { "type": ["string", "null"], "description": "ISO 8601 YYYY-MM-DD" },
          "expiration_date": { "type": ["string", "null"], "description": "ISO 8601 YYYY-MM-DD" },
          "matched_raw_values": {
            "type": "array",
            "items": { "type": "string" },
            "description": "Cadenas crudas de zbarimg asociadas a este producto, o vacío si se extrajo visualmente"
          },
          "extra_attributes": {
            "type": "object",
            "additionalProperties": true
          }
        }
      }
    }
  }
}
```

## 5. Manejo de Errores y Casos Borde
- **Excepciones de dominio** bajo `ScanOrderIa\Extraction\Exception`:
  - `OrderCodeNotFoundException`: No se detecta ningún código de barras en `order_region`, o el código detectado es un QR en lugar de un código de barras 1D.
  - `NoProductsDetectedException`: Ni `zbarimg` ni el respaldo visual de IA (`SemanticParserInterface`) logran identificar ningún producto en `products_region`.
  - `DecoderExecutionException`: Error al invocar `zbarimg` o tiempo de espera agotado.
  - `AiParsingException`: Error de red/API con el proveedor de IA, timeout o respuesta que no cumple el JSON Schema esperado.
- **Limpieza de temporales:** Los recortes generados en disco durante `extract()` deben eliminarse en un bloque `finally` antes de retornar o lanzar excepción.

## 6. Criterios de Aceptación (Tests obligatorios)
1. **Validación de ROI (`ImageCropper`):** Dado una imagen de 1000x1000 y un `BoundingBox(0.55, 0.0, 0.45, 0.25)`, genera un recorte exacto de 450x250 píxeles.
2. **Rechazo de QR en zona de pedido:** Si `order_region` contiene únicamente un código con simbología `QR-Code`, el extractor lanza `OrderCodeNotFoundException`.
3. **Respaldo visual cuando `zbarimg` devuelve `[]`:** Si `BarcodeDecoderInterface::decode()` retorna `[]` en `products_region`, el extractor delega en `SemanticParserInterface::parseProducts([], $cropPath)` y devuelve los productos rescatados visualmente. Si la IA también retorna `[]`, lanza `NoProductsDetectedException`.
4. **Comportamiento del flag `fallback_only`:**
   - Con `fallback_only: false`, siempre invoca `SemanticParserInterface`.
   - Con `fallback_only: true`, omite la llamada a IA si `zbarimg` ya devolvió códigos simples estructurables localmente, y la invoca únicamente si `zbarimg` falla (`[]`) o detecta tramas complejas.
5. **Agrupación de producto con doble código (Barras + QR):** Cuando un mismo producto presenta un código de barras con el SKU y un QR con lote y fecha de caducidad, `ExtractionResult` consolida ambos en un único `ExtractedProduct` con `rawCodes` conteniendo los 2 códigos.
6. **Normalización de fechas y atributos:** Cadenas en formato compacto (ej. `261231` o `31/12/2026`) se normalizan a `2026-12-31`, y campos adicionales no estándar se preservan en `extraAttributes`.
7. **Suite de Regresión sobre muestras reales (`tests/fixtures/samples/`):** Procesando las 3 fotos reales, los `ExtractionResult` generados coinciden al 100% con los ficheros `.json` de referencia.
