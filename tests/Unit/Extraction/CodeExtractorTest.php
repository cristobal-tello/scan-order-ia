<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Unit\Extraction;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Capture\CapturedImage;
use ScanOrderIa\Extraction\BarcodeDecoderInterface;
use ScanOrderIa\Extraction\BoundingBox;
use ScanOrderIa\Extraction\CodeExtractor;
use ScanOrderIa\Extraction\Exception\NoProductsDetectedException;
use ScanOrderIa\Extraction\Exception\OrderCodeNotFoundException;
use ScanOrderIa\Extraction\ExtractedProduct;
use ScanOrderIa\Extraction\ImageCropperInterface;
use ScanOrderIa\Extraction\OrderCodeValidator;
use ScanOrderIa\Extraction\RawDecodedCode;
use ScanOrderIa\Extraction\SemanticParserInterface;

final class CodeExtractorTest extends TestCase
{
    private string $tempImage;

    protected function setUp(): void
    {
        $this->tempImage = tempnam(sys_get_temp_dir(), 'img_') ?: '/tmp/test_img';
        file_put_contents($this->tempImage, 'fake-image-data');
    }

    protected function tearDown(): void
    {
        if (file_exists($this->tempImage)) {
            unlink($this->tempImage);
        }
    }

    public function testExtractSuccessWithHybridMode(): void
    {
        $orderCode = new RawDecodedCode('CODE-39', '2600042', 0);
        $productCode = new RawDecodedCode('EAN-13', '8001234567890', 150);

        $cropper = $this->createMock(ImageCropperInterface::class);
        $cropper->method('crop')->willReturn($this->tempImage);

        $decoder = $this->createMock(BarcodeDecoderInterface::class);
        $decoder->method('decode')->willReturnOnConsecutiveCalls(
            [$orderCode],           // order region decode
            [$orderCode, $productCode], // full image decode
        );

        $parser = $this->createMock(SemanticParserInterface::class);
        $parser->expects(self::once())
            ->method('parseProducts')
            ->with([$productCode], $this->tempImage)
            ->willReturn([new ExtractedProduct(sku: 'SKU-001', rawCodes: [$productCode])]);

        $extractor = new CodeExtractor(
            cropper: $cropper,
            decoder: $decoder,
            semanticParser: $parser,
            orderValidator: new OrderCodeValidator(),
            orderRegion: new BoundingBox(0.40, 0.0, 0.60, 0.50),
            fallbackOnly: false,
        );

        $image = new CapturedImage($this->tempImage, 'test', 'image/jpeg', new \DateTimeImmutable());
        $result = $extractor->extract($image, new \DateTimeImmutable('2026-06-15'));

        self::assertSame('2600042', $result->orderNumber);
        self::assertCount(1, $result->products);
        self::assertSame('SKU-001', $result->products[0]->sku);
    }

    public function testOrderCodeExcludedFromProducts(): void
    {
        $orderCode = new RawDecodedCode('CODE-39', '2600042', 0);
        $productCode = new RawDecodedCode('DataMatrix', 'PROD-DATA', 200);

        $cropper = $this->createMock(ImageCropperInterface::class);
        $cropper->method('crop')->willReturn($this->tempImage);

        $decoder = $this->createMock(BarcodeDecoderInterface::class);
        $decoder->method('decode')->willReturnOnConsecutiveCalls(
            [$orderCode],
            [$orderCode, $productCode], // order code appears in full scan too
        );

        $parser = $this->createMock(SemanticParserInterface::class);
        $parser->method('parseProducts')
            ->willReturnCallback(function (array $codes) {
                // Verify order code was excluded
                foreach ($codes as $code) {
                    if ($code->data === '2600042') {
                        self::fail('Order code should have been excluded from product codes');
                    }
                }
                return [new ExtractedProduct(sku: 'PROD-DATA', rawCodes: $codes)];
            });

        $extractor = new CodeExtractor(
            cropper: $cropper,
            decoder: $decoder,
            semanticParser: $parser,
            orderValidator: new OrderCodeValidator(),
            orderRegion: new BoundingBox(0.40, 0.0, 0.60, 0.50),
        );

        $image = new CapturedImage($this->tempImage, 'test', 'image/jpeg', new \DateTimeImmutable());
        $result = $extractor->extract($image, new \DateTimeImmutable('2026-06-15'));

        self::assertSame('2600042', $result->orderNumber);
    }

    public function testFallbackOnlyCallsDeterministicParserWithCodes(): void
    {
        $orderCode = new RawDecodedCode('CODE-39', '2600042', 0);
        $productCode = new RawDecodedCode('EAN-13', '8001234567890', 100);

        $cropper = $this->createMock(ImageCropperInterface::class);
        $cropper->method('crop')->willReturn($this->tempImage);

        $decoder = $this->createMock(BarcodeDecoderInterface::class);
        $decoder->method('decode')->willReturnOnConsecutiveCalls(
            [$orderCode],
            [$orderCode, $productCode],
        );

        $parser = $this->createMock(SemanticParserInterface::class);
        $parser->method('isAiBacked')->willReturn(false);
        $parser->expects(self::once())
            ->method('parseProducts')
            ->with([$productCode], $this->tempImage)
            ->willReturn([new ExtractedProduct(sku: '8001234567890', rawCodes: [$productCode])]);

        $extractor = new CodeExtractor(
            cropper: $cropper,
            decoder: $decoder,
            semanticParser: $parser,
            orderValidator: new OrderCodeValidator(),
            orderRegion: new BoundingBox(0.40, 0.0, 0.60, 0.50),
            fallbackOnly: true,
        );

        $image = new CapturedImage($this->tempImage, 'test', 'image/jpeg', new \DateTimeImmutable());
        $result = $extractor->extract($image, new \DateTimeImmutable('2026-06-15'));

        self::assertCount(1, $result->products);
        self::assertSame('8001234567890', $result->products[0]->sku);
        self::assertFalse($result->aiInvoked);
    }

    public function testFallbackOnlySkipsAiBackedParserWhenCodesExist(): void
    {
        $orderCode = new RawDecodedCode('CODE-39', '2600042', 0);
        $productCode = new RawDecodedCode('EAN-13', '8001234567890', 100);

        $cropper = $this->createMock(ImageCropperInterface::class);
        $cropper->method('crop')->willReturn($this->tempImage);

        $decoder = $this->createMock(BarcodeDecoderInterface::class);
        $decoder->method('decode')->willReturnOnConsecutiveCalls(
            [$orderCode],
            [$orderCode, $productCode],
        );

        $parser = $this->createMock(SemanticParserInterface::class);
        $parser->method('isAiBacked')->willReturn(true);
        $parser->expects(self::never())->method('parseProducts');

        $extractor = new CodeExtractor(
            cropper: $cropper,
            decoder: $decoder,
            semanticParser: $parser,
            orderValidator: new OrderCodeValidator(),
            orderRegion: new BoundingBox(0.40, 0.0, 0.60, 0.50),
            fallbackOnly: true,
        );

        $image = new CapturedImage($this->tempImage, 'test', 'image/jpeg', new \DateTimeImmutable());
        $result = $extractor->extract($image, new \DateTimeImmutable('2026-06-15'));

        self::assertCount(1, $result->products);
        self::assertSame('8001234567890', $result->products[0]->sku);
        self::assertFalse($result->aiInvoked);
    }

    public function testHybridModeMarksAiInvokedWhenParserIsAiBacked(): void
    {
        $orderCode = new RawDecodedCode('CODE-39', '2600042', 0);
        $productCode = new RawDecodedCode('EAN-13', '8001234567890', 150);

        $cropper = $this->createMock(ImageCropperInterface::class);
        $cropper->method('crop')->willReturn($this->tempImage);

        $decoder = $this->createMock(BarcodeDecoderInterface::class);
        $decoder->method('decode')->willReturnOnConsecutiveCalls(
            [$orderCode],
            [$orderCode, $productCode],
        );

        $parser = $this->createMock(SemanticParserInterface::class);
        $parser->method('isAiBacked')->willReturn(true);
        $parser->method('parseProducts')
            ->willReturn([new ExtractedProduct(sku: 'AI-SKU', rawCodes: [$productCode])]);

        $extractor = new CodeExtractor(
            cropper: $cropper,
            decoder: $decoder,
            semanticParser: $parser,
            orderValidator: new OrderCodeValidator(),
            orderRegion: new BoundingBox(0.40, 0.0, 0.60, 0.50),
        );

        $image = new CapturedImage($this->tempImage, 'test', 'image/jpeg', new \DateTimeImmutable());
        $result = $extractor->extract($image, new \DateTimeImmutable('2026-06-15'));

        self::assertTrue($result->aiInvoked);
    }

    public function testFallbackOnlyFallsBackToRawSkuWhenParserReturnsEmpty(): void
    {
        $orderCode = new RawDecodedCode('CODE-39', '2600042', 0);
        $productCode = new RawDecodedCode('EAN-13', '8001234567890', 100);

        $cropper = $this->createMock(ImageCropperInterface::class);
        $cropper->method('crop')->willReturn($this->tempImage);

        $decoder = $this->createMock(BarcodeDecoderInterface::class);
        $decoder->method('decode')->willReturnOnConsecutiveCalls(
            [$orderCode],
            [$orderCode, $productCode],
        );

        $parser = $this->createMock(SemanticParserInterface::class);
        $parser->method('isAiBacked')->willReturn(false);
        $parser->method('parseProducts')->willReturn([]);

        $extractor = new CodeExtractor(
            cropper: $cropper,
            decoder: $decoder,
            semanticParser: $parser,
            orderValidator: new OrderCodeValidator(),
            orderRegion: new BoundingBox(0.40, 0.0, 0.60, 0.50),
            fallbackOnly: true,
        );

        $image = new CapturedImage($this->tempImage, 'test', 'image/jpeg', new \DateTimeImmutable());
        $result = $extractor->extract($image, new \DateTimeImmutable('2026-06-15'));

        self::assertCount(1, $result->products);
        self::assertSame('8001234567890', $result->products[0]->sku);
    }

    public function testFallbackOnlyCallsAiParserWhenNoProductCodes(): void
    {
        $orderCode = new RawDecodedCode('CODE-39', '2600042', 0);

        $cropper = $this->createMock(ImageCropperInterface::class);
        $cropper->method('crop')->willReturn($this->tempImage);

        $decoder = $this->createMock(BarcodeDecoderInterface::class);
        $decoder->method('decode')->willReturnOnConsecutiveCalls(
            [$orderCode],
            [$orderCode], // only order code in full image
        );

        $parser = $this->createMock(SemanticParserInterface::class);
        $parser->method('isAiBacked')->willReturn(true);
        $parser->expects(self::once())
            ->method('parseProducts')
            ->with([], $this->tempImage)
            ->willReturn([new ExtractedProduct(sku: '00888290919888', rawCodes: [])]);

        $extractor = new CodeExtractor(
            cropper: $cropper,
            decoder: $decoder,
            semanticParser: $parser,
            orderValidator: new OrderCodeValidator(),
            orderRegion: new BoundingBox(0.40, 0.0, 0.60, 0.50),
            fallbackOnly: true,
        );

        $image = new CapturedImage($this->tempImage, 'test', 'image/jpeg', new \DateTimeImmutable());
        $result = $extractor->extract($image, new \DateTimeImmutable('2026-06-15'));

        self::assertCount(1, $result->products);
        self::assertSame('00888290919888', $result->products[0]->sku);
    }

    public function testThrowsNoProductsWhenBothDecoderAndParserReturnEmpty(): void
    {
        $orderCode = new RawDecodedCode('CODE-39', '2600042', 0);

        $cropper = $this->createMock(ImageCropperInterface::class);
        $cropper->method('crop')->willReturn($this->tempImage);

        $decoder = $this->createMock(BarcodeDecoderInterface::class);
        $decoder->method('decode')->willReturnOnConsecutiveCalls(
            [$orderCode],
            [$orderCode],
        );

        $parser = $this->createMock(SemanticParserInterface::class);
        $parser->method('parseProducts')->willReturn([]);

        $extractor = new CodeExtractor(
            cropper: $cropper,
            decoder: $decoder,
            semanticParser: $parser,
            orderValidator: new OrderCodeValidator(),
            orderRegion: new BoundingBox(0.40, 0.0, 0.60, 0.50),
        );

        $image = new CapturedImage($this->tempImage, 'test', 'image/jpeg', new \DateTimeImmutable());

        $this->expectException(NoProductsDetectedException::class);
        $extractor->extract($image, new \DateTimeImmutable('2026-06-15'));
    }

    public function testThrowsOrderCodeNotFoundWhenNoValidCode(): void
    {
        $cropper = $this->createMock(ImageCropperInterface::class);
        $cropper->method('crop')->willReturn($this->tempImage);

        $decoder = $this->createMock(BarcodeDecoderInterface::class);
        $decoder->method('decode')->willReturn([
            new RawDecodedCode('DataMatrix', 'some-2d-data', 0),
        ]);

        $parser = $this->createMock(SemanticParserInterface::class);

        $extractor = new CodeExtractor(
            cropper: $cropper,
            decoder: $decoder,
            semanticParser: $parser,
            orderValidator: new OrderCodeValidator(),
            orderRegion: new BoundingBox(0.40, 0.0, 0.60, 0.50),
        );

        $image = new CapturedImage($this->tempImage, 'test', 'image/jpeg', new \DateTimeImmutable());

        $this->expectException(OrderCodeNotFoundException::class);
        $extractor->extract($image, new \DateTimeImmutable('2026-06-15'));
    }

    public function testUsesDedicatedOrderDecoderForOrderRegion(): void
    {
        $orderCode = new RawDecodedCode('CODE-39', '2600042', 0);
        $productCode = new RawDecodedCode('DataMatrix', 'IN000792', 120);

        $cropper = $this->createMock(ImageCropperInterface::class);
        $cropper->method('crop')->willReturn($this->tempImage);

        $orderDecoder = $this->createMock(BarcodeDecoderInterface::class);
        $orderDecoder->expects(self::once())
            ->method('decode')
            ->willReturn([$orderCode]);

        $decoder = $this->createMock(BarcodeDecoderInterface::class);
        $decoder->expects(self::once())
            ->method('decode')
            ->willReturn([$orderCode, $productCode]);

        $parser = $this->createMock(SemanticParserInterface::class);
        $parser->method('parseProducts')
            ->willReturn([new ExtractedProduct(sku: 'IN000792', rawCodes: [$productCode])]);

        $extractor = new CodeExtractor(
            cropper: $cropper,
            decoder: $decoder,
            semanticParser: $parser,
            orderValidator: new OrderCodeValidator(),
            orderRegion: new BoundingBox(0.40, 0.0, 0.60, 0.50),
            orderDecoder: $orderDecoder,
        );

        $image = new CapturedImage($this->tempImage, 'test', 'image/jpeg', new \DateTimeImmutable());
        $result = $extractor->extract($image, new \DateTimeImmutable('2026-06-15'));

        self::assertSame('2600042', $result->orderNumber);
        self::assertSame('IN000792', $result->products[0]->sku);
    }
}
