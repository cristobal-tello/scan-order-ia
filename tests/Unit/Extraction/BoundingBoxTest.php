<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Unit\Extraction;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Extraction\BoundingBox;

final class BoundingBoxTest extends TestCase
{
    public function testValidBoundingBox(): void
    {
        $box = new BoundingBox(0.40, 0.0, 0.60, 0.50);
        self::assertSame(0.40, $box->x);
        self::assertSame(0.0, $box->y);
        self::assertSame(0.60, $box->width);
        self::assertSame(0.50, $box->height);
    }

    public function testRejectsNegativeX(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new BoundingBox(-0.1, 0.0, 0.5, 0.5);
    }

    public function testRejectsOverflowingRegion(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new BoundingBox(0.6, 0.0, 0.5, 0.5); // x + width = 1.1
    }
}
