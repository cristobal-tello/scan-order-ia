<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

final class BoundingBox
{
    public function __construct(
        public readonly float $x,
        public readonly float $y,
        public readonly float $width,
        public readonly float $height,
    ) {
        if ($x < 0.0 || $x > 1.0 || $y < 0.0 || $y > 1.0) {
            throw new \InvalidArgumentException('BoundingBox x and y must be in range [0.0, 1.0].');
        }
        if ($width <= 0.0 || $height <= 0.0 || ($x + $width) > 1.001 || ($y + $height) > 1.001) {
            throw new \InvalidArgumentException('BoundingBox width/height must be positive and not exceed image bounds.');
        }
    }
}
