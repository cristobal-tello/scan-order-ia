<?php

declare(strict_types=1);

namespace ScanOrderIa\Validation;

final class ExpectedOrderLine
{
    public function __construct(
        public readonly string $sku,
        public readonly int $quantity,
        public readonly ?string $expectedBatch = null,
    ) {
    }
}
