<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

final class ExtractionResult
{
    /**
     * @param list<RawDecodedCode> $productCodes Raw decoded product codes (order code excluded).
     */
    public function __construct(
        public readonly string $orderNumber,
        public readonly RawDecodedCode $rawOrderCode,
        public readonly array $productCodes,
        public readonly \DateTimeImmutable $extractedAt,
    ) {
    }
}
