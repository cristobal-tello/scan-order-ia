<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

final class RawDecodedCode
{
    public function __construct(
        public readonly string $symbology,
        public readonly string $data,
        public readonly int $centerY = 0,
    ) {
    }
}
