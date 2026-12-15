# Especificación 002c: Parser GS1 Determinista (Modo Offline)

- **Estado:** Implementado / Verificado con tests unitarios (Fase 4).
- **Fase:** 2
- **Módulo:** `ScanOrderIa\Extraction`
- **Depende de:** Spec 002 (DTOs `RawDecodedCode` y `ExtractedProduct`, contrato `SemanticParserInterface`)
- **Sustituye en modo offline a:** `NullSemanticParser`
- **Relacionada con:** Spec 002a (`GeminiSemanticParser`), Spec 002b (`ExtractionFactory`)

## 1. Objetivo
Aprovechar los códigos que `zbarimg` (1D/QR) y `dmtxread` (Data Matrix) decodifican en modo offline para extraer productos GS1
sin ninguna llamada de red. El parser interpreta los element strings GS1 (`(01)`, `(10)`,
`(11)`, `(17)`, `(21)`) y los convierte en `ExtractedProduct`, de forma que la suite E2E y las
ejecuciones sin API key sigan obteniendo SKU, lote y fechas reales.

## 2. Requisitos Funcionales

1. **Interpretación de element strings GS1 (`Gs1ElementStringParser`):**
   - Acepta formato entre paréntesis: `(01)00730822254878(11)260606(17)330531(10)C4101956`.
   - Acepta formato concatenado con separador GS (`\x1D`) para AIs de longitud variable
     (`10`, `21`).
   - Acepta prefijos de identificador de simbología (`]d2`, `]Q3`, `]C1`, `]e0`, `]J1`) y los
     elimina antes de interpretar.
   - AIs de longitud fija reconocidos: `01`, `02`, `11`, `12`, `13`, `15`, `16`, `17`, `20`.
   - AIs de longitud variable reconocidos: `10`, `21`.
   - Solo se mapean a dominio `01` (GTIN), `10` (lote), `11` (fabricación), `17` (caducidad) y
     `21` (serie). El resto se ignora sin abortar el parseo.
   - Devuelve `null` si la cadena no contiene ningún campo GS1 reconocido.

2. **Normalización:**
   - GTIN: se eliminan espacios laterales; debe ser numérico, tener una longitud GTIN estándar
     (`8`, `12`, `13` o `14`) y superar la validación del dígito de control GS1 (módulo 10,
     calculado tras rellenar a 14 dígitos). Se rellena con ceros a la izquierda hasta GTIN-14.
     Un GTIN no numérico, de longitud no válida o con dígito de control incorrecto se descarta
     (`gtin = null`) sin invalidar el resto de campos.
   - Fechas `YYMMDD`: se convierten a `YYYY-MM-DD` con siglo 2000–2099. El día `00` se
     normaliza a `01`. Meses o días imposibles (`checkdate`) se descartan (`null`).
   - Lote y serie se conservan tal cual, aplicando `trim`. `batchOrSerial` usa el lote `(10)` y,
     si no existe, la serie `(21)`.

3. **Agrupación por producto (`Gs1DeterministicParser`):**
   - Los códigos con GTIN se agrupan por producto físico: mismo GTIN **y** mismo lote/serie.
   - Dos element strings con el mismo GTIN pero lote o serie distinto generan dos
     `ExtractedProduct` (dos cajas del mismo SKU, cada una con su lote). Así el validador cuenta
     correctamente las unidades.
   - Dos códigos con el mismo GTIN, lote y serie (p. ej. el mismo Data Matrix leído dos veces) se fusionan
     en un producto y se acumulan sus `rawCodes`.
   - Un código con solo GTIN (sin lote ni serie) se asocia al primer producto compatible del
     mismo GTIN para no duplicar la caja; si hay varios lotes distintos, la asociación es ambigua
     y se documenta como limitación.
   - Un código plano EAN/UPC (sin AIs) cuyo valor, rellenado a 14 dígitos, coincide con un GTIN
     ya detectado y tiene dígito de control válido se asocia a ese producto en lugar de crear uno
     nuevo. La búsqueda se repite en una segunda pasada para códigos que aparezcan antes que su
     GTIN.
   - Los códigos sin GTIN y no asociables generan un producto cuyo `sku` es el `data` crudo,
     conservando lote, fechas y serie si el parser GS1 los reconoció.
   - Lista de códigos vacía ⇒ devuelve `[]`.

4. **Contrato con el orquestador:**
   - `Gs1DeterministicParser implements SemanticParserInterface` y `isAiBacked()` devuelve
     `false`.
   - `ExtractionFactory` lo instancia cuando `ai.enabled: false`.
   - `CodeExtractor` lo usa incluso con `fallback_only: true` y códigos presentes; si devuelve
     `[]`, recurre al SKU crudo. `aiInvoked` permanece en `false`.
   - No accede a la imagen ni a la red: el segundo argumento de `parseProducts` se ignora.

## 3. Contrato Técnico

```php
final class Gs1ParsedData
{
    public function __construct(
        public readonly ?string $gtin,
        public readonly ?string $batch,
        public readonly ?string $manufacturingDate,
        public readonly ?string $expirationDate,
        public readonly ?string $serialNumber,
    ) {}
}

final class Gs1ElementStringParser
{
    public static function parse(string $data): ?Gs1ParsedData;
}

final class Gs1DeterministicParser implements SemanticParserInterface
{
    /** @param list<RawDecodedCode> $rawCodes
     *  @return list<ExtractedProduct> */
    public function parseProducts(array $rawCodes, string $imagePath): array;

    public function isAiBacked(): bool; // false
}
```

## 4. Casos Borde
- Cadena vacía, texto libre, URL o EAN-13 plano sin AIs ⇒ `null` / producto con SKU crudo.
- GTIN entre paréntesis con espacios alrededor ⇒ se recorta antes de validar.
- GTIN con dígito de control incorrecto (p. ej. `(01)00888290919889`) ⇒ `gtin = null`, resto de
  campos conservados.
- Fechas con mes `13` o día `32` ⇒ campo `null`, sin lanzar excepción.
- Varios códigos del mismo producto separados en la imagen ⇒ un solo `ExtractedProduct` con
  todos los `rawCodes`.
- Dos cajas del mismo GTIN con lotes distintos ⇒ dos `ExtractedProduct` con el mismo SKU y lote
  propio.
- Código de pedido `CODE-39`: lo excluye `CodeExtractor` antes de llamar al parser.

## 5. Criterios de Aceptación
1. `Gs1ElementStringParserTest` cubre formato entre paréntesis, concatenado, separador GS,
   prefijos de simbología, `trim`, GTIN inválido (longitud y dígito de control), fecha inválida
   y día `00`.
2. `Gs1DeterministicParserTest` cubre un Data Matrix GS1 completo, agrupación por GTIN+lote, duplicados
   exactos, código parcial de solo GTIN, series distintas, asociación de EAN plano, códigos sin
   GTIN y lista vacía.
3. `CodeExtractorTest` verifica que el parser determinista se usa con `fallback_only: true` y que
   `aiInvoked` es `false`; con parser de IA, `fallback_only: true` no invoca al modelo.
4. La suite offline de las 6 muestras sigue pasando sin red.
