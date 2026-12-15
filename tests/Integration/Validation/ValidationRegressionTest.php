<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Integration\Validation;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Extraction\ExtractedProduct;
use ScanOrderIa\Extraction\ExtractionResult;
use ScanOrderIa\Extraction\RawDecodedCode;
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
                sku: '00730822254878',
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
            new ExtractedProduct(sku: '00888290919888', batchOrSerial: 'V00KRS6043', expirationDate: '2031-07-01'),
            new ExtractedProduct(sku: '00888290919260', batchOrSerial: 'V00JLHX0JF80147339', expirationDate: '2031-07-01'),
        ]);

        self::assertSame(ValidationStatus::VALID, $report->status);
        self::assertSame([], $report->discrepancies);
    }

    public function testSample003IsValidWithFutureExpirationDates(): void
    {
        $report = $this->validate('266578566', [
            new ExtractedProduct(sku: '00785810729128', batchOrSerial: 'W62032459', expirationDate: '2031-08-15'),
            new ExtractedProduct(sku: '00785810729135', batchOrSerial: 'W62034993', expirationDate: '2031-09-03'),
        ]);

        self::assertSame(ValidationStatus::VALID, $report->status);
        self::assertSame([], $report->discrepancies);
    }

    public function testSample005IsValid(): void
    {
        $report = $this->validate('269695803', [
            new ExtractedProduct(
                sku: '00888290921713',
                batchOrSerial: 'J0041K61Q080147339',
                expirationDate: '2031-09-01',
            ),
        ]);

        self::assertSame(ValidationStatus::VALID, $report->status);
        self::assertSame([], $report->discrepancies);
    }

    /**
     * sample_006: two Acuvue Oasys Multifocal boxes.
     * SKUs confirmed by production: 00888290753383 and 00888290752850.
     */
    public function testSample006IsValidWithTwoProducts(): void
    {
        $report = $this->validate('260232850', [
            new ExtractedProduct(
                sku: '00888290753383',
                batchOrSerial: 'B01B8TV2P180147339',
                expirationDate: '2031-06-01',
            ),
            new ExtractedProduct(
                sku: '00888290752850',
                batchOrSerial: 'B01B9Z01N380147339',
                expirationDate: '2031-07-01',
            ),
        ]);

        self::assertSame(ValidationStatus::VALID, $report->status);
        self::assertTrue($report->isValid);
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
