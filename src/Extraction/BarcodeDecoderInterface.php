<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

interface BarcodeDecoderInterface
{
    /**
     * Decodes all barcodes/QR codes in the given image.
     * Executes a full-image pass plus horizontal band passes, deduplicating by (symbology, data).
     *
     * @return list<RawDecodedCode>
     */
    public function decode(string $imagePath): array;
}
