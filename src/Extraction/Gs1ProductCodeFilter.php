<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

/**
 * Accepts all product symbologies except CODE-128 codes that lack
 * a valid GTIN or parseable GS1 element string (e.g. shipping labels).
 */
final class Gs1ProductCodeFilter implements ProductCodeFilterInterface
{
    public function isProductCode(RawDecodedCode $code): bool
    {
        if ($code->symbology !== Symbology::CODE_128->value) {
            return true;
        }

        $data = trim($code->data);

        if (Gs1ElementStringParser::parse($data) !== null) {
            return true;
        }

        return Gs1ElementStringParser::isValidGtin($data);
    }
}
