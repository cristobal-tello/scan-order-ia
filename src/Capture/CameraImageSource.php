<?php

declare(strict_types=1);

namespace ScanOrderIa\Capture;

use ScanOrderIa\Capture\Exception\DeviceNotAvailableException;

final class CameraImageSource implements ImageSourceInterface
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly string $deviceName,
        private readonly array $config,
    ) {
    }

    public function getDeviceName(): string
    {
        return $this->deviceName;
    }

    public function listImages(): array
    {
        return [];
    }

    public function capture(?string $imagePath = null): CapturedImage
    {
        $driver = $this->config['driver'] ?? 'unknown';
        throw new DeviceNotAvailableException(sprintf(
            "Camera device '%s' with driver '%s' is not available or hardware is not connected.",
            $this->deviceName,
            is_string($driver) ? $driver : 'unknown'
        ));
    }
}
