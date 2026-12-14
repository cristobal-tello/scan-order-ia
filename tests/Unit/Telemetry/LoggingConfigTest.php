<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Unit\Telemetry;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Telemetry\Exception\InvalidLoggingConfigException;
use ScanOrderIa\Telemetry\LoggingConfig;

final class LoggingConfigTest extends TestCase
{
    private const REAL_CONFIG = __DIR__ . '/../../../config/logging.json';

    public function testLoadsRealConfigFile(): void
    {
        $config = LoggingConfig::fromFile(self::REAL_CONFIG);

        self::assertTrue($config->enabled);
        self::assertSame('jsonl', $config->channel);
        self::assertSame('var/log/scan_audit.jsonl', $config->filePath);
        self::assertTrue($config->includeRawCodes);
    }

    public function testLoadsValidArray(): void
    {
        $config = LoggingConfig::fromArray([
            'enabled' => false,
            'channel' => 'jsonl',
            'file_path' => 'var/log/test.jsonl',
            'include_raw_codes' => false,
        ]);

        self::assertFalse($config->enabled);
        self::assertSame('var/log/test.jsonl', $config->filePath);
        self::assertFalse($config->includeRawCodes);
    }

    public function testWithFilePathReturnsNewConfig(): void
    {
        $config = LoggingConfig::fromArray([
            'enabled' => true,
            'channel' => 'jsonl',
            'file_path' => 'var/log/test.jsonl',
            'include_raw_codes' => false,
        ]);

        $updated = $config->withFilePath('/tmp/audit.jsonl');

        self::assertSame('/tmp/audit.jsonl', $updated->filePath);
        self::assertTrue($updated->enabled);
        self::assertSame('jsonl', $updated->channel);
        self::assertFalse($updated->includeRawCodes);
        self::assertSame('var/log/test.jsonl', $config->filePath);
    }

    public function testThrowsWhenFileDoesNotExist(): void
    {
        $this->expectException(InvalidLoggingConfigException::class);

        LoggingConfig::fromFile(sys_get_temp_dir() . '/missing-logging-' . uniqid('', true) . '.json');
    }

    public function testThrowsWhenJsonIsCorrupt(): void
    {
        $path = $this->writeTempJson('{invalid-json');

        try {
            $this->expectException(InvalidLoggingConfigException::class);

            LoggingConfig::fromFile($path);
        } finally {
            unlink($path);
        }
    }

    public function testThrowsWhenEnabledIsMissing(): void
    {
        $this->expectException(InvalidLoggingConfigException::class);

        LoggingConfig::fromArray([
            'channel' => 'jsonl',
            'file_path' => 'var/log/test.jsonl',
            'include_raw_codes' => true,
        ]);
    }

    public function testThrowsWhenChannelIsUnsupported(): void
    {
        $this->expectException(InvalidLoggingConfigException::class);

        LoggingConfig::fromArray([
            'enabled' => true,
            'channel' => 'csv',
            'file_path' => 'var/log/test.csv',
            'include_raw_codes' => true,
        ]);
    }

    public function testThrowsWhenFilePathIsNotAString(): void
    {
        $this->expectException(InvalidLoggingConfigException::class);

        LoggingConfig::fromArray([
            'enabled' => true,
            'channel' => 'jsonl',
            'file_path' => 123,
            'include_raw_codes' => true,
        ]);
    }

    public function testThrowsWhenIncludeRawCodesIsNotABoolean(): void
    {
        $this->expectException(InvalidLoggingConfigException::class);

        LoggingConfig::fromArray([
            'enabled' => true,
            'channel' => 'jsonl',
            'file_path' => 'var/log/test.jsonl',
            'include_raw_codes' => 'yes',
        ]);
    }

    private function writeTempJson(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'logging_');
        self::assertNotFalse($path);
        file_put_contents($path, $contents);

        return $path;
    }
}
