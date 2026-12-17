<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

interface OrderCodeValidatorInterface
{
    public function requiredSymbology(): string;

    /**
     * @param list<RawDecodedCode> $codes
     */
    public function findOrderCode(array $codes, ?\DateTimeImmutable $referenceDate = null): RawDecodedCode;
}
