<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

use ScanOrderIa\Extraction\Exception\InvalidConfigException;

final class ExtractionConfig
{
    public readonly float $orderRegionX;
    public readonly float $orderRegionY;
    public readonly float $orderRegionWidth;
    public readonly float $orderRegionHeight;

    public readonly string $orderBarcodeSymbology;
    public readonly int $yearPrefixDigits;
    public readonly int $transitionDays;

    public readonly string $decoderBinary;
    public readonly int $decoderTimeoutSeconds;
    public readonly int $decoderBands;
    public readonly string $decoderDataMatrixBinary;
    public readonly int $decoderDataMatrixTimeoutSeconds;
    public readonly int $decoderDataMatrixScanGap;

    public readonly string $aiProvider;
    public readonly string $aiModel;
    public readonly string $aiProject;
    public readonly string $aiLocation;
    public readonly bool $aiEnabled;
    public readonly bool $aiFallbackOnly;
    public readonly float $aiTemperature;
    public readonly int $aiTimeoutSeconds;

    /**
     * @param array<string, mixed> $data
     */
    private function __construct(array $data)
    {
        $this->orderRegionX = $this->floatInRange($data, 'order_region.x', 0.0, 1.0);
        $this->orderRegionY = $this->floatInRange($data, 'order_region.y', 0.0, 1.0);
        $this->orderRegionWidth = $this->floatInRange($data, 'order_region.width', 0.0, 1.0);
        $this->orderRegionHeight = $this->floatInRange($data, 'order_region.height', 0.0, 1.0);

        $this->orderBarcodeSymbology = $this->nonEmptyString($data, 'order_barcode.symbology');
        $this->yearPrefixDigits = $this->positiveInt($data, 'order_barcode.year_prefix_digits');
        $this->transitionDays = $this->nonNegativeInt($data, 'order_barcode.transition_days_into_new_year');

        $this->decoderBinary = $this->nonEmptyString($data, 'decoder.binary');
        $this->decoderTimeoutSeconds = $this->positiveInt($data, 'decoder.timeout_seconds');
        $this->decoderBands = $this->positiveInt($data, 'decoder.bands');
        $this->decoderDataMatrixBinary = $this->nonEmptyString($data, 'decoder.data_matrix_binary');
        $this->decoderDataMatrixTimeoutSeconds = $this->positiveInt($data, 'decoder.data_matrix_timeout_seconds');
        $this->decoderDataMatrixScanGap = $this->positiveInt($data, 'decoder.data_matrix_scan_gap');

        $this->aiProvider = $this->nonEmptyString($data, 'ai.provider');
        $this->aiModel = $this->nonEmptyString($data, 'ai.model');
        $this->aiProject = $this->optionalString($data, 'ai.project', '');
        $this->aiLocation = $this->optionalString($data, 'ai.location', 'global');
        $this->aiEnabled = $this->optionalBool($data, 'ai.enabled', true);
        $this->aiFallbackOnly = $this->strictBool($data, 'ai.fallback_only');
        $this->aiTemperature = $this->floatInRange($data, 'ai.temperature', 0.0, 2.0);
        $this->aiTimeoutSeconds = $this->positiveInt($data, 'ai.timeout_seconds');
    }

    public static function fromFile(string $path): self
    {
        if (!is_file($path)) {
            throw new InvalidConfigException(sprintf('Config file not found: %s', $path));
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new InvalidConfigException(sprintf('Cannot read config file: %s', $path));
        }

        $data = json_decode($contents, true);
        if (!is_array($data)) {
            throw new InvalidConfigException(sprintf('Invalid JSON in config file: %s', $path));
        }

        /** @var array<string, mixed> $data */
        return self::fromArray($data);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self($data);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function resolve(array $data, string $dotPath): mixed
    {
        $keys = explode('.', $dotPath);
        $current = $data;

        foreach ($keys as $key) {
            if (!is_array($current) || !array_key_exists($key, $current)) {
                throw new InvalidConfigException(sprintf('Missing config key: %s', $dotPath));
            }
            $current = $current[$key];
        }

        return $current;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function floatInRange(array $data, string $dotPath, float $min, float $max): float
    {
        $value = $this->resolve($data, $dotPath);

        if (!is_int($value) && !is_float($value)) {
            throw new InvalidConfigException(sprintf('Config key "%s" must be a number, got %s.', $dotPath, get_debug_type($value)));
        }

        $floatValue = (float) $value;

        if ($floatValue < $min || $floatValue > $max) {
            throw new InvalidConfigException(sprintf('Config key "%s" must be in range [%.1f, %.1f], got %s.', $dotPath, $min, $max, (string) $floatValue));
        }

        return $floatValue;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function nonEmptyString(array $data, string $dotPath): string
    {
        $value = $this->resolve($data, $dotPath);

        if (!is_string($value) || trim($value) === '') {
            throw new InvalidConfigException(sprintf('Config key "%s" must be a non-empty string.', $dotPath));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function optionalString(array $data, string $dotPath, string $default): string
    {
        $keys = explode('.', $dotPath);
        $current = $data;

        foreach ($keys as $key) {
            if (!is_array($current) || !array_key_exists($key, $current)) {
                return $default;
            }
            $current = $current[$key];
        }

        if ($current === null) {
            return $default;
        }

        if (!is_string($current)) {
            throw new InvalidConfigException(sprintf('Config key "%s" must be a string, got %s.', $dotPath, get_debug_type($current)));
        }

        return trim($current);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function positiveInt(array $data, string $dotPath): int
    {
        $value = $this->resolve($data, $dotPath);

        if (!is_int($value) || $value <= 0) {
            throw new InvalidConfigException(sprintf('Config key "%s" must be a positive integer, got %s.', $dotPath, var_export($value, true)));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function nonNegativeInt(array $data, string $dotPath): int
    {
        $value = $this->resolve($data, $dotPath);

        if (!is_int($value) || $value < 0) {
            throw new InvalidConfigException(sprintf('Config key "%s" must be a non-negative integer, got %s.', $dotPath, var_export($value, true)));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function strictBool(array $data, string $dotPath): bool
    {
        $value = $this->resolve($data, $dotPath);

        if (!is_bool($value)) {
            throw new InvalidConfigException(sprintf('Config key "%s" must be a boolean, got %s.', $dotPath, get_debug_type($value)));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function optionalBool(array $data, string $dotPath, bool $default): bool
    {
        $keys = explode('.', $dotPath);
        $current = $data;

        foreach ($keys as $key) {
            if (!is_array($current) || !array_key_exists($key, $current)) {
                return $default;
            }
            $current = $current[$key];
        }

        if (!is_bool($current)) {
            throw new InvalidConfigException(sprintf('Config key "%s" must be a boolean, got %s.', $dotPath, get_debug_type($current)));
        }

        return $current;
    }
}
