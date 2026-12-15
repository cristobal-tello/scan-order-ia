<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Unit\Extraction;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Extraction\Gs1ElementStringParser;

final class Gs1ElementStringParserTest extends TestCase
{
    public function testParenthesizedFullGS1String(): void
    {
        $result = Gs1ElementStringParser::parse('(01)00730822254878(11)260606(17)330531(10)C4101956');

        self::assertNotNull($result);
        self::assertSame('00730822254878', $result->gtin);
        self::assertSame('C4101956', $result->batch);
        self::assertSame('2026-06-06', $result->manufacturingDate);
        self::assertSame('2033-05-31', $result->expirationDate);
        self::assertNull($result->serialNumber);
    }

    public function testParenthesizedWithSerial(): void
    {
        $result = Gs1ElementStringParser::parse('(01)00730822254878(10)C4101956(21)SN12345');

        self::assertNotNull($result);
        self::assertSame('00730822254878', $result->gtin);
        self::assertSame('C4101956', $result->batch);
        self::assertSame('SN12345', $result->serialNumber);
    }

    public function testRawConcatenatedFormat(): void
    {
        // AI 01 (14 fixed) + AI 17 (6 fixed) + AI 10 (variable to end)
        $result = Gs1ElementStringParser::parse('0100730822254878172605311041019561');

        self::assertNotNull($result);
        self::assertSame('00730822254878', $result->gtin);
        self::assertSame('41019561', $result->batch);
        self::assertSame('2026-05-31', $result->expirationDate);
    }

    public function testRawFormatWithFnc1Separator(): void
    {
        // AI 01 + AI 17 + AI 10 (terminated by GS \x1D) + AI 21
        $data = "010073082225487817260531" . "10C4101956" . "\x1D" . "21SN999";
        $result = Gs1ElementStringParser::parse($data);

        self::assertNotNull($result);
        self::assertSame('00730822254878', $result->gtin);
        self::assertSame('2026-05-31', $result->expirationDate);
        self::assertSame('C4101956', $result->batch);
        self::assertSame('SN999', $result->serialNumber);
    }

    public function testSymbologyIdentifierPrefixStripped(): void
    {
        $result = Gs1ElementStringParser::parse(']d20100730822254878172605311041019561');

        self::assertNotNull($result);
        self::assertSame('00730822254878', $result->gtin);
        self::assertSame('2026-05-31', $result->expirationDate);
    }

    public function testSymbologyPrefixQ3(): void
    {
        $result = Gs1ElementStringParser::parse(']Q30100730822254878172605311041019561');

        self::assertNotNull($result);
        self::assertSame('00730822254878', $result->gtin);
    }

    public function testDateNormalizationCentury20xx(): void
    {
        $result = Gs1ElementStringParser::parse('(01)00000000000001(11)260606(17)490101');

        self::assertNotNull($result);
        self::assertSame('2026-06-06', $result->manufacturingDate);
        self::assertSame('2049-01-01', $result->expirationDate);
    }

    public function testDateNormalizationUses2000Century(): void
    {
        $result = Gs1ElementStringParser::parse('(01)00000000000001(17)990101');

        self::assertNotNull($result);
        self::assertSame('2099-01-01', $result->expirationDate);
    }

    public function testDateWithDayZero(): void
    {
        // GS1 allows YYMM00 meaning "unknown day"
        $result = Gs1ElementStringParser::parse('(01)00000000000001(17)260500');

        self::assertNotNull($result);
        self::assertSame('2026-05-01', $result->expirationDate);
    }

    public function testOnlyGtinPresent(): void
    {
        $result = Gs1ElementStringParser::parse('(01)00888290919888');

        self::assertNotNull($result);
        self::assertSame('00888290919888', $result->gtin);
        self::assertNull($result->batch);
        self::assertNull($result->manufacturingDate);
        self::assertNull($result->expirationDate);
        self::assertNull($result->serialNumber);
    }

    public function testOnlyBatchAndExpiration(): void
    {
        $result = Gs1ElementStringParser::parse('(17)310701(10)V00KRSG043');

        self::assertNotNull($result);
        self::assertNull($result->gtin);
        self::assertSame('2031-07-01', $result->expirationDate);
        self::assertSame('V00KRSG043', $result->batch);
    }

    public function testPlainEan13ReturnsNull(): void
    {
        $result = Gs1ElementStringParser::parse('0730822254878');

        self::assertNull($result);
    }

    public function testPlainTextReturnsNull(): void
    {
        $result = Gs1ElementStringParser::parse('ACUVUE-OASYS-MULTIFOCAL-5.00-MID');

        self::assertNull($result);
    }

    public function testEmptyStringReturnsNull(): void
    {
        $result = Gs1ElementStringParser::parse('');

        self::assertNull($result);
    }

    public function testUrlReturnsNull(): void
    {
        $result = Gs1ElementStringParser::parse('https://example.com/product/12345');

        self::assertNull($result);
    }

    public function testShortNumericNonGtinReturnsNull(): void
    {
        // 10-digit numeric — not a valid GS1 start
        $result = Gs1ElementStringParser::parse('8829901988');

        self::assertNull($result);
    }

    public function testParenthesizedOrderDoesNotMatter(): void
    {
        // AIs in different order
        $result = Gs1ElementStringParser::parse('(10)BATCH123(01)00888290919888(17)310701');

        self::assertNotNull($result);
        self::assertSame('00888290919888', $result->gtin);
        self::assertSame('BATCH123', $result->batch);
        self::assertSame('2031-07-01', $result->expirationDate);
    }

    public function testParenthesizedValuesAreTrimmed(): void
    {
        $result = Gs1ElementStringParser::parse('(01) 00888290919888 (10) V00KRSG043 ');

        self::assertNotNull($result);
        self::assertSame('00888290919888', $result->gtin);
        self::assertSame('V00KRSG043', $result->batch);
    }

    public function testInvalidGtinIsDiscardedButOtherFieldsKept(): void
    {
        $result = Gs1ElementStringParser::parse('(01)ABC123(17)310701');

        self::assertNotNull($result);
        self::assertNull($result->gtin);
        self::assertSame('2031-07-01', $result->expirationDate);
    }

    public function testGtinWithInvalidLengthIsDiscarded(): void
    {
        $result = Gs1ElementStringParser::parse('(01)1234567(10)LOT-1');

        self::assertNotNull($result);
        self::assertNull($result->gtin);
        self::assertSame('LOT-1', $result->batch);
    }

    public function testInvalidDatesAreDiscarded(): void
    {
        $result = Gs1ElementStringParser::parse('(01)00888290919888(11)261399(17)310732');

        self::assertNotNull($result);
        self::assertNull($result->manufacturingDate);
        self::assertNull($result->expirationDate);
    }

    public function testGtinWithInvalidCheckDigitIsDiscarded(): void
    {
        // Last digit changed from 8 to 9: mod-10 check fails.
        $result = Gs1ElementStringParser::parse('(01)00888290919889(10)LOT-1');

        self::assertNotNull($result);
        self::assertNull($result->gtin);
        self::assertSame('LOT-1', $result->batch);
    }

    public function testEan13IsPaddedAndCheckDigitValidated(): void
    {
        $result = Gs1ElementStringParser::parse('(01)0730822254878(10)C4101956');

        self::assertNotNull($result);
        self::assertSame('00730822254878', $result->gtin);
        self::assertSame('C4101956', $result->batch);
    }

    public function testUpcAIsPaddedToGtin14(): void
    {
        $result = Gs1ElementStringParser::parse('(01)888290921713');

        self::assertNotNull($result);
        self::assertSame('00888290921713', $result->gtin);
    }

    public function testRawFormatAi01Ai11Ai17Ai10(): void
    {
        // 01(14) + 11(6) + 17(6) + 10(variable)
        $result = Gs1ElementStringParser::parse('01007308222548781126060617330531' . '10C4101956');

        self::assertNotNull($result);
        self::assertSame('00730822254878', $result->gtin);
        self::assertSame('2026-06-06', $result->manufacturingDate);
        self::assertSame('2033-05-31', $result->expirationDate);
        self::assertSame('C4101956', $result->batch);
    }
}
