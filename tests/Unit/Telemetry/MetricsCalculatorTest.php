<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Unit\Telemetry;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Telemetry\MetricsCalculator;

final class MetricsCalculatorTest extends TestCase
{
    private MetricsCalculator $metrics;

    protected function setUp(): void
    {
        $this->metrics = new MetricsCalculator();
    }

    public function testDeterministicRateWithVisualRescue(): void
    {
        self::assertSame(75.0, $this->metrics->percentage(3, 4));
        self::assertSame(100.0, $this->metrics->percentage(4, 4));
    }

    public function testRatesAreZeroWithoutCodes(): void
    {
        self::assertSame(0.0, $this->metrics->percentage(0, 0));
        self::assertSame(0.0, $this->metrics->percentage(1, 0));
    }

    public function testProductSuccessRateRoundsToOneDecimal(): void
    {
        self::assertSame(75.0, $this->metrics->percentage(3, 4));
        self::assertSame(33.3, $this->metrics->percentage(1, 3));
        self::assertSame(66.7, $this->metrics->percentage(2, 3));
    }

    public function testRatesAreClampedBetweenZeroAndOneHundred(): void
    {
        self::assertSame(100.0, $this->metrics->percentage(5, 4));
        self::assertSame(0.0, $this->metrics->percentage(-2, 4));
    }

    public function testAverageOfEmptyListIsZero(): void
    {
        self::assertSame(0.0, $this->metrics->average([]));
    }

    public function testAverageRoundsToOneDecimal(): void
    {
        self::assertSame(50.0, $this->metrics->average([0.0, 100.0]));
        self::assertSame(33.3, $this->metrics->average([0.0, 0.0, 100.0]));
    }

    public function testProductAttributeCompleteness(): void
    {
        self::assertSame(0.0, $this->metrics->productAttributeCompleteness(null, null, null));
        self::assertSame(33.3, $this->metrics->productAttributeCompleteness('LOT-1', null, null));
        self::assertSame(66.7, $this->metrics->productAttributeCompleteness('LOT-1', '2026-01-01', null));
        self::assertSame(100.0, $this->metrics->productAttributeCompleteness('LOT-1', '2026-01-01', '2031-01-01'));
    }

    public function testBlankAttributeIsNotCountedAsPresent(): void
    {
        self::assertSame(0.0, $this->metrics->productAttributeCompleteness('   ', '', null));
    }
}
