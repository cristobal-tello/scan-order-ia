<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

interface BarcodeDecoderInterface
{
    /**
     * Decodes barcodes in the given image.
     * Implementations may run several passes and must deduplicate by (symbology, data).
     *
     * @param string[]|null $formats Restrict to these symbology names (must be
     *                               valid Symbology values). null = all allowed.
     * @return list<RawDecodedCode>
     */
    public function decode(
        string $imagePath,
        ?array $formats = null,
        bool $preprocess = false,
    ): array;
}
