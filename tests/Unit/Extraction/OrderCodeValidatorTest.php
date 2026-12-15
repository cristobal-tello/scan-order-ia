<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Unit\Extraction;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Extraction\Exception\OrderCodeNotFoundException;
use ScanOrderIa\Extraction\OrderCodeValidator;
use ScanOrderIa\Extraction\RawDecodedCode;

final class OrderCodeValidatorTest extends TestCase
{
    private OrderCodeValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new OrderCodeValidator(
            requiredSymbology: 'CODE-39',
            yearPrefixDigits: 2,
            transitionDays: 30,
        );
    }

    public function testAcceptsCurrentYearPrefix(): void
    {
        $ref = new \DateTimeImmutable('2026-06-15');
        $codes = [
            new RawDecodedCode('CODE-39', '2612345', 0),
        ];

        $result = $this->validator->findOrderCode($codes, $ref);
        self::assertSame('2612345', $result->data);
        self::assertSame('CODE-39', $result->symbology);
    }

    public function testRejectsPreviousYearPrefixOutsideTransitionWindow(): void
    {
        $ref = new \DateTimeImmutable('2026-06-15');
        $codes = [
            new RawDecodedCode('CODE-39', '2512345', 0),
        ];

        $this->expectException(OrderCodeNotFoundException::class);
        $this->validator->findOrderCode($codes, $ref);
    }

    public function testAcceptsPreviousYearPrefixDuringTransitionWindow(): void
    {
        // Jan 15, 2027 = day 14 (0-based), within 30-day window
        $ref = new \DateTimeImmutable('2027-01-15');
        $codes = [
            new RawDecodedCode('CODE-39', '2612345', 0),
        ];

        $result = $this->validator->findOrderCode($codes, $ref);
        self::assertSame('2612345', $result->data);
    }

    public function testAcceptsCurrentYearPrefixDuringTransitionWindow(): void
    {
        $ref = new \DateTimeImmutable('2027-01-15');
        $codes = [
            new RawDecodedCode('CODE-39', '2712345', 0),
        ];

        $result = $this->validator->findOrderCode($codes, $ref);
        self::assertSame('2712345', $result->data);
    }

    public function testRejectsPreviousYearPrefixAfterTransitionWindow(): void
    {
        // Feb 15, 2027 = day 45 (0-based), outside 30-day window
        $ref = new \DateTimeImmutable('2027-02-15');
        $codes = [
            new RawDecodedCode('CODE-39', '2612345', 0),
        ];

        $this->expectException(OrderCodeNotFoundException::class);
        $this->validator->findOrderCode($codes, $ref);
    }

    public function testRejectsDataMatrixCode(): void
    {
        $ref = new \DateTimeImmutable('2026-06-15');
        $codes = [
            new RawDecodedCode('DataMatrix', '2612345', 0),
        ];

        $this->expectException(OrderCodeNotFoundException::class);
        $this->validator->findOrderCode($codes, $ref);
    }

    public function testRejectsNonCode39Symbology(): void
    {
        $ref = new \DateTimeImmutable('2026-06-15');
        $codes = [
            new RawDecodedCode('CODE-128', '2612345', 0),
            new RawDecodedCode('EAN-13', '2612345678901', 0),
        ];

        $this->expectException(OrderCodeNotFoundException::class);
        $this->validator->findOrderCode($codes, $ref);
    }

    public function testRejectsEmptyCodeList(): void
    {
        $this->expectException(OrderCodeNotFoundException::class);
        $this->validator->findOrderCode([], new \DateTimeImmutable('2026-06-15'));
    }

    public function testSelectsFirstValidCode(): void
    {
        $ref = new \DateTimeImmutable('2026-06-15');
        $codes = [
            new RawDecodedCode('CODE-128', '2600001', 0),
            new RawDecodedCode('CODE-39', '2600042', 0),
            new RawDecodedCode('CODE-39', '2600099', 0),
        ];

        $result = $this->validator->findOrderCode($codes, $ref);
        self::assertSame('2600042', $result->data);
    }
}
