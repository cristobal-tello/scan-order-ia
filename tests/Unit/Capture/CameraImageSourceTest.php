<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Unit\Capture;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Capture\CameraImageSource;
use ScanOrderIa\Capture\Exception\DeviceNotAvailableException;

final class CameraImageSourceTest extends TestCase
{
    public function testCaptureThrowsDeviceNotAvailableException(): void
    {
        $source = new CameraImageSource('usb_camera', ['driver' => 'v4l2']);
        self::assertSame('usb_camera', $source->getDeviceName());

        $this->expectException(DeviceNotAvailableException::class);
        $source->capture();
    }
}
