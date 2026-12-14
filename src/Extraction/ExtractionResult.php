<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

final class ExtractionResult
{
    /**
     * @param list<ExtractedProduct> $products
     */
    public function __construct(
        public readonly string $orderNumber,
        public readonly RawDecodedCode $rawOrderCode,
        public readonly array $products,
        public readonly \DateTimeImmutable $extractedAt,
        public readonly bool $aiInvoked = false,
    ) {
    }
}
