<?php

declare(strict_types=1);

namespace ScanOrderIa\Telemetry;

use ScanOrderIa\Telemetry\Exception\InvalidLoggingConfigException;

final class LoggingConfig
{
    private function __construct(
        public readonly bool $enabled,
        public readonly string $channel,
        public readonly string $filePath,
        public readonly bool $includeRawCodes,
    ) {
    }

    public static function fromFile(string $path): self
    {
        if (!is_file($path)) {
            throw new InvalidLoggingConfigException(sprintf('Logging config file not found: %s', $path));
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new InvalidLoggingConfigException(sprintf('Cannot read logging config file: %s', $path));
        }

        try {
            $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidLoggingConfigException(
                sprintf('Invalid JSON in logging config file: %s', $path),
                0,
                $e
            );
        }

        if (!is_array($data)) {
            throw new InvalidLoggingConfigException(sprintf('Logging config must be a JSON object: %s', $path));
        }

        /** @var array<string, mixed> $data */
        return self::fromArray($data);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $enabled = $data['enabled'] ?? null;
        if (!is_bool($enabled)) {
            throw new InvalidLoggingConfigException('Logging config key "enabled" must be a boolean.');
        }

        $channel = $data['channel'] ?? null;
        if (!is_string($channel) || trim($channel) === '') {
            throw new InvalidLoggingConfigException('Logging config key "channel" must be a non-empty string.');
        }

        if ($channel !== 'jsonl') {
            throw new InvalidLoggingConfigException(sprintf(
                'Unsupported logging channel "%s". Only "jsonl" is supported.',
                $channel
            ));
        }

        $filePath = $data['file_path'] ?? null;
        if (!is_string($filePath) || trim($filePath) === '') {
            throw new InvalidLoggingConfigException('Logging config key "file_path" must be a non-empty string.');
        }

        $includeRawCodes = $data['include_raw_codes'] ?? null;
        if (!is_bool($includeRawCodes)) {
            throw new InvalidLoggingConfigException('Logging config key "include_raw_codes" must be a boolean.');
        }

        return new self($enabled, $channel, $filePath, $includeRawCodes);
    }

    public function withFilePath(string $filePath): self
    {
        return new self($this->enabled, $this->channel, $filePath, $this->includeRawCodes);
    }
}
