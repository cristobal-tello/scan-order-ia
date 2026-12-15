<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Unit\Validation;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Validation\SkuNormalizer;

final class SkuNormalizerTest extends TestCase
{
    public function testNormalizesEan13ToGtin14(): void
    {
        self::assertSame('00730822254878', SkuNormalizer::normalize('0730822254878'));
    }

    public function testNormalizesUpcAToGtin14(): void
    {
        self::assertSame('00012345678905', SkuNormalizer::normalize('012345678905'));
    }

    public function testNormalizesGtin8ToGtin14(): void
    {
        self::assertSame('00000012345678', SkuNormalizer::normalize('12345678'));
    }

    public function testKeepsGtin14(): void
    {
        self::assertSame('00730822254878', SkuNormalizer::normalize('00730822254878'));
    }

    public function testNormalizesCaseAndWhitespaceForAlphanumericSku(): void
    {
        self::assertSame('SKU-1001', SkuNormalizer::normalize(' sku-1001 '));
    }

    public function testDoesNotPadNumericValuesWithOtherLengths(): void
    {
        self::assertSame('123456789', SkuNormalizer::normalize('123456789'));
        self::assertSame('123456789012345', SkuNormalizer::normalize('123456789012345'));
    }

    public function testReturnsEmptyStringForWhitespace(): void
    {
        self::assertSame('', SkuNormalizer::normalize('   '));
    }
}
