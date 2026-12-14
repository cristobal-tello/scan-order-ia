<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Unit\Capture;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Capture\BatchImageSourceInterface;
use ScanOrderIa\Capture\CameraImageSource;
use ScanOrderIa\Capture\Exception\CaptureException;
use ScanOrderIa\Capture\FilesystemImageSource;

final class BatchImageSourceTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/batch_test_' . uniqid();
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->tempDir, \RecursiveDirectoryIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            /** @var \SplFileInfo $file */
            foreach ($iterator as $file) {
                $realPath = $file->getRealPath();
                if ($realPath !== false) {
                    if ($file->isDir()) {
                        rmdir($realPath);
                    } else {
                        unlink($realPath);
                    }
                }
            }
            rmdir($this->tempDir);
        }
    }

    public function testListImagesReturnsSortedValidImages(): void
    {
        touch($this->tempDir . '/z_image.jpg');
        touch($this->tempDir . '/a_image.png');
        touch($this->tempDir . '/ignored.txt');

        $source = new FilesystemImageSource('fs', $this->tempDir);
        $images = $source->listImages();

        self::assertCount(2, $images);
        self::assertStringEndsWith('a_image.png', $images[0]);
        self::assertStringEndsWith('z_image.jpg', $images[1]);
    }

    public function testListImagesReturnsEmptyArrayWhenNoValidImages(): void
    {
        touch($this->tempDir . '/text.txt');

        $source = new FilesystemImageSource('fs', $this->tempDir);
        $images = $source->listImages();

        self::assertSame([], $images);
    }

    public function testListImagesThrowsExceptionWhenDirectoryDoesNotExist(): void
    {
        $source = new FilesystemImageSource('fs', $this->tempDir . '/non_existent');

        $this->expectException(CaptureException::class);
        $source->listImages();
    }

    public function testFilesystemImageSourceImplementsBatchInterface(): void
    {
        $source = new FilesystemImageSource('fs', $this->tempDir);
        self::assertInstanceOf(BatchImageSourceInterface::class, $source);
    }

    public function testCameraImageSourceDoesNotImplementBatchInterface(): void
    {
        $camera = new CameraImageSource('cam', ['driver' => 'v4l2']);
        self::assertNotInstanceOf(BatchImageSourceInterface::class, $camera);
    }
}
