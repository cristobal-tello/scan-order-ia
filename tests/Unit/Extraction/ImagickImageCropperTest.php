<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Unit\Extraction;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Extraction\BoundingBox;
use ScanOrderIa\Extraction\ImagickImageCropper;

final class ImagickImageCropperTest extends TestCase
{
    private ImagickImageCropper $cropper;
    private string $testImage;

    protected function setUp(): void
    {
        $this->cropper = new ImagickImageCropper();

        // Create a 1000x1000 test image
        $imagick = new \Imagick();
        $imagick->newImage(1000, 1000, 'white');
        $imagick->setImageFormat('png');
        $this->testImage = tempnam(sys_get_temp_dir(), 'test_img_') . '.png';
        $imagick->writeImage($this->testImage);
        $imagick->destroy();
    }

    protected function tearDown(): void
    {
        if (file_exists($this->testImage)) {
            unlink($this->testImage);
        }
    }

    public function testCropProducesCorrectDimensions(): void
    {
        $region = new BoundingBox(0.40, 0.0, 0.60, 0.50);
        $cropped = $this->cropper->crop($this->testImage, $region);

        try {
            self::assertFileExists($cropped);
            $imagick = new \Imagick($cropped);
            self::assertSame(600, $imagick->getImageWidth());
            self::assertSame(500, $imagick->getImageHeight());
            $imagick->destroy();
        } finally {
            if (file_exists($cropped)) {
                unlink($cropped);
            }
        }
    }

    public function testCropLeavesNoTemporaryFiles(): void
    {
        $before = glob(sys_get_temp_dir() . '/crop_*') ?: [];

        $cropped = $this->cropper->crop($this->testImage, new BoundingBox(0.40, 0.0, 0.60, 0.50));

        try {
            self::assertFileExists($cropped);
        } finally {
            if (file_exists($cropped)) {
                unlink($cropped);
            }
        }

        $after = glob(sys_get_temp_dir() . '/crop_*') ?: [];

        self::assertSame([], array_values(array_diff($after, $before)), 'Temporary crop files leaked.');
    }

    public function testCropFullImage(): void
    {
        $region = new BoundingBox(0.0, 0.0, 1.0, 1.0);
        $cropped = $this->cropper->crop($this->testImage, $region);

        try {
            $imagick = new \Imagick($cropped);
            self::assertSame(1000, $imagick->getImageWidth());
            self::assertSame(1000, $imagick->getImageHeight());
            $imagick->destroy();
        } finally {
            if (file_exists($cropped)) {
                unlink($cropped);
            }
        }
    }
}
