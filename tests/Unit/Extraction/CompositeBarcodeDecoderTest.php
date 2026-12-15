<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Unit\Extraction;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Extraction\BarcodeDecoderInterface;
use ScanOrderIa\Extraction\CompositeBarcodeDecoder;
use ScanOrderIa\Extraction\RawDecodedCode;

final class CompositeBarcodeDecoderTest extends TestCase
{
    public function testMergesCodesFromAllDecoders(): void
    {
        $decoder = new CompositeBarcodeDecoder([
            self::fakeDecoder([new RawDecodedCode('CODE-39', '260456203', 0)]),
            self::fakeDecoder([new RawDecodedCode('DataMatrix', 'IN000792', 0)]),
        ]);

        $codes = $decoder->decode('image.jpg');

        self::assertSame(
            ['CODE-39|260456203', 'DataMatrix|IN000792'],
            array_map(static fn (RawDecodedCode $code): string => $code->symbology . '|' . $code->data, $codes)
        );
    }

    public function testDeduplicatesBySymbologyAndDataKeepingBandDerivedCenterY(): void
    {
        $decoder = new CompositeBarcodeDecoder([
            self::fakeDecoder([new RawDecodedCode('DataMatrix', 'IN000792', 0)]),
            self::fakeDecoder([new RawDecodedCode('DataMatrix', 'IN000792', 640)]),
        ]);

        $codes = $decoder->decode('image.jpg');

        self::assertCount(1, $codes);
        self::assertSame('IN000792', $codes[0]->data);
        self::assertSame(640, $codes[0]->centerY);
    }

    public function testPassesTheImagePathToEveryDecoder(): void
    {
        $first = self::fakeDecoder([]);
        $second = self::fakeDecoder([]);

        (new CompositeBarcodeDecoder([$first, $second]))->decode('/tmp/capture.jpg');

        self::assertSame(['/tmp/capture.jpg'], $first->receivedPaths);
        self::assertSame(['/tmp/capture.jpg'], $second->receivedPaths);
    }

    public function testRejectsEmptyDecoderList(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new CompositeBarcodeDecoder([]);
    }

    /**
     * @param list<RawDecodedCode> $codes
     */
    private static function fakeDecoder(array $codes): RecordingBarcodeDecoder
    {
        return new RecordingBarcodeDecoder($codes);
    }
}

final class RecordingBarcodeDecoder implements BarcodeDecoderInterface
{
    /** @var list<string> */
    public array $receivedPaths = [];

    /**
     * @param list<RawDecodedCode> $codes
     */
    public function __construct(
        private readonly array $codes,
    ) {
    }

    /**
     * @return list<RawDecodedCode>
     */
    public function decode(string $imagePath): array
    {
        $this->receivedPaths[] = $imagePath;

        return $this->codes;
    }
}
