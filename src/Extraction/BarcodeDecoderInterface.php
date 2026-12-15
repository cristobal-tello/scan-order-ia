<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

interface BarcodeDecoderInterface
{
    /**
     * Decodes all 1D barcodes and/or 2D Data Matrix codes in the given image.
     * Implementations may run several passes and must deduplicate by (symbology, data).
     *
     * @return list<RawDecodedCode>
     */
    public function decode(string $imagePath): array;
}
