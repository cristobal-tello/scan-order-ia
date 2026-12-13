<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Unit\Capture;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Capture\CapturedImage;

final class CapturedImageTest extends TestCase
{
    public function testCapturedImageStoresPropertiesAndValidatesExistence(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'img_');
        self::assertNotFalse($tempFile);
        file_put_contents($tempFile, 'fake image content');

        try {
            $now = new \DateTimeImmutable();
            $captured = new CapturedImage(
                path: $tempFile,
                deviceName: 'test_device',
                mimeType: 'image/jpeg',
                capturedAt: $now,
            );

            self::assertSame($tempFile, $captured->path);
            self::assertSame('test_device', $captured->deviceName);
            self::assertSame('image/jpeg', $captured->mimeType);
            self::assertSame($now, $captured->capturedAt);
        } finally {
            if (file_exists($tempFile)) {
                unlink($tempFile);
            }
        }
    }

    public function testConstructorThrowsExceptionOnNonExistentFile(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CapturedImage(
            path: '/non/existent/path/image.jpg',
            deviceName: 'test_device',
            mimeType: 'image/jpeg',
            capturedAt: new \DateTimeImmutable(),
        );
    }
}
