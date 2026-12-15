<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Unit\Extraction;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Extraction\Gs1DeterministicParser;
use ScanOrderIa\Extraction\RawDecodedCode;

final class Gs1DeterministicParserTest extends TestCase
{
    private Gs1DeterministicParser $parser;

    protected function setUp(): void
    {
        $this->parser = new Gs1DeterministicParser();
    }

    public function testIsNotAiBacked(): void
    {
        self::assertFalse($this->parser->isAiBacked());
    }

    public function testSingleDataMatrixWithFullGs1Data(): void
    {
        $codes = [
            new RawDecodedCode('DataMatrix', '(01)00730822254878(11)260606(17)330531(10)C4101956', 100),
        ];

        $products = $this->parser->parseProducts($codes, '/dummy/image.jpg');

        self::assertCount(1, $products);
        self::assertSame('00730822254878', $products[0]->sku);
        self::assertSame('C4101956', $products[0]->batchOrSerial);
        self::assertSame('2026-06-06', $products[0]->manufacturingDate);
        self::assertSame('2033-05-31', $products[0]->expirationDate);
        self::assertCount(1, $products[0]->rawCodes);
        self::assertSame('DataMatrix', $products[0]->rawCodes[0]->symbology);
    }

    public function testPlainEan13Passthrough(): void
    {
        $codes = [
            new RawDecodedCode('EAN-13', '0730822254878', 150),
        ];

        $products = $this->parser->parseProducts($codes, '/dummy/image.jpg');

        self::assertCount(1, $products);
        self::assertSame('0730822254878', $products[0]->sku);
        self::assertNull($products[0]->batchOrSerial);
        self::assertNull($products[0]->manufacturingDate);
        self::assertNull($products[0]->expirationDate);
        self::assertCount(1, $products[0]->rawCodes);
    }

    public function testMultipleCodesMixedGs1AndEan(): void
    {
        $codes = [
            new RawDecodedCode('DataMatrix', '(01)00888290919888(17)310701(10)V00KRSG043', 50),
            new RawDecodedCode('EAN-13', '4005678901234', 200),
        ];

        $products = $this->parser->parseProducts($codes, '/dummy/image.jpg');

        self::assertCount(2, $products);

        self::assertSame('00888290919888', $products[0]->sku);
        self::assertSame('V00KRSG043', $products[0]->batchOrSerial);
        self::assertSame('2031-07-01', $products[0]->expirationDate);

        self::assertSame('4005678901234', $products[1]->sku);
        self::assertNull($products[1]->batchOrSerial);
    }

    public function testMergeEan13WithMatchingGs1DataMatrix(): void
    {
        // EAN-13 is the last 13 digits of GTIN-14 (without leading zero)
        $codes = [
            new RawDecodedCode('EAN-13', '0730822254878', 150),
            new RawDecodedCode('DataMatrix', '(01)00730822254878(10)C4101956(17)330531', 100),
        ];

        $products = $this->parser->parseProducts($codes, '/dummy/image.jpg');

        // Should merge into one product
        self::assertCount(1, $products);
        self::assertSame('00730822254878', $products[0]->sku);
        self::assertSame('C4101956', $products[0]->batchOrSerial);
        self::assertSame('2033-05-31', $products[0]->expirationDate);
        // Both raw codes should be attached
        self::assertCount(2, $products[0]->rawCodes);
    }

    public function testEmptyCodesReturnsEmpty(): void
    {
        $products = $this->parser->parseProducts([], '/dummy/image.jpg');

        self::assertSame([], $products);
    }

    public function testNonGs1DataMatrixPassthrough(): void
    {
        $codes = [
            new RawDecodedCode('DataMatrix', 'https://example.com/product', 100),
        ];

        $products = $this->parser->parseProducts($codes, '/dummy/image.jpg');

        self::assertCount(1, $products);
        self::assertSame('https://example.com/product', $products[0]->sku);
        self::assertNull($products[0]->batchOrSerial);
    }

    public function testGs1WithoutGtinUsesBatchAndDates(): void
    {
        // No AI (01) but has batch and expiration
        $codes = [
            new RawDecodedCode('DataMatrix', '(17)310701(10)V00KRSG043', 100),
        ];

        $products = $this->parser->parseProducts($codes, '/dummy/image.jpg');

        self::assertCount(1, $products);
        // SKU falls back to raw data since no GTIN
        self::assertSame('(17)310701(10)V00KRSG043', $products[0]->sku);
        self::assertSame('V00KRSG043', $products[0]->batchOrSerial);
        self::assertSame('2031-07-01', $products[0]->expirationDate);
    }

    public function testImagePathIsIgnored(): void
    {
        $codes = [
            new RawDecodedCode('EAN-13', '1234567890123', 100),
        ];

        // Should not throw even with a non-existent path
        $products = $this->parser->parseProducts($codes, '/nonexistent/path.jpg');

        self::assertCount(1, $products);
    }

    public function testMergeReversedOrder(): void
    {
        // Data Matrix with GS1 comes first, then matching EAN-13
        $codes = [
            new RawDecodedCode('DataMatrix', '(01)00888290919888(10)BATCH1', 50),
            new RawDecodedCode('EAN-13', '0888290919888', 200),
        ];

        $products = $this->parser->parseProducts($codes, '/dummy/image.jpg');

        self::assertCount(1, $products);
        self::assertSame('00888290919888', $products[0]->sku);
        self::assertSame('BATCH1', $products[0]->batchOrSerial);
        self::assertCount(2, $products[0]->rawCodes);
    }

    public function testSameGtinWithDifferentBatchesStaysSeparate(): void
    {
        $codes = [
            new RawDecodedCode('DataMatrix', '(01)00888290919888(10)V00KRSG043(17)310701', 50),
            new RawDecodedCode('DataMatrix', '(01)00888290919888(10)V00JLHX0JF(17)310701', 150),
        ];

        $products = $this->parser->parseProducts($codes, '/dummy/image.jpg');

        self::assertCount(2, $products);
        self::assertSame('00888290919888', $products[0]->sku);
        self::assertSame('V00KRSG043', $products[0]->batchOrSerial);
        self::assertSame('00888290919888', $products[1]->sku);
        self::assertSame('V00JLHX0JF', $products[1]->batchOrSerial);
        self::assertCount(1, $products[0]->rawCodes);
        self::assertCount(1, $products[1]->rawCodes);
    }

    public function testSameGtinAndBatchMergesDuplicateCodes(): void
    {
        $codes = [
            new RawDecodedCode('DataMatrix', '(01)00888290919888(10)V00KRSG043(17)310701', 50),
            new RawDecodedCode('DataMatrix', '(01)00888290919888(10)V00KRSG043(17)310701', 150),
        ];

        $products = $this->parser->parseProducts($codes, '/dummy/image.jpg');

        self::assertCount(1, $products);
        self::assertCount(2, $products[0]->rawCodes);
    }

    public function testGtinOnlyCodeMergesIntoFullEntry(): void
    {
        $codes = [
            new RawDecodedCode('GS1 DataBar', '(01)00888290919888', 50),
            new RawDecodedCode('DataMatrix', '(01)00888290919888(10)V00KRSG043(17)310701', 150),
        ];

        $products = $this->parser->parseProducts($codes, '/dummy/image.jpg');

        self::assertCount(1, $products);
        self::assertSame('V00KRSG043', $products[0]->batchOrSerial);
        self::assertCount(2, $products[0]->rawCodes);
    }

    public function testFullEntryAfterGtinOnlyCodeStillMerges(): void
    {
        $codes = [
            new RawDecodedCode('DataMatrix', '(01)00888290919888(10)V00KRSG043(17)310701', 50),
            new RawDecodedCode('GS1 DataBar', '(01)00888290919888', 150),
        ];

        $products = $this->parser->parseProducts($codes, '/dummy/image.jpg');

        self::assertCount(1, $products);
        self::assertSame('V00KRSG043', $products[0]->batchOrSerial);
        self::assertCount(2, $products[0]->rawCodes);
    }

    public function testSameGtinWithDifferentSerialNumbersStaysSeparate(): void
    {
        $codes = [
            new RawDecodedCode('DataMatrix', '(01)00888290919888(21)SN-1', 50),
            new RawDecodedCode('DataMatrix', '(01)00888290919888(21)SN-2', 150),
        ];

        $products = $this->parser->parseProducts($codes, '/dummy/image.jpg');

        self::assertCount(2, $products);
        self::assertSame('SN-1', $products[0]->batchOrSerial);
        self::assertSame('SN-2', $products[1]->batchOrSerial);
    }

    public function testTwoDistinctGs1Products(): void
    {
        $codes = [
            new RawDecodedCode('DataMatrix', '(01)00888290919888(10)V00KRSG043(17)310701', 50),
            new RawDecodedCode('DataMatrix', '(01)00888290919260(10)V00JLHX0JF(17)310701', 150),
        ];

        $products = $this->parser->parseProducts($codes, '/dummy/image.jpg');

        self::assertCount(2, $products);
        self::assertSame('00888290919888', $products[0]->sku);
        self::assertSame('V00KRSG043', $products[0]->batchOrSerial);
        self::assertSame('00888290919260', $products[1]->sku);
        self::assertSame('V00JLHX0JF', $products[1]->batchOrSerial);
    }
}
