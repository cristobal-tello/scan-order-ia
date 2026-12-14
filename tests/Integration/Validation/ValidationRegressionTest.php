<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Integration\Validation;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Extraction\ExtractedProduct;
use ScanOrderIa\Extraction\ExtractionResult;
use ScanOrderIa\Extraction\RawDecodedCode;
use ScanOrderIa\Validation\DiscrepancyType;
use ScanOrderIa\Validation\JsonOrderRepository;
use ScanOrderIa\Validation\OrderValidator;
use ScanOrderIa\Validation\ValidationStatus;

/**
 * Regression over the ground truth documented in tests/fixtures/ground_truth/README.md.
 *
 * sample_004 is intentionally absent: it fails before validation with
 * OrderCodeNotFoundException (no order code in the image).
 */
final class ValidationRegressionTest extends TestCase
{
    private const REFERENCE_DATE = '2026-12-14';

    private OrderValidator $validator;

    protected function setUp(): void
    {
        $repository = new JsonOrderRepository(__DIR__ . '/../../fixtures/orders.json');
        $this->validator = new OrderValidator($repository);
    }

    public function testSample001IsValid(): void
    {
        $report = $this->validate('265495312', [
            new ExtractedProduct(
                sku: '0730822254878',
                batchOrSerial: 'C4101956',
                expirationDate: '2033-05-31',
            ),
        ]);

        self::assertSame(ValidationStatus::VALID, $report->status);
        self::assertTrue($report->isValid);
        self::assertSame([], $report->discrepancies);
    }

    public function testSample002IsValid(): void
    {
        $report = $this->validate('260456203', [
            new ExtractedProduct(sku: '00088299019888', expirationDate: '2031-07-01'),
            new ExtractedProduct(sku: '00088299019250', expirationDate: '2031-07-01'),
        ]);

        self::assertSame(ValidationStatus::VALID, $report->status);
        self::assertSame([], $report->discrepancies);
    }

    public function testSample003HasTwoExpiredProducts(): void
    {
        $report = $this->validate('266578566', [
            new ExtractedProduct(sku: '08457688187294', expirationDate: '2026-09-16'),
            new ExtractedProduct(sku: '08457688181924', expirationDate: '2026-10-05'),
        ]);

        self::assertSame(ValidationStatus::INVALID, $report->status);
        self::assertCount(2, $report->discrepancies);
        self::assertSame(
            [DiscrepancyType::EXPIRED_PRODUCT, DiscrepancyType::EXPIRED_PRODUCT],
            array_map(
                static fn ($discrepancy): DiscrepancyType => $discrepancy->type,
                $report->discrepancies
            )
        );
    }

    public function testSample005IsValid(): void
    {
        $report = $this->validate('269695803', [
            new ExtractedProduct(
                sku: '888290921713',
                batchOrSerial: 'J0041K6 100',
                expirationDate: '2031-09-01',
            ),
        ]);

        self::assertSame(ValidationStatus::VALID, $report->status);
        self::assertSame([], $report->discrepancies);
    }

    public function testSample006IsValid(): void
    {
        $report = $this->validate('260232850', [
            new ExtractedProduct(sku: 'ACUVUE-OASYS-MULTIFOCAL-5.00-MID', expirationDate: '2031-07-01'),
            new ExtractedProduct(sku: 'ACUVUE-OASYS-MULTIFOCAL-3.00-HIGH', expirationDate: '2031-06-01'),
        ]);

        self::assertSame(ValidationStatus::VALID, $report->status);
        self::assertSame([], $report->discrepancies);
    }

    /**
     * @param list<ExtractedProduct> $products
     */
    private function validate(string $orderNumber, array $products): \ScanOrderIa\Validation\ValidationReport
    {
        $extraction = new ExtractionResult(
            orderNumber: $orderNumber,
            rawOrderCode: new RawDecodedCode('CODE-39', $orderNumber),
            products: $products,
            extractedAt: new \DateTimeImmutable(self::REFERENCE_DATE),
        );

        return $this->validator->validate($extraction, new \DateTimeImmutable(self::REFERENCE_DATE));
    }
}
