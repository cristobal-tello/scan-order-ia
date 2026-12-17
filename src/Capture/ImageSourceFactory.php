<?php

declare(strict_types=1);

namespace ScanOrderIa\Capture;

use Psr\Clock\ClockInterface;
use ScanOrderIa\Capture\Exception\ConfigurationException;

final class ImageSourceFactory
{
    /**
     * Creates an ImageSourceInterface based on configuration file path.
     */
    public static function fromConfigFile(string $configPath, ?string $baseDirectory = null, ?ClockInterface $clock = null): ImageSourceInterface
    {
        if (!file_exists($configPath)) {
            throw new ConfigurationException(sprintf('Devices configuration file not found: %s', $configPath));
        }

        $content = file_get_contents($configPath);
        if ($content === false) {
            throw new ConfigurationException(sprintf('Failed to read devices configuration file: %s', $configPath));
        }

        /** @var mixed $data */
        $data = json_decode($content, true);
        if (!is_array($data)) {
            throw new ConfigurationException(sprintf('Invalid JSON in devices configuration file: %s', $configPath));
        }

        return self::fromConfigArray($data, $baseDirectory, $clock);
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function fromConfigArray(array $config, ?string $baseDirectory = null, ?ClockInterface $clock = null): ImageSourceInterface
    {
        $activeDevice = $config['active_device'] ?? null;
        if (!is_string($activeDevice) || $activeDevice === '') {
            throw new ConfigurationException("Configuration missing or invalid 'active_device' key.");
        }

        /** @var mixed $devices */
        $devices = $config['devices'] ?? null;
        if (!is_array($devices) || !isset($devices[$activeDevice]) || !is_array($devices[$activeDevice])) {
            throw new ConfigurationException(sprintf("Active device '%s' configuration not found in 'devices'.", $activeDevice));
        }

        /** @var array<string, mixed> $deviceConfig */
        $deviceConfig = $devices[$activeDevice];
        $driver = $deviceConfig['driver'] ?? 'filesystem';

        if (!is_string($driver)) {
            throw new ConfigurationException(sprintf("Invalid driver type for device '%s'.", $activeDevice));
        }

        $supportedDrivers = ['filesystem', 'v4l2', 'http_snapshot'];

        if (!in_array($driver, $supportedDrivers, true)) {
            throw new ConfigurationException(sprintf(
                "Unsupported driver '%s' for device '%s'. Supported drivers: %s.",
                $driver,
                $activeDevice,
                implode(', ', $supportedDrivers),
            ));
        }

        if ($driver === 'filesystem') {
            $inputDir = $deviceConfig['input_directory'] ?? null;
            /** @var mixed $extensions */
            $extensions = $deviceConfig['allowed_extensions'] ?? ['jpg', 'jpeg', 'png'];

            if (!is_string($inputDir) || $inputDir === '' || !is_array($extensions)) {
                throw new ConfigurationException(sprintf(
                    "Filesystem device '%s' requires a non-empty 'input_directory'.",
                    $activeDevice,
                ));
            }

            if ($baseDirectory !== null && !str_starts_with($inputDir, '/')) {
                $inputDir = rtrim($baseDirectory, '/') . '/' . ltrim($inputDir, '/');
            }

            /** @var string[] $stringExtensions */
            $stringExtensions = array_map(fn ($ext) => (string)$ext, $extensions);

            return new FilesystemImageSource(
                deviceName: $activeDevice,
                inputDirectory: $inputDir,
                allowedExtensions: $stringExtensions,
                clock: $clock,
            );
        }

        return new CameraImageSource(
            deviceName: $activeDevice,
            config: $deviceConfig,
        );
    }
}
