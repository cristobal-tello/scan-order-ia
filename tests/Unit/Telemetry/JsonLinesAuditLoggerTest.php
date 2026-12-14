<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Unit\Telemetry;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Telemetry\BarcodeAuditEntry;
use ScanOrderIa\Telemetry\CaptureAuditLog;
use ScanOrderIa\Telemetry\Exception\AuditLogWriteException;
use ScanOrderIa\Telemetry\JsonLinesAuditLogger;
use ScanOrderIa\Telemetry\LoggingConfig;
use ScanOrderIa\Telemetry\NullAuditLogger;
use ScanOrderIa\Telemetry\ProductAuditEntry;
use ScanOrderIa\Telemetry\StageTimings;

final class JsonLinesAuditLoggerTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/scan_log_' . uniqid('', true);
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->tempDir)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->tempDir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            $path = $file->getRealPath();
            if ($path === false) {
                continue;
            }

            $file->isDir() ? rmdir($path) : unlink($path);
        }

        rmdir($this->tempDir);
    }

    public function testWritesOneJsonLinePerEntryAndAppends(): void
    {
        $logPath = $this->tempDir . '/audit.jsonl';
        $logger = new JsonLinesAuditLogger($this->config($logPath));

        $logger->log($this->entry('exec-1', 'sample_001.jpg'));
        $logger->log($this->entry('exec-2', 'sample_002.jpg'));

        self::assertFileExists($logPath);
        $lines = file($logPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertNotFalse($lines);
        self::assertCount(2, $lines);

        foreach ($lines as $line) {
            $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            self::assertArrayHasKey('execution_id', $decoded);
            self::assertArrayHasKey('timings', $decoded);
            self::assertIsBool($decoded['ai_invoked']);
            self::assertIsNumeric($decoded['deterministic_barcode_success_rate']);
        }

        $first = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($first);
        self::assertSame('exec-1', $first['execution_id']);
        self::assertSame('2026-12-14T10:30:00+00:00', $first['timestamp']);
    }

    public function testCreatesLogDirectoryWhenMissing(): void
    {
        $logPath = $this->tempDir . '/nested/deeper/audit.jsonl';
        $logger = new JsonLinesAuditLogger($this->config($logPath));

        $logger->log($this->entry('exec-1', 'sample_001.jpg'));

        self::assertFileExists($logPath);
    }

    public function testKeepsUnicodeReadable(): void
    {
        $logPath = $this->tempDir . '/audit.jsonl';
        $logger = new JsonLinesAuditLogger($this->config($logPath));

        $logger->log($this->entry('exec-1', 'muestra_ñandú.jpg'));

        $contents = file_get_contents($logPath);
        self::assertNotFalse($contents);
        self::assertStringContainsString('muestra_ñandú.jpg', $contents);
        self::assertStringNotContainsString('\\u00f1', $contents);
    }

    public function testOmitsRawCodesWhenConfigured(): void
    {
        $logPath = $this->tempDir . '/audit.jsonl';
        $logger = new JsonLinesAuditLogger($this->config($logPath, includeRawCodes: false));

        $logger->log($this->entry('exec-1', 'sample_001.jpg'));

        $line = trim((string) file_get_contents($logPath));
        $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertArrayHasKey('barcodes', $decoded);
        self::assertIsArray($decoded['barcodes']);
        self::assertArrayNotHasKey('raw_value', $decoded['barcodes'][0]);
    }

    public function testDisabledConfigDoesNotWrite(): void
    {
        $logPath = $this->tempDir . '/audit.jsonl';
        $logger = new JsonLinesAuditLogger($this->config($logPath, enabled: false));

        $logger->log($this->entry('exec-1', 'sample_001.jpg'));

        self::assertFileDoesNotExist($logPath);
    }

    public function testThrowsWhenLogDirectoryCannotBeCreated(): void
    {
        $blocker = $this->tempDir . '/blocker';
        file_put_contents($blocker, 'not a directory');

        $logger = new JsonLinesAuditLogger($this->config($blocker . '/nested/audit.jsonl'));

        $this->expectException(AuditLogWriteException::class);

        $logger->log($this->entry('exec-1', 'sample_001.jpg'));
    }

    public function testNullLoggerDoesNotWrite(): void
    {
        $logPath = $this->tempDir . '/audit.jsonl';
        $logger = new NullAuditLogger();

        $logger->log($this->entry('exec-1', 'sample_001.jpg'));

        self::assertFileDoesNotExist($logPath);
    }

    private function config(
        string $logPath,
        bool $enabled = true,
        bool $includeRawCodes = true,
    ): LoggingConfig {
        return LoggingConfig::fromArray([
            'enabled' => $enabled,
            'channel' => 'jsonl',
            'file_path' => $logPath,
            'include_raw_codes' => $includeRawCodes,
        ]);
    }

    private function entry(string $executionId, string $imageFile): CaptureAuditLog
    {
        return new CaptureAuditLog(
            executionId: $executionId,
            timestamp: new \DateTimeImmutable('2026-12-14 10:30:00', new \DateTimeZone('UTC')),
            imageFile: $imageFile,
            deviceName: 'filesystem',
            orderNumber: '265495312',
            overallStatus: 'valid',
            deterministicBarcodeSuccessRate: 75.0,
            hybridBarcodeSuccessRate: 100.0,
            productSuccessRate: 100.0,
            aiInvoked: true,
            visualFallbackUsed: true,
            barcodes: [
                new BarcodeAuditEntry('products', 'EAN-13', '0730822254878', 'zbarimg'),
            ],
            products: [
                new ProductAuditEntry('0730822254878', 1, 1, 100.0, 66.7, 'matched'),
            ],
            timings: new StageTimings(1.0, 0.0, 0.0, 0.0, 1.0, 3.0, 1.5),
            attributeCompletenessRate: 66.7,
            aiModel: 'gemini-2.5-flash',
            imageWidth: 1200,
            imageHeight: 900,
            imageMimeType: 'image/jpeg',
        );
    }
}
