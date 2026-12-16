<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

final class Gs1ParsedData
{
    public function __construct(
        public readonly ?string $gtin,
        public readonly ?string $batch,
        public readonly ?string $manufacturingDate,
        public readonly ?string $expirationDate,
        public readonly ?string $serialNumber,
        public readonly ?string $packagingDate = null,
        public readonly ?string $bestBeforeDate = null,
    ) {
    }
}
