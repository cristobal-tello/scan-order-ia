<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

final class RawDecodedCode
{
    /**
     * @param array<string, array{x: int, y: int}>|null $position Four corners: topLeft, topRight, bottomRight, bottomLeft.
     */
    public function __construct(
        public readonly string $symbology,
        public readonly string $data,
        public readonly ?array $position = null,
    ) {
    }
}
