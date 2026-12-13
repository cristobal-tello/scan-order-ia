<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Integration\Extraction;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Extraction\ZbarBarcodeDecoder;

final class ZbarBarcodeDecoderTest extends TestCase
{
    private const SAMPLE = 'tests/fixtures/samples/sample_001.jpg';

    public function testDecodeDeduplicatesCodesAndAssignsCenterY(): void
    {
        $decoder = new ZbarBarcodeDecoder('zbarimg', 10, 10);
        $codes = $decoder->decode(self::SAMPLE);

        self::assertNotEmpty($codes);

        $keys = [];
        $hasCenterY = false;
        foreach ($codes as $code) {
            $keys[] = $code->symbology . '|' . $code->data;
            $hasCenterY = $hasCenterY || $code->centerY > 0;
        }

        self::assertSame(
            $keys,
            array_values(array_unique($keys)),
            'Codes must be deduplicated by (symbology, data).'
        );
        self::assertTrue($hasCenterY, 'At least one code should have a band-derived centerY.');
    }

    public function testDecodeEmptyImageReturnsEmptyListAndCleansTemporaryFiles(): void
    {
        $decoder = new ZbarBarcodeDecoder('zbarimg', 10, 3);
        $blank = $this->createBlankImage();

        $before = glob(sys_get_temp_dir() . '/band_*') ?: [];

        try {
            $codes = $decoder->decode($blank);
        } finally {
            if (file_exists($blank)) {
                unlink($blank);
            }
        }

        $after = glob(sys_get_temp_dir() . '/band_*') ?: [];

        self::assertSame([], $codes);
        self::assertSame([], array_values(array_diff($after, $before)), 'Temporary band files leaked.');
    }

    private function createBlankImage(): string
    {
        $imagick = new \Imagick();
        $imagick->newImage(300, 300, 'white');
        $imagick->setImageFormat('png');

        $path = sys_get_temp_dir() . '/blank_' . bin2hex(random_bytes(8)) . '.png';
        $imagick->writeImage($path);
        $imagick->destroy();

        return $path;
    }
}
