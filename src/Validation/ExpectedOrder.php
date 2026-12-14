<?php

declare(strict_types=1);

namespace ScanOrderIa\Validation;

final class ExpectedOrder
{
    /**
     * @param list<ExpectedOrderLine> $lines
     */
    public function __construct(
        public readonly string $orderNumber,
        public readonly array $lines,
    ) {
    }
}
