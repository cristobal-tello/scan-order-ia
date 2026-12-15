<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Integration\Extraction;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Extraction\BarcodeDecoderInterface;
use ScanOrderIa\Extraction\BoundingBox;
use ScanOrderIa\Extraction\CompositeBarcodeDecoder;
use ScanOrderIa\Extraction\DmtxBarcodeDecoder;
use ScanOrderIa\Extraction\Exception\OrderCodeNotFoundException;
use ScanOrderIa\Extraction\ImagickImageCropper;
use ScanOrderIa\Extraction\OrderCodeValidator;
use ScanOrderIa\Extraction\RawDecodedCode;
use ScanOrderIa\Extraction\ZbarBarcodeDecoder;

/**
 * Deterministic regression over the 6 ground-truth samples.
 *
 * Validates the full pipeline up to the semantic parser boundary:
 *   crop order region -> decode -> validate order code -> decode full image -> exclude order code.
 *
 * These tests run zbarimg and dmtxread inside Docker and use real sample images.
 */
final class DeterministicRegressionTest extends TestCase
{
    private const SAMPLES_DIR = 'tests/fixtures/samples';

    /**
     * Fixed reference date so the year-prefix validation does not depend on when the suite runs.
     * All assertion samples carry order codes prefixed with "26" (year 2026).
     */
    private const REFERENCE_DATE = '2026-06-15';

    private ImagickImageCropper $cropper;
    private BarcodeDecoderInterface $decoder;
    private ZbarBarcodeDecoder $orderDecoder;
    private OrderCodeValidator $validator;
    private BoundingBox $orderRegion;
    private \DateTimeImmutable $referenceDate;

    /**
     * Decoding the real samples with two engines is slow (~4-8 s per image);
     * cache the result so each sample is processed once per test run.
     *
     * @var array<string, array{orderCode: string, productCodes: list<RawDecodedCode>}>
     */
    private static array $decodedSamples = [];

    protected function setUp(): void
    {
        $this->cropper = new ImagickImageCropper();
        $this->orderDecoder = new ZbarBarcodeDecoder('zbarimg', 10, 10);
        $this->decoder = new CompositeBarcodeDecoder([
            $this->orderDecoder,
            new DmtxBarcodeDecoder('dmtxread', 90, 64),
        ]);
        $this->validator = new OrderCodeValidator('CODE-39', 2, 30);
        $this->orderRegion = new BoundingBox(0.40, 0.0, 0.60, 0.50);
        $this->referenceDate = new \DateTimeImmutable(self::REFERENCE_DATE);
    }

    /**
     * sample_001: CODE-39 order code + 1 EAN-13 product code.
     */
    public function testSample001OrderCodeAndOneProduct(): void
    {
        $path = self::SAMPLES_DIR . '/sample_001.jpg';
        $result = $this->extractDeterministic($path);

        self::assertSame('265495312', $result['orderCode']);

        self::assertCount(1, $result['productCodes']);
        self::assertSame('EAN-13', $result['productCodes'][0]->symbology);
        self::assertSame('0730822254878', $result['productCodes'][0]->data);
        self::assertGreaterThan(0, $result['productCodes'][0]->centerY);
    }

    /**
     * sample_002: CODE-39 order code + Data Matrix with the internal code IN000792.
     */
    public function testSample002OrderCodeAndOneDataMatrix(): void
    {
        $path = self::SAMPLES_DIR . '/sample_002.jpg';
        $result = $this->extractDeterministic($path);

        self::assertSame('260456203', $result['orderCode']);
        self::assertCount(1, $result['productCodes']);
        self::assertSame('DataMatrix', $result['productCodes'][0]->symbology);
        self::assertSame('IN000792', $result['productCodes'][0]->data);
    }

    /**
     * sample_003: CODE-39 order code; libdmtx does not decode its Data Matrix at the configured gap.
     */
    public function testSample003OrderCodeNoProducts(): void
    {
        $path = self::SAMPLES_DIR . '/sample_003.jpg';
        $result = $this->extractDeterministic($path);

        self::assertSame('266578566', $result['orderCode']);
        self::assertCount(0, $result['productCodes']);
    }

    /**
     * sample_004: no CODE-39 in order region, must throw OrderCodeNotFoundException.
     */
    public function testSample004NoOrderCodeThrowsException(): void
    {
        $path = self::SAMPLES_DIR . '/sample_004.jpg';

        $crop = $this->cropper->crop($path, $this->orderRegion);

        try {
            $orderRegionCodes = $this->orderDecoder->decode($crop);
        } finally {
            if (file_exists($crop)) {
                unlink($crop);
            }
        }

        $this->expectException(OrderCodeNotFoundException::class);
        $this->validator->findOrderCode($orderRegionCodes, $this->referenceDate);
    }

    /**
     * sample_005: CODE-39 order code + GS1 Data Matrix.
     */
    public function testSample005OrderCodeAndGs1DataMatrix(): void
    {
        $path = self::SAMPLES_DIR . '/sample_005.jpg';
        $result = $this->extractDeterministic($path);

        self::assertSame('269695803', $result['orderCode']);
        self::assertCount(1, $result['productCodes']);
        self::assertSame('DataMatrix', $result['productCodes'][0]->symbology);
        self::assertStringStartsWith('0100888290921713', $result['productCodes'][0]->data);
    }

    /**
     * sample_006: CODE-39 order code + two GS1 Data Matrix codes.
     */
    public function testSample006OrderCodeAndTwoDataMatrixCodes(): void
    {
        $path = self::SAMPLES_DIR . '/sample_006.jpg';
        $result = $this->extractDeterministic($path);

        self::assertSame('260232850', $result['orderCode']);
        self::assertCount(2, $result['productCodes']);

        foreach ($result['productCodes'] as $code) {
            self::assertSame('DataMatrix', $code->symbology);
        }
    }

    /**
     * Samples with valid order code: all start with year prefix "26".
     */
    public function testAllValidSamplesHaveValidYearPrefix(): void
    {
        $samplesWithOrder = [1, 2, 3, 5, 6];
        foreach ($samplesWithOrder as $i) {
            $path = sprintf('%s/sample_%03d.jpg', self::SAMPLES_DIR, $i);
            $result = $this->extractDeterministic($path);

            self::assertStringStartsWith(
                '26',
                $result['orderCode'],
                sprintf('sample_%03d order code must start with year prefix "26".', $i)
            );
        }
    }

    /**
     * sample_001: order code must NOT appear in product codes list.
     */
    public function testSample001OrderCodeExcludedFromProducts(): void
    {
        $path = self::SAMPLES_DIR . '/sample_001.jpg';
        $result = $this->extractDeterministic($path);

        $productData = array_map(
            static fn (RawDecodedCode $c): string => $c->data,
            $result['productCodes']
        );

        self::assertNotContains(
            $result['orderCode'],
            $productData,
            'Order code must be excluded from product codes.'
        );
    }

    /**
     * @return array{orderCode: string, productCodes: list<RawDecodedCode>}
     */
    private function extractDeterministic(string $imagePath): array
    {
        if (!isset(self::$decodedSamples[$imagePath])) {
            self::$decodedSamples[$imagePath] = $this->doExtractDeterministic($imagePath);
        }

        return self::$decodedSamples[$imagePath];
    }

    /**
     * @return array{orderCode: string, productCodes: list<RawDecodedCode>}
     */
    private function doExtractDeterministic(string $imagePath): array
    {
        $crop = $this->cropper->crop($imagePath, $this->orderRegion);

        try {
            $orderRegionCodes = $this->orderDecoder->decode($crop);
        } finally {
            if (file_exists($crop)) {
                unlink($crop);
            }
        }

        $orderCode = $this->validator->findOrderCode($orderRegionCodes, $this->referenceDate);

        $allCodes = $this->decoder->decode($imagePath);
        $productCodes = array_values(array_filter(
            $allCodes,
            static fn (RawDecodedCode $c): bool => $c->data !== $orderCode->data
        ));

        return [
            'orderCode' => $orderCode->data,
            'productCodes' => $productCodes,
        ];
    }
}
