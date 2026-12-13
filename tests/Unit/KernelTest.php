<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Kernel;

final class KernelTest extends TestCase
{
    public function testVersionIsDefined(): void
    {
        self::assertSame('0.1.0', Kernel::VERSION);
    }
}
