<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Integration\Capture;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Capture\FilesystemImageSource;

final class FilesystemCaptureRegressionTest extends TestCase
{
    private const SAMPLES_DIR = __DIR__ . '/../../fixtures/samples';

    private const EXPECTED_SAMPLES = [
        'sample_001.jpg',
        'sample_002.jpg',
        'sample_003.jpg',
        'sample_004.jpg',
        'sample_005.jpg',
        'sample_006.jpg',
        'sample_007.jpg',
        'sample_008.jpg',
        'sample_009.jpg',
    ];

    public function testAllSampleFixturesExist(): void
    {
        foreach (self::EXPECTED_SAMPLES as $filename) {
            $path = self::SAMPLES_DIR . '/' . $filename;
            self::assertFileExists($path, sprintf('Fixture sample missing: %s', $path));
        }
    }

    /**
     * @dataProvider sampleProvider
     */
    public function testCaptureSpecificSampleReturnsValidCapturedImage(string $filename): void
    {
        $source = new FilesystemImageSource(
            deviceName: 'filesystem',
            inputDirectory: self::SAMPLES_DIR,
        );

        $imagePath = self::SAMPLES_DIR . '/' . $filename;
        $captured = $source->capture($imagePath);

        self::assertNotEmpty($captured->path);
        self::assertTrue(
            str_starts_with($captured->path, '/'),
            sprintf('Path should be absolute, got: %s', $captured->path)
        );
        self::assertFileExists($captured->path);
        self::assertSame('image/jpeg', $captured->mimeType);
        self::assertSame('filesystem', $captured->deviceName);
        self::assertInstanceOf(\DateTimeImmutable::class, $captured->capturedAt);
    }

    public function testCaptureDirectoryPicksFirstSortedSample(): void
    {
        $source = new FilesystemImageSource(
            deviceName: 'filesystem',
            inputDirectory: self::SAMPLES_DIR,
        );

        $captured = $source->capture();

        self::assertStringEndsWith('sample_001.jpg', $captured->path);
        self::assertSame('image/jpeg', $captured->mimeType);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function sampleProvider(): array
    {
        $cases = [];
        foreach (self::EXPECTED_SAMPLES as $filename) {
            $cases[$filename] = [$filename];
        }
        return $cases;
    }
}
