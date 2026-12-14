<?php

declare(strict_types=1);

namespace ScanOrderIa\Validation;

use ScanOrderIa\Extraction\ExtractionResult;

interface OrderValidatorInterface
{
    public function validate(ExtractionResult $extractionResult, ?\DateTimeImmutable $referenceDate = null): ValidationReport;
}
