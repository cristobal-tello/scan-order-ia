<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

/**
 * Accepts EAN symbologies unconditionally. For CODE-128 and DataMatrix,
 * requires a parseable GS1 element string or a valid GTIN — this filters
 * out shipping labels, tracking codes, and other non-product barcodes.
 */
final class Gs1ProductCodeFilter implements ProductCodeFilterInterface
{
    public function isProductCode(RawDecodedCode $code): bool
    {
        return match ($code->symbology) {
            Symbology::EAN_13->value, Symbology::EAN_8->value => true,
            Symbology::CODE_128->value, Symbology::DATAMATRIX->value => $this->isGs1OrGtin($code),
            default => false,
        };
    }

    private function isGs1OrGtin(RawDecodedCode $code): bool
    {
        $data = trim($code->data);

        if (Gs1ElementStringParser::parse($data) !== null) {
            return true;
        }

        return Gs1ElementStringParser::isValidGtin($data);
    }
}
