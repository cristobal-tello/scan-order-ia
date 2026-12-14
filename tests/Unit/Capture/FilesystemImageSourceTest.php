<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Unit\Capture;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Capture\Exception\CaptureException;
use ScanOrderIa\Capture\FilesystemImageSource;

final class FilesystemImageSourceTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $tempDir = sys_get_temp_dir() . '/scan_order_test_' . uniqid();
        mkdir($tempDir, 0777, true);
        $this->tempDir = $tempDir;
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

    public function testCaptureSuccessfullyPicksFirstSortedImage(): void
    {
        touch($this->tempDir . '/b_sample.jpg');
        touch($this->tempDir . '/a_sample.png');
        touch($this->tempDir . '/ignore.txt');

        $source = new FilesystemImageSource('filesystem', $this->tempDir);
        self::assertSame('filesystem', $source->getDeviceName());

        $captured = $source->capture();
        self::assertStringEndsWith('a_sample.png', $captured->path);
        self::assertSame('image/png', $captured->mimeType);
        self::assertSame('filesystem', $captured->deviceName);
    }

    public function testCaptureSpecificImageSuccessfully(): void
    {
        $specificFile = $this->tempDir . '/target.jpg';
        touch($specificFile);

        $source = new FilesystemImageSource('filesystem', $this->tempDir);
        $captured = $source->capture($specificFile);

        self::assertSame(realpath($specificFile), $captured->path);
        self::assertSame('image/jpeg', $captured->mimeType);
    }

    public function testCaptureResolvesBareFilenameInsideInputDirectory(): void
    {
        $specificFile = $this->tempDir . '/sample_001.jpg';
        touch($specificFile);

        $source = new FilesystemImageSource('filesystem', $this->tempDir);
        $captured = $source->capture('sample_001.jpg');

        self::assertSame(realpath($specificFile), $captured->path);
        self::assertSame('image/jpeg', $captured->mimeType);
    }

    public function testBareFilenamePrefersInputDirectoryOverWorkingDirectory(): void
    {
        $inputDir = $this->tempDir . '/input';
        $workingDir = $this->tempDir . '/cwd';
        mkdir($inputDir, 0777, true);
        mkdir($workingDir, 0777, true);
        touch($inputDir . '/sample_001.jpg');
        touch($workingDir . '/sample_001.jpg');

        $previousCwd = getcwd();
        self::assertNotFalse($previousCwd);
        chdir($workingDir);

        try {
            $source = new FilesystemImageSource('filesystem', $inputDir);
            $captured = $source->capture('sample_001.jpg');

            self::assertSame(realpath($inputDir . '/sample_001.jpg'), $captured->path);
        } finally {
            chdir($previousCwd);
        }
    }

    public function testCaptureSpecificImageThrowsExceptionOnNonExistent(): void
    {
        $source = new FilesystemImageSource('filesystem', $this->tempDir);

        $this->expectException(CaptureException::class);
        $source->capture($this->tempDir . '/non_existent.jpg');
    }

    public function testCaptureSpecificImageThrowsExceptionOnDisallowedExtension(): void
    {
        $invalidFile = $this->tempDir . '/target.txt';
        touch($invalidFile);

        $source = new FilesystemImageSource('filesystem', $this->tempDir);

        $this->expectException(CaptureException::class);
        $source->capture($invalidFile);
    }

    public function testCaptureThrowsExceptionOnEmptyDirectory(): void
    {
        $source = new FilesystemImageSource('filesystem', $this->tempDir);

        $this->expectException(CaptureException::class);
        $source->capture();
    }

    public function testCaptureThrowsExceptionOnNonExistentDirectory(): void
    {
        $source = new FilesystemImageSource('filesystem', $this->tempDir . '/non_existent');

        $this->expectException(CaptureException::class);
        $source->capture();
    }
}
