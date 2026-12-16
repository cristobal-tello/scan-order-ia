<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

interface BarcodeDecoderInterface
{
    /**
     * Decodes barcodes in the given image.
     * Implementations may run several passes and must deduplicate by (symbology, data).
     *
     * Allowed: CODE-39 (order code), DataMatrix, EAN-13, EAN-8 and CODE-128
     * (product codes).
     *
     * @param string[]|null $formats Restrict to these allowed symbology names
     *                               (null = all allowed formats).
     * @return list<RawDecodedCode>
     */
    public function decode(
        string $imagePath,
        ?array $formats = null,
        bool $preprocess = false,
    ): array;
}
