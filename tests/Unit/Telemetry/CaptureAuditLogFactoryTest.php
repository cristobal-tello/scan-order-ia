<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Unit\Telemetry;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Capture\CapturedImage;
use ScanOrderIa\Extraction\ExtractedProduct;
use ScanOrderIa\Extraction\ExtractionResult;
use ScanOrderIa\Extraction\RawDecodedCode;
use ScanOrderIa\Telemetry\CaptureAuditLogFactory;
use ScanOrderIa\Telemetry\StageTimings;
use ScanOrderIa\Validation\DiscrepancyType;
use ScanOrderIa\Validation\ExpectedOrder;
use ScanOrderIa\Validation\ExpectedOrderLine;
use ScanOrderIa\Validation\ValidationDiscrepancy;
use ScanOrderIa\Validation\ValidationReport;

final class CaptureAuditLogFactoryTest extends TestCase
{
    private const SAMPLE = __DIR__ . '/../../../tests/fixtures/samples/sample_001.jpg';

    private CaptureAuditLogFactory $factory;
    private CapturedImage $image;
    private StageTimings $timings;

    protected function setUp(): void
    {
        $this->factory = new CaptureAuditLogFactory();
        $this->image = new CapturedImage(
            path: self::SAMPLE,
            deviceName: 'filesystem',
            mimeType: 'image/jpeg',
            capturedAt: new \DateTimeImmutable(),
        );
        $this->timings = new StageTimings(1.0, 0.0, 0.0, 0.0, 1.0, 3.0, 1.5);
    }

    public function testCalculatesRatesWithVisualRescue(): void
    {
        $order = new ExpectedOrder('ORD-1', [
            new ExpectedOrderLine('SKU-A', 1),
            new ExpectedOrderLine('SKU-B', 1),
        ]);

        $extraction = new ExtractionResult(
            orderNumber: 'ORD-1',
            rawOrderCode: new RawDecodedCode('CODE-39', 'ORD-1'),
            products: [
                new ExtractedProduct('SKU-A', 'LOT-A', '2025-01-01', '2031-01-01', [new RawDecodedCode('EAN-13', '111')]),
                new ExtractedProduct('SKU-B', null, null, '2031-01-01', [new RawDecodedCode('EAN-13', '222')]),
                new ExtractedProduct('SKU-C', null, null, '2031-01-01'),
            ],
            extractedAt: new \DateTimeImmutable(),
            aiInvoked: true,
        );

        $validation = new ValidationReport(
            orderNumber: 'ORD-1',
            extractedProducts: $extraction->products,
            discrepancies: [],
            validatedAt: new \DateTimeImmutable(),
            expectedUnits: 2,
            matchedUnits: 2,
            expectedOrder: $order,
        );

        $log = $this->factory->create($this->image, $extraction, $validation, $this->timings, null, 'gemini-2.5-flash');

        self::assertSame(75.0, $log->deterministicBarcodeSuccessRate);
        self::assertSame(100.0, $log->hybridBarcodeSuccessRate);
        self::assertSame(100.0, $log->productSuccessRate);
        self::assertTrue($log->aiInvoked);
        self::assertTrue($log->visualFallbackUsed);
        self::assertSame('gemini-2.5-flash', $log->aiModel);
        self::assertSame('valid', $log->overallStatus);
        self::assertSame('ORD-1', $log->orderNumber);
        self::assertCount(4, $log->barcodes);
        self::assertSame('ai_visual', $log->barcodes[3]->source);
        self::assertSame('unexpected', $log->products[2]->status);
        self::assertSame(55.5, $log->attributeCompletenessRate);
        self::assertSame(2048, $log->imageWidth);
        self::assertGreaterThan(0, $log->imageHeight);
        self::assertSame('image/jpeg', $log->imageMimeType);
    }

    public function testMapsDataMatrixCodesToDmtxreadSource(): void
    {
        $extraction = new ExtractionResult(
            orderNumber: 'ORD-1',
            rawOrderCode: new RawDecodedCode('CODE-39', 'ORD-1'),
            products: [
                new ExtractedProduct(
                    'SKU-A',
                    null,
                    null,
                    null,
                    [new RawDecodedCode('DataMatrix', '0100888290921713')],
                ),
            ],
            extractedAt: new \DateTimeImmutable(),
        );

        $log = $this->factory->create($this->image, $extraction, null, $this->timings, null);

        self::assertSame('zbarimg', $log->barcodes[0]->source);
        self::assertSame('dmtxread', $log->barcodes[1]->source);
    }

    public function testProductSuccessRateReflectsMatchedUnits(): void
    {
        $extraction = new ExtractionResult(
            orderNumber: 'ORD-1',
            rawOrderCode: new RawDecodedCode('CODE-39', 'ORD-1'),
            products: [],
            extractedAt: new \DateTimeImmutable(),
        );

        $validation = new ValidationReport(
            orderNumber: 'ORD-1',
            extractedProducts: [],
            discrepancies: [],
            validatedAt: new \DateTimeImmutable(),
            expectedUnits: 4,
            matchedUnits: 3,
        );

        $log = $this->factory->create($this->image, $extraction, $validation, $this->timings, null);

        self::assertSame(75.0, $log->productSuccessRate);
    }

    public function testMapsExtractionFailure(): void
    {
        $log = $this->factory->create($this->image, null, null, $this->timings, 'No order code');

        self::assertSame('extraction_failed', $log->overallStatus);
        self::assertNull($log->orderNumber);
        self::assertSame(0.0, $log->deterministicBarcodeSuccessRate);
        self::assertSame(0.0, $log->hybridBarcodeSuccessRate);
        self::assertSame(0.0, $log->productSuccessRate);
        self::assertSame(0.0, $log->attributeCompletenessRate);
        self::assertFalse($log->aiInvoked);
        self::assertFalse($log->visualFallbackUsed);
        self::assertSame([], $log->barcodes);
        self::assertSame([], $log->products);
    }

    public function testGeneratesUniqueExecutionIds(): void
    {
        $first = $this->factory->create($this->image, null, null, $this->timings, 'error');
        $second = $this->factory->create($this->image, null, null, $this->timings, 'error');

        self::assertNotSame('', $first->executionId);
        self::assertNotSame($first->executionId, $second->executionId);
    }

    public function testAddsMissingExpectedProductToAudit(): void
    {
        $order = new ExpectedOrder('ORD-1', [
            new ExpectedOrderLine('SKU-A', 1),
            new ExpectedOrderLine('SKU-B', 1),
        ]);

        $extraction = new ExtractionResult(
            orderNumber: 'ORD-1',
            rawOrderCode: new RawDecodedCode('CODE-39', 'ORD-1'),
            products: [new ExtractedProduct('SKU-A', null, null, null, [new RawDecodedCode('EAN-13', '111')])],
            extractedAt: new \DateTimeImmutable(),
        );

        $validation = new ValidationReport(
            orderNumber: 'ORD-1',
            extractedProducts: $extraction->products,
            discrepancies: [
                new ValidationDiscrepancy(
                    type: DiscrepancyType::MISSING_PRODUCT,
                    sku: 'SKU-B',
                    message: 'Missing',
                ),
            ],
            validatedAt: new \DateTimeImmutable(),
            expectedUnits: 2,
            matchedUnits: 1,
            expectedOrder: $order,
        );

        $log = $this->factory->create($this->image, $extraction, $validation, $this->timings, null);

        self::assertCount(2, $log->products);
        self::assertSame('SKU-A', $log->products[0]->sku);
        self::assertSame('matched', $log->products[0]->status);
        self::assertSame('SKU-B', $log->products[1]->sku);
        self::assertSame(0, $log->products[1]->detectedQuantity);
        self::assertSame(1, $log->products[1]->expectedQuantity);
        self::assertSame('missing', $log->products[1]->status);
        self::assertSame(50.0, $log->productSuccessRate);
    }
}
