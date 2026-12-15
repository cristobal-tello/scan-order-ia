<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Unit\Validation;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Extraction\ExtractedProduct;
use ScanOrderIa\Extraction\ExtractionResult;
use ScanOrderIa\Extraction\RawDecodedCode;
use ScanOrderIa\Validation\DiscrepancyType;
use ScanOrderIa\Validation\ExpectedOrder;
use ScanOrderIa\Validation\ExpectedOrderLine;
use ScanOrderIa\Validation\OrderRepositoryInterface;
use ScanOrderIa\Validation\OrderValidator;
use ScanOrderIa\Validation\ValidationStatus;

final class OrderValidatorTest extends TestCase
{
    private const REFERENCE_DATE = '2026-12-13';

    public function testValidOrderHasNoDiscrepancies(): void
    {
        $order = new ExpectedOrder('ORD-1', [
            new ExpectedOrderLine('SKU-A', 1),
            new ExpectedOrderLine('SKU-B', 2),
        ]);

        $extraction = $this->makeExtraction('ORD-1', [
            $this->product('SKU-A'),
            $this->product('SKU-B'),
            $this->product('SKU-B'),
        ]);

        $report = $this->validate($order, $extraction);

        self::assertSame(ValidationStatus::VALID, $report->status);
        self::assertTrue($report->isValid);
        self::assertSame([], $report->discrepancies);
        self::assertSame('ORD-1', $report->orderNumber);
        self::assertCount(3, $report->extractedProducts);
        self::assertSame(3, $report->expectedUnits);
        self::assertSame(3, $report->matchedUnits);
        self::assertNotNull($report->expectedOrder);
        self::assertInstanceOf(\DateTimeImmutable::class, $report->validatedAt);
    }

    public function testOrderNotFoundProducesSingleDiscrepancy(): void
    {
        $extraction = $this->makeExtraction('MISSING-ORDER', [$this->product('SKU-A')]);

        $report = $this->validate(null, $extraction);

        self::assertSame(ValidationStatus::INVALID, $report->status);
        self::assertFalse($report->isValid);
        self::assertCount(1, $report->discrepancies);
        self::assertSame(DiscrepancyType::ORDER_NOT_FOUND, $report->discrepancies[0]->type);
        self::assertNull($report->discrepancies[0]->sku);
        self::assertCount(1, $report->extractedProducts);
    }

    public function testMissingAndUnexpectedProductsAreBothReported(): void
    {
        $order = new ExpectedOrder('ORD-1', [
            new ExpectedOrderLine('SKU-A', 1),
            new ExpectedOrderLine('SKU-B', 1),
        ]);

        $extraction = $this->makeExtraction('ORD-1', [
            $this->product('SKU-A'),
            $this->product('SKU-C'),
        ]);

        $report = $this->validate($order, $extraction);

        self::assertSame(ValidationStatus::INVALID, $report->status);
        self::assertCount(2, $report->discrepancies);
        self::assertSame(DiscrepancyType::MISSING_PRODUCT, $report->discrepancies[0]->type);
        self::assertSame('SKU-B', $report->discrepancies[0]->sku);
        self::assertSame(DiscrepancyType::UNEXPECTED_PRODUCT, $report->discrepancies[1]->type);
        self::assertSame('SKU-C', $report->discrepancies[1]->sku);
        self::assertSame(2, $report->expectedUnits);
        self::assertSame(1, $report->matchedUnits);
    }

    public function testFewerUnitsThanExpectedProducesQuantityMismatch(): void
    {
        $order = new ExpectedOrder('ORD-1', [
            new ExpectedOrderLine('SKU-A', 2),
        ]);

        $extraction = $this->makeExtraction('ORD-1', [$this->product('SKU-A')]);

        $report = $this->validate($order, $extraction);

        self::assertSame(ValidationStatus::INVALID, $report->status);
        self::assertCount(1, $report->discrepancies);
        self::assertSame(DiscrepancyType::QUANTITY_MISMATCH, $report->discrepancies[0]->type);
        self::assertSame(2, $report->discrepancies[0]->context['expected']);
        self::assertSame(1, $report->discrepancies[0]->context['actual']);
    }

    public function testMoreUnitsThanExpectedProducesQuantityMismatch(): void
    {
        $order = new ExpectedOrder('ORD-1', [
            new ExpectedOrderLine('SKU-A', 1),
        ]);

        $extraction = $this->makeExtraction('ORD-1', [
            $this->product('SKU-A'),
            $this->product('SKU-A'),
        ]);

        $report = $this->validate($order, $extraction);

        self::assertCount(1, $report->discrepancies);
        self::assertSame(DiscrepancyType::QUANTITY_MISMATCH, $report->discrepancies[0]->type);
        self::assertSame(1, $report->discrepancies[0]->context['expected']);
        self::assertSame(2, $report->discrepancies[0]->context['actual']);
    }

    public function testBatchMismatchIsReported(): void
    {
        $order = new ExpectedOrder('ORD-1', [
            new ExpectedOrderLine('SKU-A', 1, 'LOT-99A'),
        ]);

        $extraction = $this->makeExtraction('ORD-1', [
            $this->product('SKU-A', 'LOT-00B'),
        ]);

        $report = $this->validate($order, $extraction);

        self::assertCount(1, $report->discrepancies);
        self::assertSame(DiscrepancyType::BATCH_MISMATCH, $report->discrepancies[0]->type);
        self::assertSame('LOT-99A', $report->discrepancies[0]->context['expected_batch']);
        self::assertSame('LOT-00B', $report->discrepancies[0]->context['actual_batches']);
    }

    public function testBatchIsNotCheckedWhenExpectedBatchIsNull(): void
    {
        $order = new ExpectedOrder('ORD-1', [
            new ExpectedOrderLine('SKU-A', 1, null),
        ]);

        $extraction = $this->makeExtraction('ORD-1', [
            $this->product('SKU-A', 'LOT-ANY'),
        ]);

        $report = $this->validate($order, $extraction);

        self::assertSame([], $report->discrepancies);
    }

    public function testBatchComparisonIsNormalized(): void
    {
        $order = new ExpectedOrder('ORD-1', [
            new ExpectedOrderLine('SKU-A', 1, ' lot-99a '),
        ]);

        $extraction = $this->makeExtraction('ORD-1', [
            $this->product('SKU-A', 'LOT-99A'),
        ]);

        $report = $this->validate($order, $extraction);

        self::assertSame([], $report->discrepancies);
    }

    public function testNumericBatchIsNotPaddedLikeGtin(): void
    {
        $order = new ExpectedOrder('ORD-1', [
            new ExpectedOrderLine('SKU-A', 1, '12345678'),
        ]);

        $extraction = $this->makeExtraction('ORD-1', [
            $this->product('SKU-A', '00000012345678'),
        ]);

        $report = $this->validate($order, $extraction);

        self::assertCount(1, $report->discrepancies);
        self::assertSame(DiscrepancyType::BATCH_MISMATCH, $report->discrepancies[0]->type);
    }

    public function testExpiredProductIsReported(): void
    {
        $order = new ExpectedOrder('ORD-1', [
            new ExpectedOrderLine('SKU-A', 1),
        ]);

        $extraction = $this->makeExtraction('ORD-1', [
            $this->product('SKU-A', null, '2026-01-15'),
        ]);

        $report = $this->validate($order, $extraction);

        self::assertCount(1, $report->discrepancies);
        self::assertSame(DiscrepancyType::EXPIRED_PRODUCT, $report->discrepancies[0]->type);
        self::assertSame('2026-01-15', $report->discrepancies[0]->context['expiration_date']);
        self::assertSame(self::REFERENCE_DATE, $report->discrepancies[0]->context['reference_date']);
        self::assertSame(1, $report->expectedUnits);
        self::assertSame(0, $report->matchedUnits);
    }

    public function testProductWithoutExpirationDateIsNotExpired(): void
    {
        $order = new ExpectedOrder('ORD-1', [
            new ExpectedOrderLine('SKU-A', 1),
        ]);

        $extraction = $this->makeExtraction('ORD-1', [$this->product('SKU-A')]);

        $report = $this->validate($order, $extraction);

        self::assertSame([], $report->discrepancies);
    }

    public function testProductExpiringOnReferenceDateIsNotExpired(): void
    {
        $order = new ExpectedOrder('ORD-1', [
            new ExpectedOrderLine('SKU-A', 1),
        ]);

        $extraction = $this->makeExtraction('ORD-1', [
            $this->product('SKU-A', null, self::REFERENCE_DATE),
        ]);

        $report = $this->validate($order, $extraction);

        self::assertSame([], $report->discrepancies);
    }

    public function testInvalidExpirationDateIsIgnored(): void
    {
        $order = new ExpectedOrder('ORD-1', [
            new ExpectedOrderLine('SKU-A', 1),
        ]);

        $extraction = $this->makeExtraction('ORD-1', [
            $this->product('SKU-A', null, 'not-a-date'),
        ]);

        $report = $this->validate($order, $extraction);

        self::assertSame([], $report->discrepancies);
    }

    public function testAllDiscrepanciesAreReportedTogether(): void
    {
        $order = new ExpectedOrder('ORD-1', [
            new ExpectedOrderLine('SKU-A', 2, 'LOT-99A'),
            new ExpectedOrderLine('SKU-B', 1),
        ]);

        $extraction = $this->makeExtraction('ORD-1', [
            $this->product('SKU-A', 'LOT-00B', '2026-01-15'),
            $this->product('SKU-C'),
        ]);

        $report = $this->validate($order, $extraction);

        $types = array_map(
            static fn ($discrepancy): DiscrepancyType => $discrepancy->type,
            $report->discrepancies
        );

        self::assertSame([
            DiscrepancyType::QUANTITY_MISMATCH,
            DiscrepancyType::BATCH_MISMATCH,
            DiscrepancyType::EXPIRED_PRODUCT,
            DiscrepancyType::MISSING_PRODUCT,
            DiscrepancyType::UNEXPECTED_PRODUCT,
        ], $types);
    }

    public function testSkuComparisonIsNormalized(): void
    {
        $order = new ExpectedOrder('ORD-1', [
            new ExpectedOrderLine(' sku-1001 ', 1),
        ]);

        $extraction = $this->makeExtraction('ORD-1', [
            $this->product('SKU-1001'),
        ]);

        $report = $this->validate($order, $extraction);

        self::assertSame([], $report->discrepancies);
    }

    public function testGtinComparisonNormalizesEan13AndGtin14(): void
    {
        $order = new ExpectedOrder('ORD-1', [
            new ExpectedOrderLine('0730822254878', 1),
        ]);

        $extraction = $this->makeExtraction('ORD-1', [
            $this->product('00730822254878'),
        ]);

        $report = $this->validate($order, $extraction);

        self::assertSame([], $report->discrepancies);
    }

    public function testExtractedProductsKeepOriginalOrder(): void
    {
        $order = new ExpectedOrder('ORD-1', [
            new ExpectedOrderLine('SKU-A', 1),
        ]);

        $extraction = $this->makeExtraction('ORD-1', [
            $this->product('SKU-Z'),
            $this->product('SKU-A'),
        ]);

        $report = $this->validate($order, $extraction);

        self::assertSame(
            ['SKU-Z', 'SKU-A'],
            array_map(static fn ($product): string => $product->sku, $report->extractedProducts)
        );
    }

    private function validate(?ExpectedOrder $order, ExtractionResult $extraction): \ScanOrderIa\Validation\ValidationReport
    {
        $repository = $this->createMock(OrderRepositoryInterface::class);
        $repository->method('findByOrderNumber')->willReturn($order);

        $validator = new OrderValidator($repository);

        return $validator->validate($extraction, new \DateTimeImmutable(self::REFERENCE_DATE));
    }

    /**
     * @param list<ExtractedProduct> $products
     */
    private function makeExtraction(string $orderNumber, array $products): ExtractionResult
    {
        return new ExtractionResult(
            orderNumber: $orderNumber,
            rawOrderCode: new RawDecodedCode('CODE-39', $orderNumber),
            products: $products,
            extractedAt: new \DateTimeImmutable(self::REFERENCE_DATE),
        );
    }

    private function product(
        string $sku,
        ?string $batch = null,
        ?string $expirationDate = null,
    ): ExtractedProduct {
        return new ExtractedProduct(
            sku: $sku,
            batchOrSerial: $batch,
            expirationDate: $expirationDate,
        );
    }
}
