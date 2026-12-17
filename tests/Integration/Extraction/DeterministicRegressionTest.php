<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Integration\Extraction;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Extraction\BarcodeDecoderInterface;
use ScanOrderIa\Extraction\BoundingBox;
use ScanOrderIa\Extraction\ImagickImageCropper;
use ScanOrderIa\Extraction\OrderCodeValidator;
use ScanOrderIa\Extraction\RawDecodedCode;
use ScanOrderIa\Extraction\Symbology;
use ScanOrderIa\Extraction\ZxingBarcodeDecoder;

/**
 * Deterministic regression over the ground-truth samples.
 *
 * Validates the extraction pipeline up to the semantic parser boundary:
 *   crop order region -> decode -> validate order code -> decode full image -> exclude order code.
 *
 * These tests run zxing-cpp inside Docker and use real sample images.
 */
final class DeterministicRegressionTest extends TestCase
{
    private const SAMPLES_DIR = 'tests/fixtures/samples';
    private const REFERENCE_DATE = '2026-12-15';

    private ImagickImageCropper $cropper;
    private BarcodeDecoderInterface $decoder;
    private OrderCodeValidator $validator;
    private BoundingBox $orderRegion;
    private \DateTimeImmutable $referenceDate;

    /** @var array<string, array{orderCode: string, productCodes: list<RawDecodedCode>}> */
    private static array $decodedSamples = [];

    protected function setUp(): void
    {
        $this->cropper = new ImagickImageCropper();
        $this->decoder = new ZxingBarcodeDecoder();
        $this->validator = new OrderCodeValidator(Symbology::CODE_39->value, 2, 30);
        $this->orderRegion = new BoundingBox(0.40, 0.0, 0.60, 0.50);
        $this->referenceDate = new \DateTimeImmutable(self::REFERENCE_DATE);
    }

    public function testSample001OrderCodeAndOneProduct(): void
    {
        $result = $this->extract('sample_001.jpg');

        self::assertSame('265495312', $result['orderCode']);
        self::assertCount(1, $result['productCodes']);
        self::assertSame('EAN-13', $result['productCodes'][0]->symbology);
        self::assertSame('0730822254878', $result['productCodes'][0]->data);
    }

    public function testSample002OrderCodeNoGs1Products(): void
    {
        $result = $this->extract('sample_002.jpg');

        self::assertSame('260456203', $result['orderCode']);
    }

    public function testSample003OrderCodeNoProducts(): void
    {
        $result = $this->extract('sample_003.jpg');

        self::assertSame('266578566', $result['orderCode']);
        self::assertCount(0, $result['productCodes']);
    }

    public function testSample004OrderCode(): void
    {
        $result = $this->extract('sample_004.jpg');

        self::assertSame('269374166', $result['orderCode']);
    }

    public function testSample005OrderCodeAndGs1DataMatrix(): void
    {
        $result = $this->extract('sample_005.jpg');

        self::assertSame('269695803', $result['orderCode']);

        $dmCodes = array_filter(
            $result['productCodes'],
            static fn (RawDecodedCode $c): bool => $c->symbology === 'DataMatrix'
        );
        self::assertNotEmpty($dmCodes);
    }

    public function testSample006OrderCodeAndTwoDataMatrixCodes(): void
    {
        $result = $this->extract('sample_006.jpg');

        self::assertSame('260232850', $result['orderCode']);

        $dmCodes = array_filter(
            $result['productCodes'],
            static fn (RawDecodedCode $c): bool => $c->symbology === 'DataMatrix'
        );
        self::assertCount(2, $dmCodes);
    }

    public function testSample007OrderCodeAndProducts(): void
    {
        $result = $this->extract('sample_007.jpg');

        self::assertSame('264792062', $result['orderCode']);

        $dmValues = array_map(
            static fn (RawDecodedCode $c): string => $c->data,
            array_values(array_filter(
                $result['productCodes'],
                static fn (RawDecodedCode $c): bool => $c->symbology === 'DataMatrix'
            ))
        );
        sort($dmValues);
        self::assertSame([
            '(17)301031(10)R47730641',
            '(17)301031(10)R47730642',
        ], $dmValues);

        $eanValues = array_map(
            static fn (RawDecodedCode $c): string => $c->data,
            array_values(array_filter(
                $result['productCodes'],
                static fn (RawDecodedCode $c): bool => $c->symbology === 'EAN-13'
            ))
        );
        self::assertContains('0195573556921', $eanValues);
        self::assertContains('0195573589608', $eanValues);

        foreach ($result['productCodes'] as $code) {
            self::assertContains($code->symbology, Symbology::productFormats());
        }
    }

    public function testSample009OrderCodeAndOneProduct(): void
    {
        $result = $this->extract('sample_009.jpg');

        self::assertSame('268050790', $result['orderCode']);

        $eanCodes = array_filter(
            $result['productCodes'],
            static fn (RawDecodedCode $c): bool => $c->symbology === 'EAN-13'
        );
        self::assertNotEmpty($eanCodes);
        self::assertSame('0829196875939', reset($eanCodes)->data);
    }

    /**
     * @return array{orderCode: string, productCodes: list<RawDecodedCode>}
     */
    private function extract(string $filename): array
    {
        $path = self::SAMPLES_DIR . '/' . $filename;

        if (isset(self::$decodedSamples[$path])) {
            return self::$decodedSamples[$path];
        }

        $crop = $this->cropper->crop($path, $this->orderRegion);

        try {
            $orderRegionCodes = $this->decoder->decode($crop, [Symbology::CODE_39->value], true);
        } finally {
            if (file_exists($crop)) {
                unlink($crop);
            }
        }

        $orderCode = $this->validator->findOrderCode($orderRegionCodes, $this->referenceDate);

        $allCodes = $this->decoder->decode($path, Symbology::productFormats(), true);
        $productCodes = array_values(array_filter(
            $allCodes,
            static fn (RawDecodedCode $c): bool => $c->data !== $orderCode->data
        ));

        $result = [
            'orderCode' => $orderCode->data,
            'productCodes' => $productCodes,
        ];

        self::$decodedSamples[$path] = $result;

        return $result;
    }
}
