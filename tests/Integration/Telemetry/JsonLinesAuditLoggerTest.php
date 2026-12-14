<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Integration\Telemetry;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Capture\CapturedImage;
use ScanOrderIa\Extraction\ExtractionResult;
use ScanOrderIa\Extraction\RawDecodedCode;
use ScanOrderIa\Telemetry\CaptureAuditLogFactory;
use ScanOrderIa\Telemetry\JsonLinesAuditLogger;
use ScanOrderIa\Telemetry\LoggingConfig;
use ScanOrderIa\Telemetry\StageTimings;
use ScanOrderIa\Validation\ValidationReport;

final class JsonLinesAuditLoggerTest extends TestCase
{
    private const SAMPLE = __DIR__ . '/../../fixtures/samples/sample_001.jpg';

    private string $tempDir;
    private string $logPath;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/scan_audit_integration_' . uniqid('', true);
        mkdir($this->tempDir, 0777, true);
        $this->logPath = $this->tempDir . '/scan_audit.jsonl';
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

    public function testSixCapturesProduceSixValidJsonLinesWithOneFailure(): void
    {
        $config = LoggingConfig::fromArray([
            'enabled' => true,
            'channel' => 'jsonl',
            'file_path' => $this->logPath,
            'include_raw_codes' => true,
        ]);

        $logger = new JsonLinesAuditLogger($config);
        $factory = new CaptureAuditLogFactory();
        $timings = new StageTimings(1.0, 0.0, 0.0, 0.0, 1.0, 3.0, 1.5);

        $image = new CapturedImage(
            path: self::SAMPLE,
            deviceName: 'filesystem',
            mimeType: 'image/jpeg',
            capturedAt: new \DateTimeImmutable(),
        );

        for ($i = 1; $i <= 6; $i++) {
            if ($i === 4) {
                $logger->log($factory->create($image, null, null, $timings, 'No order code found'));

                continue;
            }

            $orderNumber = sprintf('26000000%d', $i);
            $extraction = new ExtractionResult(
                orderNumber: $orderNumber,
                rawOrderCode: new RawDecodedCode('CODE-39', $orderNumber),
                products: [],
                extractedAt: new \DateTimeImmutable(),
            );
            $validation = new ValidationReport(
                orderNumber: $orderNumber,
                extractedProducts: [],
                discrepancies: [],
                validatedAt: new \DateTimeImmutable(),
                expectedUnits: 0,
                matchedUnits: 0,
            );

            $logger->log($factory->create($image, $extraction, $validation, $timings, null));
        }

        $lines = file($this->logPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertNotFalse($lines);
        self::assertCount(6, $lines);

        $failedEntries = 0;
        foreach ($lines as $line) {
            $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            self::assertArrayHasKey('execution_id', $decoded);

            if ($decoded['overall_status'] === 'extraction_failed') {
                $failedEntries++;
                self::assertNull($decoded['order_number']);
                self::assertEquals(0.0, $decoded['deterministic_barcode_success_rate']);
            }
        }

        self::assertSame(1, $failedEntries);
    }
}
