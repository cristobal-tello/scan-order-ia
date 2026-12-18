# Especificación 002: Extracción de Códigos (ZXing-C++)

- **Estado:** Implementado / Verificado en modo offline. Las 25 muestras (9 originales + 16 adicionales) extraen código de pedido.
- **Fase:** 2
- **Módulo:** `ScanOrderIa\Extraction`
- **Depende de:** `ScanOrderIa\Capture\CapturedImage` (Spec 001)

## 1. Objetivo
Detectar y decodificar los códigos permitidos presentes en una captura de encuadre fijo (`CapturedImage`) correspondiente a material óptico (cajas de lentillas, cajas de soluciones de mantenimiento, estuches para guardar lentillas, etc.): el código de pedido (`CODE-39` en el cuadrante superior derecho con prefijo de año) y los códigos de producto `DataMatrix`, `EAN` (`EAN-13`/`EAN-8`) y `CODE-128`, devolviendo los códigos crudos de producto para que la capa de validación los interprete.

> **Nomenclatura:** el cliente llama «QR» a los códigos 2D de las cajas, pero en realidad son **Data Matrix**. La documentación usa «Data Matrix» para referirse a ellos.

> **Regla de simbologías (obligatoria):** solo se decodifican `CODE-39` (exclusivamente para el número de pedido), `DataMatrix`, `EAN` (`EAN-13`/`EAN-8`) y `CODE-128` (para productos). QR, UPC y cualquier otra simbología están **prohibidos**: no se solicitan al decodificador, no se aceptan como códigos de producto y nunca aparecen en `productCodes`.

> **Invariante de proximidad:** en cada caja de producto, el `DataMatrix` y el `EAN` están siempre físicamente próximos entre sí. Esta proximidad es la base de la asociación espacial entre el GTIN del `EAN` y el lote/caducidad del `DataMatrix` cuando este no incluye `(01)`.

## 2. Requisitos Funcionales
1. **Identificación del código de pedido:**
   - El número de pedido se encuentra en un código de barras con simbología `CODE-39` ubicado aproximadamente en el cuadrante superior derecho (región `order_region` calibrada en `config/extraction.json`: `x: 0.40, y: 0.0, width: 0.60, height: 0.50`).
   - Su valor debe comenzar por las 2 últimas cifras del año en curso (ej. `26` en 2026, `27` en 2027). Durante una ventana de transición configurable al inicio de cada año (`transition_days_into_new_year: 30`), se aceptarán también códigos que comiencen por las 2 últimas cifras del año anterior para cubrir pedidos generados en los días previos al cambio de año.
   - **Selección:** Se toma el primer `CODE-39` cuyo valor empiece por el prefijo de año esperado. Si existen dos códigos `CODE-39` válidos distintos, se elige el primero (limitación documentada de la PoC). Si no hay ninguno válido, se lanza `OrderCodeNotFoundException`.
   - **Exclusión:** Todo código detectado en la imagen cuyo `data` coincida exactamente con el número de pedido validado se descarta de la lista de códigos de producto.
2. **Códigos de producto en cualquier cuadrante:**
   - Solo se admiten como códigos de producto las simbologías `DataMatrix`, `EAN` (`EAN-13`/`EAN-8`) y `CODE-128`; pueden aparecer en cualquiera de los cuatro cuadrantes (arriba-izquierda, arriba-derecha, abajo-izquierda o abajo-derecha), excluyendo el código de pedido validado.
   - En cada producto, el `DataMatrix` y el `EAN` están siempre próximos entre sí (misma caja). Esta proximidad permite asociarlos espacialmente en la validación sin depender de que el `DataMatrix` incluya `(01)`.
   - `CodeExtractor` no interpreta ni agrupa los códigos de producto: devuelve la lista cruda `productCodes` (`list<RawDecodedCode>`). La normalización GS1 y la construcción de `ExtractedProduct` se realizan en `OrderValidator` (Spec 003).
   - `CodeExtractor` filtra cualquier simbología no habilitada en `enabledProductSymbologies` (configurable en `product_symbologies` de `extraction.json`), aplica el filtro `isProductCode` para excluir códigos `CODE-128` y `DataMatrix` que no sean GTIN válidos ni element strings GS1 parseables (ej. etiquetas de envío/tracking, DataMatrix no-GS1 como `ynpnsltlhqr - 250924`; los `EAN` pasan sin filtro) y aplica `removeSubstringCodes()` para eliminar códigos cuyo `data` sea subcadena estricta de otro código (ej. un EAN-13 que aparece dentro de un DataMatrix GS1). Códigos con `data` idénticos (misma longitud) nunca se eliminan por este filtro, preservando códigos duplicados procedentes de cajas físicas distintas.
3. **Decodificación determinista (ZXing-C++ vía Python):**
   - `ZxingBarcodeDecoder` ejecuta `python3 bin/zxing-decode.py <imagen>` con un timeout configurable (`decoder.timeout_seconds`, por defecto `30`). El script usa `zxing-cpp` (Python bindings) limitado a las simbologías permitidas: `DataMatrix`, `EAN-13`, `EAN-8`, `CODE-128` y `CODE-39` (este último solo para el pedido). Cualquier otro formato (QR, UPC, etc.) se rechaza con error. Devuelve JSON: `[{"symbology": "...", "data": "...", "position": {"topLeft": {"x": int, "y": int}, "topRight": {...}, "bottomRight": {...}, "bottomLeft": {...}}}]`.
   - Admite `--formats` para restringir simbologías permitidas y `--preprocess` para ejecutar tres pasadas en paralelo y fusionar resultados con deduplicación position-aware por `(symbology, data)`: códigos con idénticos `(symbology, data)` se conservan si la distancia entre sus centros de polígono excede el tamaño del código (ancho del bounding box), preservando códigos idénticos de cajas físicas distintas. Las pasadas son: (0) imagen original, (1) umbral adaptativo rápido con PIL (`BoxBlur` radio 40 + `ImageChops.subtract` offset 128) y (2) escala de grises invertida con `try_denoise=True`, que recupera códigos pequeños impresos en polaridad clara sobre fondo oscuro (ej. el Data Matrix izquierdo de `sample_4464`). La imagen se normaliza a RGB antes de aplicar filtros PIL, evitando fallos con entradas RGBA. El preprocesado se usa tanto para el recorte de pedido como para la imagen completa y recupera códigos en capturas de bajo contraste, iluminación desigual o polaridad invertida (`sample_004`, `sample_007`, `sample_008`, `sample_009`, `sample_4464`).
   - El campo `position` de `RawDecodedCode` contiene las coordenadas de las esquinas del polígono reportadas por ZXing. El centro se calcula bajo demanda a partir de las cuatro esquinas en `Gs1DeterministicParser::codeCenter()`.
   - Para el recorte de `order_region` se usa `ImageCropperInterface` con Imagick.
4. **Parser GS1 determinista (en `OrderValidator`):**
   - `Gs1ElementStringParser` reconoce formatos entre paréntesis (`(01)...(10)...`), concatenados con separador GS (`\x1D`) y prefijos de identificador de simbología (`]d2`, `]Q3`, etc.). Normaliza GTIN a 14 dígitos y fechas `YYMMDD` a `YYYY-MM-DD` (siglo 2000-2099, día `00` -> `01`). Soporta AIs de longitud fija: `(01)` GTIN, `(02)` Content GTIN, `(11)` fabricación, `(12)` vencimiento due, `(13)` envasado, `(15)` consumo preferente, `(16)` venta hasta, `(17)` caducidad, `(20)` variante; y AIs de longitud variable: `(10)` lote, `(21)` serie. Los AIs `(02)`, `(12)`, `(16)` y `(20)` se parsean estructuralmente pero no se asignan a campos de salida. `Gs1DeterministicParser` agrupa los códigos por GTIN y asocia EAN planos al GTIN ya detectado; nunca interpreta simbologías prohibidas como QR. `findMergeIndex` realiza una comprobación de separación física: cuando GTIN+batch+serial coinciden, verifica que los códigos no estén físicamente separados (distancia entre centros de polígono vs. ancho del código) antes de fusionarlos, evitando que cajas idénticas colapsen en un solo producto.
     - **Promoción de GTIN:** los GTINs válidos independientes (ej. EAN-13 sin envoltorio GS1) se promueven a objetos `gs1Entry` para que códigos DataMatrix sin AI `(01)` puedan emparejarse con ellos.
     - **Emparejamiento por proximidad espacial:** cuando un DataMatrix tiene lote/caducidad pero no GTIN, `findClosestUnpairedGtinEntry` calcula la distancia euclidiana entre los centros de los polígonos de los códigos (a partir de los datos de `position`) para emparejarlo con la entrada GTIN no emparejada más cercana. Si los datos de posición no están disponibles, se recurre al emparejamiento por orden de aparición.
   - **`Gs1ParsedData`** (DTO `final class` con propiedades `readonly`): resultado de parsear un element string GS1 con `Gs1ElementStringParser`.
     - `public ?string $gtin` (GTIN normalizado a 14 dígitos o `null`)
     - `public ?string $batch` (Lote o `null`)
     - `public ?string $manufacturingDate` (AI 11, formato `YYYY-MM-DD` o `null`)
     - `public ?string $expirationDate` (AI 17, formato `YYYY-MM-DD` o `null`)
     - `public ?string $serialNumber` (AI 21 o `null`)
     - `public ?string $packagingDate` (AI 13, fecha de envasado, formato `YYYY-MM-DD` o `null`)
     - `public ?string $bestBeforeDate` (AI 15, fecha de consumo preferente, formato `YYYY-MM-DD` o `null`)
5. **Campos por producto (dominio óptico):**
   - **Obligatorios:** `sku` (identificador de artículo), `rawCodes` (lista de códigos crudos asociados; puede ser vacía `[]`).
   - **Opcionales (`null` si no constan):**
     - `batchOrSerial`: Número de lote o serie.
     - `manufacturingDate`: Fecha de fabricación normalizada en formato ISO-8601 (`YYYY-MM-DD`).
     - `expirationDate`: Fecha de caducidad normalizada en formato ISO-8601 (`YYYY-MM-DD`).
     - `packagingDate`: Fecha de envasado normalizada en formato ISO-8601 (`YYYY-MM-DD`), derivada de AI 13.
     - `bestBeforeDate`: Fecha de consumo preferente normalizada en formato ISO-8601 (`YYYY-MM-DD`), derivada de AI 15.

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
    "product_symbologies": {
        "DataMatrix": true,
        "EAN-13": true,
        "EAN-8": true,
        "CODE-128": false
    },
    "decoder": {
        "timeout_seconds": 30
    }
}
```

> **`product_symbologies`** (opcional): mapa de simbologías de producto con un booleano para habilitar/deshabilitar cada una. Si la sección no existe, todas las simbologías de producto quedan habilitadas (retrocompatible). Si la sección existe, **debe listar todas** las simbologías de producto (`DataMatrix`, `EAN-13`, `EAN-8`, `CODE-128`); omitir alguna es un error de configuración (`InvalidConfigException`). Al menos una debe estar habilitada. `CODE-128` está deshabilitado en `config/extraction.json` para excluir etiquetas de envío/tracking.

### 3.2. Contratos PHP (namespace `ScanOrderIa\Extraction`)

> **Nota PHP 8.1:** Todos los DTOs y Value Objects se declaran como `final class` con propiedades `readonly` en el constructor (no `final readonly class`, que requiere PHP 8.2).

**`BoundingBox`** (Value Object `final class` con propiedades `readonly`):
- `public float $x`
- `public float $y`
- `public float $width`
- `public float $height`

**`RawDecodedCode`** (DTO `final class` con propiedades `readonly`):
- `public string $symbology` (Solo `"DataMatrix"`, `"EAN-13"`, `"EAN-8"`, `"CODE-128"` para productos; `"CODE-39"` para el pedido. Simbologías prohibidas como `"QRCode"` nunca deben aparecer)
- `public string $data` (Cadena exacta decodificada)
- `public ?array $position` (Coordenadas de las esquinas del código detectado, `null` si el decodificador no las reporta. Formato: `['topLeft' => ['x' => int, 'y' => int], 'topRight' => ['x' => int, 'y' => int], 'bottomRight' => ['x' => int, 'y' => int], 'bottomLeft' => ['x' => int, 'y' => int]]` con las esquinas del polígono devuelto por ZXing. Las coordenadas son en píxeles absolutos de la imagen)

**`ExtractedProduct`** (DTO `final class` con propiedades `readonly`):
- `public string $sku`
- `public ?string $batchOrSerial`
- `public ?string $manufacturingDate` (Formato `YYYY-MM-DD` o `null`)
- `public ?string $expirationDate` (Formato `YYYY-MM-DD` o `null`)
- `public array $rawCodes` (`list<RawDecodedCode>`, default `[]`)
- `public ?string $packagingDate` (Fecha de envasado, formato `YYYY-MM-DD` o `null`, derivada de AI 13)
- `public ?string $bestBeforeDate` (Fecha de consumo preferente, formato `YYYY-MM-DD` o `null`, derivada de AI 15)

**`ExtractionResult`** (DTO `final class` con propiedades `readonly`):
- `public string $orderNumber`
- `public RawDecodedCode $rawOrderCode`
- `public array $productCodes` (`list<RawDecodedCode>`, códigos crudos de producto; excluye el código de pedido)
- `public \DateTimeImmutable $extractedAt`

**`ImageCropperInterface`:**
- `public function crop(string $imagePath, BoundingBox $region): string;` (Devuelve ruta a imagen temporal recortada).

**`BarcodeDecoderInterface`:**
- `public function decode(string $imagePath, ?array $formats = null, bool $preprocess = false): array;` (Devuelve `list<RawDecodedCode>`. La deduplicación es position-aware y se realiza en el script Python (`bin/zxing-decode.py`), no en PHP: códigos con idénticos `(symbology, data)` se conservan si la distancia entre sus centros excede el tamaño del código, preservando códigos idénticos de cajas físicas distintas. `$formats` es una lista de simbologías permitidas (`DataMatrix`, `EAN-13`, `EAN-8`, `CODE-128`, `CODE-39`) o `null` para todas las permitidas; las simbologías prohibidas se rechazan. `$preprocess` activa las pasadas de preprocesado: umbral adaptativo e inversión en escala de grises con denoise).
- Implementación única: `ZxingBarcodeDecoder`.

**`ZxingBarcodeDecoder`:**
- Ejecuta `python3 bin/zxing-decode.py <imagen>` con timeout configurable, añadiendo `--formats` y `--preprocess` según los parámetros.
- El script Python usa `zxingcpp.read_barcodes()` limitado a `DataMatrix`, `EAN-13`, `EAN-8`, `CODE-128` y `CODE-39`, y devuelve JSON. Los formatos QR, UPC y demás están prohibidos y provocan error si se solicitan. El script devuelve datos de posición (`position`) para cada código detectado, con las coordenadas de las esquinas del polígono reportadas por ZXing.
- Normaliza las simbologías de ZXing a las convenciones del proyecto (`"Code 39"` -> `"CODE-39"`, `"Data Matrix"` -> `"DataMatrix"`, etc.).
- Devuelve `RawDecodedCode` con `position` conteniendo las coordenadas de las esquinas del polígono en píxeles cuando están disponibles.

**`OrderCodeValidatorInterface`:**
- `public function requiredSymbology(): string;`
- `public function findOrderCode(array $codes, ?\DateTimeImmutable $referenceDate = null): RawDecodedCode;`

**`OrderCodeValidator`** (implementa `OrderCodeValidatorInterface`):
- Constructor: `?string $requiredSymbology = null` (default `Symbology::CODE_39->value`; valida contra `Symbology::allFormats()`), `int $yearPrefixDigits = 2`, `int $transitionDays = 30`, `?ClockInterface $clock = null`.
- Busca el primer código con la simbología configurada (`CODE-39`) cuyo prefijo coincida con el año de referencia o, dentro de la ventana de transición, con el año anterior. Si `$referenceDate` es `null`, usa `$this->clock->now()`. Si no existe código válido, lanza `OrderCodeNotFoundException`.

**`ProductCodeFilterInterface`:**
- `public function isProductCode(RawDecodedCode $code): bool;`

**`Gs1ProductCodeFilter`** (implementa `ProductCodeFilterInterface`):
- Para `EAN-13` y `EAN-8`: acepta siempre (son GTINs por definición).
- Para `CODE-128` y `DataMatrix`: acepta solo si `Gs1ElementStringParser::parse()` devuelve resultado no nulo o `isValidGtin()` es verdadero; rechaza etiquetas de envío/tracking y DataMatrix no-GS1 (ej. etiquetas internas tipo `ynpnsltlhqr - 250924`).

**`CodeExtractorInterface`:**
- `public function extract(CapturedImage $image, ?\DateTimeImmutable $referenceDate = null): ExtractionResult;`

**`CodeExtractor`:**
- Constructor: `ImageCropperInterface $cropper`, `BarcodeDecoderInterface $decoder`, `OrderCodeValidatorInterface $orderValidator`, `BoundingBox $orderRegion`, `?ClockInterface $clock = null`, `ProductCodeFilterInterface $productCodeFilter = new Gs1ProductCodeFilter()`, `?array $enabledProductSymbologies = null`.
- `$enabledProductSymbologies` (`list<string>|null`): lista de simbologías de producto activas. Si es `null`, se usan todas (`Symbology::productFormats()`). Se configura en `product_symbologies` de `extraction.json` y se propaga desde `ExtractionFactory`.
- Flujo: recorta `orderRegion` y decodifica con `decoder` restringido a la simbología del pedido (`CODE-39`) y con preprocesado -> `OrderCodeValidatorInterface::findOrderCode()` -> decodifica la imagen completa con `decoder`, restringida a `enabledProductSymbologies` y con preprocesado -> excluye de `productCodes` todo código cuyo `data` coincida con el del pedido y cualquier simbología no habilitada -> delega al `ProductCodeFilterInterface` inyectado el filtrado de `CODE-128` y `DataMatrix` -> aplica `removeSubstringCodes()` -> devuelve `ExtractionResult` con `extractedAt` del `$clock` inyectado.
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
3. **Deduplicación de subcadenas:** Un código cuyo `data` sea subcadena de otro código (ej. un EAN-13 dentro de un Data Matrix GS1) se elimina con `removeSubstringCodes()`.
4. **Simbologías permitidas y prohibidas:** El decoder solo devuelve `DataMatrix`, `EAN` (`EAN-13`/`EAN-8`) y `CODE-128` para productos y `CODE-39` para el pedido. Un intento de decodificar QR, UPC o cualquier otra simbología se rechaza; `productCodes` nunca contiene simbologías prohibidas.
5. **Proximidad DataMatrix-EAN:** En cada producto, el `DataMatrix` y el `EAN` están siempre en la misma caja y próximos entre sí (invariante de dominio, base de la asociación espacial).
6. **Preprocesado adaptativo e invertido:** Un código de pedido o de producto ilegible en la pasada original se recupera con las pasadas paralelas de umbral adaptativo o de inversión con denoise (ej. `sample_004`, `sample_007`, `sample_008`, `sample_009`, `sample_4464`).
7. **Códigos de producto repartidos en distintos cuadrantes:** Se devuelven todos los códigos crudos situados en cualquiera de los 4 cuadrantes, sin interpretarlos.
8. **Regresión sobre las muestras reales:** `tests/Integration/Extraction/DeterministicRegressionTest.php` verifica 8 muestras originales (excluye `sample_008`). Las 25 muestras extraen código de pedido. Los estados esperados se documentan en `tests/fixtures/ground_truth/README.md`.
