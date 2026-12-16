# Especificación 002: Extracción de Códigos (ZXing-C++)

- **Estado:** Implementado / Verificado en modo offline. 9/9 muestras extraen código de pedido.
- **Fase:** 2
- **Módulo:** `ScanOrderIa\Extraction`
- **Depende de:** `ScanOrderIa\Capture\CapturedImage` (Spec 001)

## 1. Objetivo
Detectar y decodificar todos los códigos de barras 1D y códigos 2D **Data Matrix** presentes en una captura de encuadre fijo (`CapturedImage`) correspondiente a material óptico (cajas de lentillas, cajas de soluciones de mantenimiento, estuches para guardar lentillas, etc.), identificando el código de pedido (`CODE-39` en el cuadrante superior derecho con prefijo de año) y devolviendo los códigos crudos de producto para que la capa de validación los interprete.

> **Nomenclatura:** el cliente llama «QR» a los códigos 2D de las cajas, pero en realidad son **Data Matrix**. La documentación usa «Data Matrix» para referirse a ellos.

## 2. Requisitos Funcionales
1. **Identificación del código de pedido:**
   - El número de pedido se encuentra en un código de barras con simbología `CODE-39` ubicado aproximadamente en el cuadrante superior derecho (región `order_region` calibrada en `config/extraction.json`: `x: 0.40, y: 0.0, width: 0.60, height: 0.50`).
   - Su valor debe comenzar por las 2 últimas cifras del año en curso (ej. `26` en 2026, `27` en 2027). Durante una ventana de transición configurable al inicio de cada año (`transition_days_into_new_year: 30`), se aceptarán también códigos que comiencen por las 2 últimas cifras del año anterior para cubrir pedidos generados en los días previos al cambio de año.
   - **Selección:** Se toma el primer `CODE-39` cuyo valor empiece por el prefijo de año esperado. Si existen dos códigos `CODE-39` válidos distintos, se elige el primero (limitación documentada de la PoC). Si no hay ninguno válido, se lanza `OrderCodeNotFoundException`.
   - **Exclusión:** Todo código detectado en la imagen cuyo `data` coincida exactamente con el número de pedido validado se descarta de la lista de códigos de producto.
2. **Códigos de producto en cualquier cuadrante:**
   - Los códigos de barras 1D y/o Data Matrix correspondientes a los productos pueden aparecer en cualquiera de los cuatro cuadrantes (arriba-izquierda, arriba-derecha, abajo-izquierda o abajo-derecha), excluyendo el código de pedido validado.
   - `CodeExtractor` no interpreta ni agrupa los códigos de producto: devuelve la lista cruda `productCodes` (`list<RawDecodedCode>`). La normalización GS1 y la construcción de `ExtractedProduct` se realizan en `OrderValidator` (Spec 003).
   - `CodeExtractor` aplica `removeSubstringCodes()` para eliminar códigos cuyo `data` sea subcadena de otro código (ej. un número de lote leído como CODE-128 independiente que también aparece dentro de un DataMatrix GS1).
3. **Decodificación determinista (ZXing-C++ vía Python):**
   - `ZxingBarcodeDecoder` ejecuta `python3 bin/zxing-decode.py <imagen>` con un timeout configurable (`decoder.timeout_seconds`, por defecto `30`). El script usa `zxing-cpp` (Python bindings) que lee CODE-39, CODE-128, EAN-13, DataMatrix, QR y otros en una sola pasada. Devuelve JSON: `[{"symbology": "...", "data": "..."}]`.
   - `PreprocessingBarcodeDecoder` envuelve a `ZxingBarcodeDecoder`: si la primera pasada devuelve `[]`, reintenta con dos preprocesados de Imagick (mejora de contraste/sharpen/normalize y escala de grises + umbral adaptativo) y fusiona los resultados. Mejora la lectura en capturas con bajo contraste o iluminación desigual (ej. `sample_004`, `sample_008`).
   - `centerY` de cada código es siempre `0` (ZXing no reporta posición por bandas).
   - Para el recorte de `order_region` se usa `ImageCropperInterface` con Imagick.
4. **Parser GS1 determinista (en `OrderValidator`):**
   - `Gs1ElementStringParser` reconoce formatos entre paréntesis (`(01)...(10)...`), concatenados con separador GS (`\x1D`) y prefijos de identificador de simbología (`]d2`, `]Q3`, etc.). Normaliza GTIN a 14 dígitos y fechas `YYMMDD` a `YYYY-MM-DD` (siglo 2000-2099, día `00` -> `01`). `Gs1DeterministicParser` agrupa los códigos por GTIN y asocia EAN/UPC planos al GTIN ya detectado.
5. **Campos por producto (dominio óptico):**
   - **Obligatorios:** `sku` (identificador de artículo), `rawCodes` (lista de códigos crudos asociados; puede ser vacía `[]`).
   - **Opcionales (`null` si no constan):**
     - `batchOrSerial`: Número de lote o serie.
     - `manufacturingDate`: Fecha de fabricación normalizada en formato ISO-8601 (`YYYY-MM-DD`).
     - `expirationDate`: Fecha de caducidad normalizada en formato ISO-8601 (`YYYY-MM-DD`).
     - `extraAttributes`: Mapa clave-valor (`array<string, scalar>`) con otros datos relevantes.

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
        "timeout_seconds": 30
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
- `public string $symbology` (Ej. `"DataMatrix"`, `"QRCode"`, `"CODE-39"`, `"EAN-13"`)
- `public string $data` (Cadena exacta decodificada)
- `public int $centerY` (Siempre `0`; mantenido por compatibilidad)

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
- `public array $productCodes` (`list<RawDecodedCode>`, códigos crudos de producto; excluye el código de pedido)
- `public \DateTimeImmutable $extractedAt`

**`ImageCropperInterface`:**
- `public function crop(string $imagePath, BoundingBox $region): string;` (Devuelve ruta a imagen temporal recortada).

**`BarcodeDecoderInterface`:**
- `public function decode(string $imagePath): array;` (Devuelve `list<RawDecodedCode>` deduplicada por `(symbology, data)`).
- Implementaciones: `ZxingBarcodeDecoder` (zxing-cpp, todas las simbologías en una pasada) y `PreprocessingBarcodeDecoder` (decorador de reintento con preprocesado).

**`ZxingBarcodeDecoder`:**
- Ejecuta `python3 bin/zxing-decode.py <imagen>` con timeout configurable.
- El script Python usa `zxingcpp.read_barcodes()` y devuelve JSON.
- Normaliza las simbologías de ZXing a las convenciones del proyecto (`"Code 39"` -> `"CODE-39"`, `"Data Matrix"` -> `"DataMatrix"`, etc.).
- Devuelve `RawDecodedCode` con `centerY = 0`.

**`PreprocessingBarcodeDecoder`:**
- Recibe un `BarcodeDecoderInterface` interno. Si la primera pasada devuelve códigos, los devuelve tal cual.
- Si devuelve `[]`, ejecuta dos pasadas preprocesadas con Imagick (enhance/sharpen/normalize y grayscale + adaptive threshold), decodifica cada una con el interno y fusiona los resultados deduplicando por `(symbology, data)`.

**`OrderCodeValidator`:**
- `public function findOrderCode(array $codes, ?\DateTimeImmutable $referenceDate = null): RawDecodedCode;`
- Busca el primer código con la simbología configurada (`CODE-39`) cuyo prefijo coincida con el año de referencia o, dentro de la ventana de transición, con el año anterior. Si no existe, lanza `OrderCodeNotFoundException`.

**`CodeExtractorInterface`:**
- `public function extract(CapturedImage $image, ?\DateTimeImmutable $referenceDate = null): ExtractionResult;`

**`CodeExtractor`:**
- Constructor: `ImageCropperInterface $cropper`, `BarcodeDecoderInterface $decoder`, `OrderCodeValidator $orderValidator`, `BoundingBox $orderRegion`.
- Flujo: recorta `orderRegion` y decodifica con `decoder` -> `OrderCodeValidator::findOrderCode()` -> decodifica la imagen completa con `decoder` -> excluye de `productCodes` todo código cuyo `data` coincida con el del pedido -> aplica `removeSubstringCodes()` -> devuelve `ExtractionResult`.
- Limpia los temporales generados en un bloque `finally`.

## 4. Manejo de Errores y Casos Borde
- **Excepciones de dominio** bajo `ScanOrderIa\Extraction\Exception`:
  - `OrderCodeNotFoundException`: No existe un código `CODE-39` válido en `order_region` o su prefijo no coincide con el año en curso (ni con el año anterior dentro de la ventana de transición configurada).
  - `DecoderExecutionException`: Fallo de ejecución o timeout de `bin/zxing-decode.py`.
  - `InvalidConfigException`: Configuración inválida de `config/extraction.json`.
- **Limpieza de temporales:** Cualquier recorte temporal generado en disco debe borrarse en un bloque `finally`.
- **Lista de códigos de producto vacía:** No es un error en Extracción; `CodeExtractor` devuelve `productCodes: []` y la validación decide el resultado.
- **Limitación PoC:** Si existen dos códigos `CODE-39` válidos con prefijo de año correcto en `order_region`, se selecciona el primero.

## 5. Criterios de Aceptación
1. **Validación de pedido CODE-39 y prefijo de año:** Acepta `2612345` en 2026; acepta tanto `26...` como `27...` durante los primeros 30 días de 2027 según `transition_days_into_new_year`; rechaza códigos Data Matrix/QR, simbologías no CODE-39 o prefijos fuera de rango lanzando `OrderCodeNotFoundException`.
2. **Exclusión del código de pedido:** El código de pedido validado no aparece en `ExtractionResult::$productCodes`.
3. **Deduplicación de subcadenas:** Un código cuyo `data` sea subcadena de otro código (ej. batch label dentro de un Data Matrix GS1) se elimina con `removeSubstringCodes()`.
4. **Preprocesado ante lista vacía:** Un código de pedido o de producto ilegible en la primera pasada se recupera con las pasadas de mejora de contraste o umbral adaptativo (ej. `sample_004`, `sample_008`).
5. **Códigos de producto repartidos en distintos cuadrantes:** Se devuelven todos los códigos crudos situados en cualquiera de los 4 cuadrantes, sin interpretarlos.
6. **Regresión sobre las 9 muestras reales:** `tests/Integration/Extraction/DeterministicRegressionTest.php` verifica 8 muestras (excluye `sample_008`). Las 9 muestras extraen código de pedido; los estados esperados se documentan en `tests/fixtures/ground_truth/README.md`.
