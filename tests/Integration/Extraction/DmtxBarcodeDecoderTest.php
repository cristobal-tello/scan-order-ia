<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Integration\Extraction;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Extraction\DmtxBarcodeDecoder;
use ScanOrderIa\Extraction\Exception\DecoderExecutionException;
use ScanOrderIa\Extraction\RawDecodedCode;

/**
 * Exercises the real dmtxread binary (libdmtx) inside Docker.
 */
final class DmtxBarcodeDecoderTest extends TestCase
{
    private const SAMPLES_DIR = 'tests/fixtures/samples';

    /** Letters/bytes that libdmtx emits as the FNC1 separator inside GS1 Data Matrix payloads. */
    private const GS = "\x1D";

    public function testDecodesGs1DataMatrixFromSample005(): void
    {
        $codes = $this->decoder()->decode(self::SAMPLES_DIR . '/sample_005.jpg');

        self::assertCount(1, $codes);
        self::assertSame('DataMatrix', $codes[0]->symbology);
        self::assertSame(
            '0100888290921713' . '11260901' . '17310901' . '10J0041K61Q0' . self::GS . '8014733905G4EK',
            $codes[0]->data
        );
    }

    public function testDecodesBothDataMatrixCodesFromSample006(): void
    {
        $codes = $this->decoder()->decode(self::SAMPLES_DIR . '/sample_006.jpg');

        self::assertCount(2, $codes);

        $values = array_map(static fn (RawDecodedCode $code): string => $code->data, $codes);
        sort($values);

        self::assertSame($values, array_values(array_unique($values)));
        self::assertStringContainsString('0100888290752850', $values[0]);
        self::assertStringContainsString('0100888290753383', $values[1]);
    }

    public function testDeduplicatesRepeatedReadsFromSameImage(): void
    {
        $codes = $this->decoder()->decode(self::SAMPLES_DIR . '/sample_002.jpg');

        self::assertCount(1, $codes);
        self::assertSame('DataMatrix', $codes[0]->symbology);
        self::assertSame('IN000792', $codes[0]->data);
    }

    public function testBlankImageReturnsEmptyList(): void
    {
        $blank = $this->createBlankImage();

        try {
            $codes = $this->decoder()->decode($blank);
        } finally {
            if (file_exists($blank)) {
                unlink($blank);
            }
        }

        self::assertSame([], $codes);
    }

    public function testUnreadableFileThrowsDecoderExecutionException(): void
    {
        $this->expectException(DecoderExecutionException::class);
        $this->expectExceptionMessage('dmtxread failed');

        $this->decoder()->decode('/tmp/does-not-exist-' . bin2hex(random_bytes(4)) . '.jpg');
    }

    private function decoder(): DmtxBarcodeDecoder
    {
        return new DmtxBarcodeDecoder('dmtxread', 90, 64);
    }

    private function createBlankImage(): string
    {
        $imagick = new \Imagick();
        $imagick->newImage(400, 400, 'white');
        $imagick->setImageFormat('png');

        $path = sys_get_temp_dir() . '/blank_dmtx_' . bin2hex(random_bytes(8)) . '.png';
        $imagick->writeImage($path);
        $imagick->destroy();

        return $path;
    }
}
