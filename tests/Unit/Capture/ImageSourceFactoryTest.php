<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Unit\Capture;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Capture\CameraImageSource;
use ScanOrderIa\Capture\Exception\ConfigurationException;
use ScanOrderIa\Capture\FilesystemImageSource;
use ScanOrderIa\Capture\ImageSourceFactory;

final class ImageSourceFactoryTest extends TestCase
{
    public function testFromConfigArrayCreatesFilesystemSourceWhenActive(): void
    {
        $config = [
            'active_device' => 'filesystem',
            'devices' => [
                'filesystem' => [
                    'driver' => 'filesystem',
                    'input_directory' => 'tests/fixtures/samples',
                ],
            ],
        ];

        $source = ImageSourceFactory::fromConfigArray($config);
        self::assertInstanceOf(FilesystemImageSource::class, $source);
        self::assertSame('filesystem', $source->getDeviceName());
    }

    public function testFromConfigArrayCreatesCameraSourceWhenActive(): void
    {
        $config = [
            'active_device' => 'usb_camera',
            'devices' => [
                'usb_camera' => [
                    'driver' => 'v4l2',
                    'device_path' => '/dev/video0',
                ],
            ],
        ];

        $source = ImageSourceFactory::fromConfigArray($config);
        self::assertInstanceOf(CameraImageSource::class, $source);
        self::assertSame('usb_camera', $source->getDeviceName());
    }

    public function testRelativeInputDirectoryIsResolvedAgainstBaseDirectory(): void
    {
        $baseDir = sys_get_temp_dir() . '/scan_factory_' . uniqid('', true);
        mkdir($baseDir . '/samples', 0777, true);
        touch($baseDir . '/samples/sample_001.jpg');

        try {
            $config = [
                'active_device' => 'filesystem',
                'devices' => [
                    'filesystem' => [
                        'driver' => 'filesystem',
                        'input_directory' => 'samples',
                    ],
                ],
            ];

            $source = ImageSourceFactory::fromConfigArray($config, $baseDir);
            $captured = $source->capture('sample_001.jpg');

            self::assertSame(realpath($baseDir . '/samples/sample_001.jpg'), $captured->path);
        } finally {
            unlink($baseDir . '/samples/sample_001.jpg');
            rmdir($baseDir . '/samples');
            rmdir($baseDir);
        }
    }

    public function testFromConfigFileLoadsAndCreatesSource(): void
    {
        $source = ImageSourceFactory::fromConfigFile('config/devices.json');
        self::assertInstanceOf(FilesystemImageSource::class, $source);
        self::assertSame('filesystem', $source->getDeviceName());
    }

    public function testFromConfigFileThrowsExceptionOnMissingFile(): void
    {
        $this->expectException(ConfigurationException::class);
        ImageSourceFactory::fromConfigFile('config/non_existent.json');
    }

    public function testFromConfigArrayThrowsExceptionOnMissingActiveDevice(): void
    {
        $this->expectException(ConfigurationException::class);
        ImageSourceFactory::fromConfigArray(['devices' => []]);
    }

    public function testFromConfigArrayThrowsExceptionOnUnknownActiveDevice(): void
    {
        $this->expectException(ConfigurationException::class);
        ImageSourceFactory::fromConfigArray([
            'active_device' => 'unknown',
            'devices' => ['filesystem' => ['driver' => 'filesystem']],
        ]);
    }
}
