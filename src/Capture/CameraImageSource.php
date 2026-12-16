<?php

declare(strict_types=1);

namespace ScanOrderIa\Capture;

use ScanOrderIa\Capture\Exception\ConfigurationException;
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
        $driver = $this->config['driver'] ?? null;
        if (!is_string($driver) || $driver === '') {
            throw new ConfigurationException(sprintf("Camera device '%s' is missing a valid 'driver' key.", $this->deviceName));
        }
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
