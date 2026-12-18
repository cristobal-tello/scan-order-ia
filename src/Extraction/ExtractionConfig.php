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

    public readonly int $decoderTimeoutSeconds;

    /** @var list<string> Enabled product symbology names */
    public readonly array $enabledProductSymbologies;

    /**
     * @param array<string, mixed> $data
     */
    private function __construct(array $data)
    {
        $this->orderRegionX = $this->floatInRange($data, 'order_region.x', 0.0, 1.0);
        $this->orderRegionY = $this->floatInRange($data, 'order_region.y', 0.0, 1.0);
        $this->orderRegionWidth = $this->floatInRange($data, 'order_region.width', 0.0, 1.0);
        $this->orderRegionHeight = $this->floatInRange($data, 'order_region.height', 0.0, 1.0);

        if ($this->orderRegionWidth <= 0.0) {
            throw new InvalidConfigException('Config key "order_region.width" must be greater than 0.');
        }
        if ($this->orderRegionHeight <= 0.0) {
            throw new InvalidConfigException('Config key "order_region.height" must be greater than 0.');
        }
        if (($this->orderRegionX + $this->orderRegionWidth) > 1.0) {
            throw new InvalidConfigException(sprintf('order_region.x (%.2f) + order_region.width (%.2f) exceeds 1.0.', $this->orderRegionX, $this->orderRegionWidth));
        }
        if (($this->orderRegionY + $this->orderRegionHeight) > 1.0) {
            throw new InvalidConfigException(sprintf('order_region.y (%.2f) + order_region.height (%.2f) exceeds 1.0.', $this->orderRegionY, $this->orderRegionHeight));
        }

        $this->orderBarcodeSymbology = $this->validSymbology($data, 'order_barcode.symbology');
        $this->yearPrefixDigits = $this->positiveInt($data, 'order_barcode.year_prefix_digits');
        $this->transitionDays = $this->nonNegativeInt($data, 'order_barcode.transition_days_into_new_year');

        $this->enabledProductSymbologies = $this->parseProductSymbologies($data);

        $this->decoderTimeoutSeconds = $this->positiveInt($data, 'decoder.timeout_seconds');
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
    private function validSymbology(array $data, string $dotPath): string
    {
        $value = $this->nonEmptyString($data, $dotPath);
        $valid = Symbology::allFormats();

        if (!in_array($value, $valid, true)) {
            throw new InvalidConfigException(
                sprintf('Config key "%s" must be a valid symbology (%s), got "%s".', $dotPath, implode(', ', $valid), $value)
            );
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
     * @return list<string>
     */
    private function parseProductSymbologies(array $data): array
    {
        $allProduct = Symbology::productFormats();

        if (!array_key_exists('product_symbologies', $data)) {
            return $allProduct;
        }

        $map = $data['product_symbologies'];
        if (!is_array($map)) {
            throw new InvalidConfigException('Config key "product_symbologies" must be an object.');
        }

        $mapKeys = array_keys($map);
        sort($mapKeys);
        $expectedKeys = $allProduct;
        sort($expectedKeys);

        if ($mapKeys !== $expectedKeys) {
            $missing = array_diff($allProduct, $mapKeys);
            $unknown = array_diff($mapKeys, $allProduct);
            $parts = [];
            if ($missing !== []) {
                $parts[] = sprintf('missing: %s', implode(', ', $missing));
            }
            if ($unknown !== []) {
                $parts[] = sprintf('unknown: %s', implode(', ', array_map('strval', $unknown)));
            }
            throw new InvalidConfigException(sprintf(
                'product_symbologies must list all product symbologies (%s). %s',
                implode(', ', $allProduct),
                implode('; ', $parts),
            ));
        }

        foreach ($map as $name => $enabled) {
            if (!is_bool($enabled)) {
                throw new InvalidConfigException(sprintf(
                    'Config key "product_symbologies.%s" must be a boolean.',
                    (string) $name,
                ));
            }
        }

        $enabled = [];
        foreach ($allProduct as $symbology) {
            if ($map[$symbology] === true) {
                $enabled[] = $symbology;
            }
        }

        if ($enabled === []) {
            throw new InvalidConfigException('At least one product symbology must be enabled in product_symbologies.');
        }

        return $enabled;
    }
}
