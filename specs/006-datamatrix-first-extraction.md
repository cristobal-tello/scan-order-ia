# Especificación 006: Extracción DataMatrix-First con Búsqueda Complementaria por ROI

- **Estado:** Parcialmente implementado — ver sección 6
- **Fase:** 6
- **Módulo:** `ScanOrderIa\Extraction`
- **Depende de:** Spec 002 (extracción base con coordenadas), Spec 003 (validación)

## 1. Objetivo

Identificar automáticamente los productos presentes en una imagen mediante la lectura de códigos Data Matrix y códigos de barras lineales, **sin utilizar OCR**. Sustituir la estrategia actual de «decodificar todo y emparejar por SKU» por un pipeline **DataMatrix-first** que:

1. Localice todos los Data Matrix de la imagen como punto de partida.
2. Interprete su contenido GS1.
3. Evalúe la completitud de cada producto según campos obligatorios configurables.
4. Busque códigos de barras complementarios en una región de interés (ROI) alrededor de cada Data Matrix incompleto.
5. Integre la información sin sobrescribir campos válidos y detectando conflictos.
6. Asigne un estado final a cada producto: `COMPLETE`, `PARTIAL`, `AMBIGUOUS`, `CONFLICT` o `UNREADABLE`.

## 2. Requisitos Funcionales

### 2.1. Fase 1 — Detección de Data Matrix

- El sistema localizará todos los Data Matrix presentes en la imagen, conservando para cada uno:
  - Contenido RAW (string decodificado).
  - Coordenadas de las 4 esquinas (`topLeft`, `topRight`, `bottomRight`, `bottomLeft`), disponibles desde la Spec 002.
  - Dimensiones derivadas (ancho, alto en píxeles).
  - Orientación (ángulo en grados, calculable a partir de las esquinas).
- Cada Data Matrix se procesará individualmente como punto de partida para la identificación del producto asociado.

### 2.2. Fase 2 — Interpretación de los datos GS1

- Se interpretará el contenido RAW mediante los identificadores de aplicación GS1 (AI):
  - **AI (01):** GTIN.
  - **AI (10):** número de lote.
  - **AI (11):** fecha de fabricación.
  - **AI (13):** fecha de envasado.
  - **AI (15):** fecha de consumo preferente.
  - **AI (17):** fecha de caducidad.
  - **AI (21):** número de serie.
- La presencia de AI (01) indica que el código contiene un GTIN, pero no garantiza la existencia del resto de campos.
- El parser `Gs1ElementStringParser` (Spec 002) ya soporta todos estos AIs.

### 2.3. Fase 3 — Evaluación de completitud

- El sistema comprobará si todos los **campos obligatorios**, definidos mediante configuración (`config/extraction.json`), están presentes y son válidos.
- Configuración de campos obligatorios (ejemplo):
  ```json
  {
    "required_fields": ["gtin", "batch", "expiration_date"],
    "optional_fields": ["manufacturing_date", "packaging_date", "best_before_date", "serial_number"]
  }
  ```
- Si el Data Matrix contiene toda la información requerida, se marca como `COMPLETE` y **no es necesario realizar lecturas adicionales**.
- En caso contrario, se activa el procedimiento de búsqueda complementaria (Fase 4).

### 2.4. Fase 4 — Búsqueda complementaria de códigos de barras por ROI

- Se establecerá una **región de interés (ROI)** alrededor del Data Matrix, priorizando los límites físicos del embalaje al que pertenece.
- La ROI inicial se calcula como un rectángulo expandido a partir del bounding-box del Data Matrix (factor configurable, ej. `roi_expansion_factor: 3.0`).
- Dentro de la ROI se buscarán códigos de barras lineales compatibles (`EAN-13`, `EAN-8`, `CODE-128`), **ampliando progresivamente el área de búsqueda** si no se encuentran candidatos en la ROI inicial.
- Los códigos candidatos se evaluarán teniendo en cuenta:
  1. **Pertenencia al mismo embalaje:** el código cae dentro de la ROI del Data Matrix.
  2. **Distancia** respecto al Data Matrix (centro a centro, en píxeles).
  3. **Orientación relativa:** los códigos en la misma caja suelen compartir orientación.
  4. **Tipo de simbología:** se priorizan EAN-13/EAN-8 para GTIN, CODE-128 para datos complementarios.
  5. **Validez del contenido:** GTIN con dígito de control válido.
  6. **Capacidad de proporcionar los campos faltantes.**

> **Nota sobre coordenadas:** las posiciones de los códigos (`RawDecodedCode::$position`) usan píxeles absolutos de la imagen, mientras que `BoundingBox` usa coordenadas normalizadas `[0, 1]`. El ROI Calculator deberá trabajar directamente con las coordenadas en píxeles de `position`, no con `BoundingBox`.

### 2.5. Fase 5 — Integración de la información

- Se combinarán los datos del Data Matrix con los datos complementarios obtenidos de los códigos de barras asociados.
- **Los campos existentes y válidos no serán sobrescritos automáticamente.** Si se detectan valores contradictorios o asociaciones ambiguas, el registro quedará pendiente de revisión (estado `CONFLICT` o `AMBIGUOUS`).
- Se conservará la **procedencia** de cada campo, diferenciando:
  - Datos obtenidos del Data Matrix (`source: 'datamatrix'`).
  - Datos obtenidos de un código de barras complementario (`source: 'barcode'`).

### 2.6. Fase 6 — Normalización y validación

- Todos los GTIN se almacenarán como cadenas de 14 dígitos, añadiendo ceros a la izquierda cuando corresponda y verificando su dígito de control. (Ya implementado en `Gs1ElementStringParser::isValidGtin()` y `SkuNormalizer`.)
- En ningún caso se inventarán datos ni se utilizará OCR para completar la información.

### 2.7. Fase 7 — Resultado por producto

- El sistema asignará uno de los siguientes estados a cada producto:

| Estado | Significado |
|---|---|
| `COMPLETE` | Todos los campos obligatorios están disponibles y son válidos. |
| `PARTIAL` | Existen campos obligatorios pendientes tras la búsqueda complementaria. |
| `AMBIGUOUS` | Varios códigos candidatos sin asociación fiable (ej. dos EAN-13 equidistantes a un Data Matrix). |
| `CONFLICT` | Valores contradictorios entre el Data Matrix y un código complementario (ej. dos GTIN distintos). |
| `UNREADABLE` | No ha sido posible decodificar el Data Matrix. |

## 3. Contrato Técnico (Interfaces, Config y DTOs)

### 3.1. Configuración (`config/extraction.json` — ampliación)

```json
{
  "order_region": { "x": 0.40, "y": 0.0, "width": 0.60, "height": 0.50 },
  "order_barcode": { "symbology": "CODE-39", "year_prefix_digits": 2, "transition_days_into_new_year": 30 },
  "product_symbologies": { "DataMatrix": true, "EAN-13": true, "EAN-8": true, "CODE-128": false },
  "decoder": { "timeout_seconds": 30 },
  "product_extraction": {
    "required_fields": ["gtin", "batch", "expiration_date"],
    "optional_fields": ["manufacturing_date", "packaging_date", "best_before_date", "serial_number"],
    "roi_expansion_factor": 3.0,
    "roi_max_expansion_factor": 6.0,
    "roi_expansion_steps": 2,
    "max_candidate_distance_px": 500,
    "orientation_tolerance_degrees": 15
  }
}
```

### 3.2. Contratos PHP (namespace `ScanOrderIa\Extraction`)

**`ProductCompletionStatus`** (Enum string):
- `case COMPLETE = 'complete';`
- `case PARTIAL = 'partial';`
- `case AMBIGUOUS = 'ambiguous';`
- `case CONFLICT = 'conflict';`
- `case UNREADABLE = 'unreadable';`

**`FieldSource`** (Enum string):
- `case DATAMATRIX = 'datamatrix';`
- `case BARCODE = 'barcode';`

**`FieldProvenance`** (DTO `final class` con propiedades `readonly`):
- `public string $fieldName`
- `public FieldSource $source`
- `public string $sourceSymbology` (ej. `'DataMatrix'`, `'EAN-13'`, `'CODE-128'`)
- `public string $rawValue` (valor bruto antes de normalización)

**`IdentifiedProduct`** (DTO `final class` con propiedades `readonly`):
- `public ?string $gtin` (GTIN-14 normalizado)
- `public ?string $batch`
- `public ?string $manufacturingDate` (AI 11)
- `public ?string $packagingDate` (AI 13)
- `public ?string $bestBeforeDate` (AI 15)
- `public ?string $expirationDate` (AI 17)
- `public ?string $serialNumber` (AI 21)
- `public ProductCompletionStatus $status`
- `public array $provenance` (`list<FieldProvenance>`)
- `public RawDecodedCode $anchorDataMatrix` (el Data Matrix origen)
- `public array $associatedCodes` (`list<RawDecodedCode>`)
- `public array $missingFields` (`list<string>`) — campos obligatorios no encontrados
- `public array $conflicts` (`list<array{field: string, datamatrix_value: ?string, barcode_value: ?string}>`)

**`RoiCalculator`** (servicio):
- `calculateRoi(RawDecodedCode $anchor, int $imageWidth, int $imageHeight, float $expansionFactor): array` (devuelve rectángulo en píxeles `['x' => int, 'y' => int, 'width' => int, 'height' => int]`, no `BoundingBox` que usa coordenadas normalizadas)
- `expandRoi(array $roi, float $newFactor, int $imageWidth, int $imageHeight): array`

**`BarcodeProximityMatcher`** (servicio):
- `findCandidates(RawDecodedCode $anchor, list<RawDecodedCode> $allCodes, array $roi, float $orientationTolerance): list<RawDecodedCode>`
- `scoreCandidate(RawDecodedCode $anchor, RawDecodedCode $candidate): float` (0.0 = peor, 1.0 = mejor)

**`DataMatrixFirstExtractor`** (implementación de `CodeExtractorInterface` — complementa `CodeExtractor`):
- `extract(CapturedImage $image, ?\DateTimeImmutable $referenceDate = null): ExtractionResult`
- Flujo interno:
  1. Decodifica la región de pedido (igual que `CodeExtractor`).
  2. Decodifica la imagen completa (todos los formatos).
  3. Separa Data Matrix de códigos lineales.
  4. Para cada Data Matrix: interpreta GS1 → evalúa completitud → si incompleto, busca complementarios por ROI → integra → asigna estado.
  5. Devuelve `ExtractionResult` con `productCodes` y `IdentifiedProduct`s.

### 3.3. Ampliación de `ExtractionResult`

- `public array $identifiedProducts` (`list<IdentifiedProduct>`) — productos con estado, procedencia y completitud. Se añade como campo opcional (`= []`) para mantener compatibilidad con el pipeline actual.

## 4. Manejo de Errores y Casos Borde

### 4.1. Decisiones de interpretación

1. **Data Matrix sin ningún AI reconocido:** se marca como `UNREADABLE` y se conserva el RAW para auditoría.
2. **Data Matrix completo (tiene GTIN + todos los campos obligatorios):** se marca como `COMPLETE` sin buscar complementarios. Los códigos lineales del mismo embalaje se ignoran.
3. **Múltiples EAN equidistantes a un Data Matrix:** se marca como `AMBIGUOUS`. No se elige ninguno automáticamente.
4. **GTIN del Data Matrix contradice GTIN del EAN:** se marca como `CONFLICT` con detalle de ambos valores.
5. **Data Matrix sin GTIN y un solo EAN en la ROI:** se asocia el GTIN del EAN al producto. Estado `COMPLETE` si se cubren todos los obligatorios, `PARTIAL` si no.
6. **Data Matrix sin GTIN y ningún EAN en la ROI:** se amplía la ROI progresivamente (`roi_expansion_steps`). Si tras el máximo de expansiones no se encuentra, estado `PARTIAL` con `gtin` en `missingFields`.
7. **Código del order number dentro de una ROI de producto:** se excluye siempre del matching de productos (ya se hace en Spec 002).
8. **Códigos de etiqueta de envío (CODE-128 tipo tracking):** si un CODE-128 no es un GTIN válido ni aporta campos faltantes, se descarta como candidato.

## 5. Criterios de Aceptación

1. **Data Matrix completo:** Dado un Data Matrix con `(01)(10)(17)`, el sistema lo marca como `COMPLETE` sin buscar complementarios.
2. **Data Matrix incompleto + EAN asociado:** Dado un Data Matrix con `(17)(10)` sin `(01)` y un EAN-13 en la misma ROI, el sistema asocia el GTIN del EAN y marca el producto como `COMPLETE`.
3. **Ambigüedad:** Dado un Data Matrix sin `(01)` y dos EAN-13 equidistantes, el sistema marca el producto como `AMBIGUOUS` y no asigna GTIN.
4. **Conflicto:** Dado un Data Matrix con `(01)00111222333444` y un EAN-13 `0055566677788` en la misma ROI, el sistema marca el producto como `CONFLICT` con detalle de ambos GTIN.
5. **Búsqueda progresiva:** Un EAN fuera de la ROI inicial pero dentro de la ROI expandida se asocia correctamente.
6. **Procedencia:** El `IdentifiedProduct` resultante indica `source: 'datamatrix'` para lote/caducidad y `source: 'barcode'` para GTIN cuando este vino del EAN.
7. **Compatibilidad:** El pipeline actual (Spec 002) sigue funcionando sin cambios. `DataMatrixFirstExtractor` es una implementación alternativa de `CodeExtractorInterface`.
8. **Campos configurables:** Cambiar `required_fields` en config altera qué productos son `COMPLETE` vs `PARTIAL`.
9. **Sample 007:** Las dos cajas se identifican como `COMPLETE` con GTIN del EAN-13, lote y caducidad del Data Matrix, con procedencia correcta.
10. **Sin OCR:** En ningún caso se usa reconocimiento óptico de caracteres.

## 6. Estado de Implementación

> **Actualizado 2026-12-16.** La idea central de esta spec (emparejamiento espacial DataMatrix–EAN) se implementó directamente en `Gs1DeterministicParser` (Spec 003) como parte de la fase 3, sin los contratos formales aquí descritos. A continuación se detalla qué partes están implementadas y cuáles quedan pendientes.

### 6.1. Implementado (en `Gs1DeterministicParser`)

| Concepto de la spec | Implementación real |
|---|---|
| Detección de DataMatrix y parseo GS1 (fases 1-2) | `Gs1ElementStringParser` parsea todos los AI descritos; `Gs1DeterministicParser::parseProducts()` separa DataMatrix GS1 de EAN planos |
| Promoción de GTIN independientes (EAN planos) | Los EAN-13 sin envoltorio GS1 se promueven a entradas `gs1Entry` con GTIN normalizado |
| Emparejamiento espacial DataMatrix sin GTIN ↔ EAN más cercano (fase 4 simplificada) | `findClosestUnpairedGtinEntry()` calcula distancia euclidiana entre centros de polígono (píxeles) y elige el GTIN no emparejado más cercano. Fallback a orden de aparición si faltan datos de posición |
| Separación física de cajas idénticas | `arePhysicallySeparate()` / `findMergeIndex()` impide que dos cajas con mismo GTIN+lote+serial colapsen en un producto |
| Normalización GTIN-14 y validación (fase 6) | `Gs1ElementStringParser::isValidGtin()` y `SkuNormalizer` |
| Sin OCR | Correcto, no se usa OCR |

### 6.2. No implementado (pendiente)

| Concepto de la spec | Notas |
|---|---|
| Estados `ProductCompletionStatus` (`COMPLETE`, `PARTIAL`, `AMBIGUOUS`, `CONFLICT`, `UNREADABLE`) | No existen; los productos se devuelven como `ExtractedProduct` sin estado de completitud |
| Evaluación de completitud configurable (fase 3) | No hay `required_fields` / `optional_fields` en config |
| Bloque `product_extraction` en `config/extraction.json` | No existe; la configuración actual solo tiene `order_region`, `order_barcode` y `decoder` |
| ROI con expansión progresiva (fase 4 completa) | No hay `RoiCalculator`; la proximidad se resuelve globalmente por distancia euclidiana mínima, no por recorte de ROI |
| Orientación relativa y scoring de candidatos | No hay `BarcodeProximityMatcher` ni `scoreCandidate`; solo distancia centro-a-centro |
| Detección de conflictos y ambigüedades (fase 5) | No se detectan; si un DataMatrix tiene GTIN y el EAN más cercano tiene otro, no se marca como `CONFLICT` |
| Procedencia de campos (`FieldProvenance`, `FieldSource`) | No se rastrea el origen de cada campo |
| `IdentifiedProduct`, `DataMatrixFirstExtractor`, `ExtractionResult::$identifiedProducts` | No existen; el pipeline usa `ExtractedProduct` y `ExtractionResult` sin estos campos |
