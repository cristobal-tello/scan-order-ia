<?php

declare(strict_types=1);

namespace ScanOrderIa\Validation;

final class ValidationDiscrepancy
{
    /**
     * @param array<string, scalar|null> $context
     */
    public function __construct(
        public readonly DiscrepancyType $type,
        public readonly ?string $sku,
        public readonly string $message,
        public readonly array $context = [],
    ) {
    }
}
