<?php

declare(strict_types=1);

namespace ScanOrderIa\Validation;

use ScanOrderIa\Extraction\ExtractedProduct;

final class ValidationReport
{
    public readonly ValidationStatus $status;
    public readonly bool $isValid;

    /**
     * @param list<ExtractedProduct> $extractedProducts
     * @param list<ValidationDiscrepancy> $discrepancies
     */
    public function __construct(
        public readonly string $orderNumber,
        public readonly array $extractedProducts,
        public readonly array $discrepancies,
        public readonly \DateTimeImmutable $validatedAt,
        public readonly int $expectedUnits = 0,
        public readonly int $matchedUnits = 0,
        public readonly ?ExpectedOrder $expectedOrder = null,
    ) {
        $this->status = $discrepancies === [] ? ValidationStatus::VALID : ValidationStatus::INVALID;
        $this->isValid = $this->status === ValidationStatus::VALID;
    }
}
