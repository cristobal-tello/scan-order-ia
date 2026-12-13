<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

final class ExtractedProduct
{
    /**
     * @param list<RawDecodedCode> $rawCodes
     * @param array<string, scalar> $extraAttributes
     */
    public function __construct(
        public readonly string $sku,
        public readonly ?string $batchOrSerial = null,
        public readonly ?string $manufacturingDate = null,
        public readonly ?string $expirationDate = null,
        public readonly array $rawCodes = [],
        public readonly array $extraAttributes = [],
    ) {
    }
}
