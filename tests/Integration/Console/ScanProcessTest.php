<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Integration\Console;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Console\ProcessCaptureCommand;
use Symfony\Component\Console\Tester\CommandTester;

final class ScanProcessTest extends TestCase
{
    private const REFERENCE_DATE = '2026-12-15';

    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            $this->removeDirectory($dir);
        }

        $this->tempDirs = [];
    }

    public function testJsonOutputForValidTarget(): void
    {
        $configDir = $this->createTempConfigDir();

        $command = new ProcessCaptureCommand(configDir: $configDir);
        $tester = new CommandTester($command);

        $exitCode = $tester->execute([
            'target' => 'sample_005.jpg',
            '--format' => 'json',
            '--reference-date' => self::REFERENCE_DATE,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(0, $exitCode);
        self::assertSame('', $tester->getErrorOutput());

        $decoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('sample_005.jpg', $decoded['image_file']);
        self::assertSame('269695803', $decoded['order_number']);
        self::assertTrue($decoded['is_success']);
        self::assertSame('valid', $decoded['status']);
        self::assertSame([], $decoded['discrepancies']);

        $logLines = file($configDir . '/audit.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertNotFalse($logLines);
        self::assertCount(1, $logLines);
    }

    public function testBatchModeProcessesAllSamplesAndWritesAuditLog(): void
    {
        $configDir = $this->createTempConfigDir();

        $command = new ProcessCaptureCommand(configDir: $configDir);
        $tester = new CommandTester($command);

        $exitCode = $tester->execute([
            '--format' => 'json',
            '--reference-date' => self::REFERENCE_DATE,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(1, $exitCode);

        $decoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertCount(25, $decoded);

        $statuses = array_map(static fn (array $entry): string => (string) $entry['status'], $decoded);
        self::assertSame(13, count(array_filter($statuses, static fn (string $status): bool => $status === 'valid')));
        self::assertSame(12, count(array_filter($statuses, static fn (string $status): bool => $status === 'invalid')));

        $logLines = file($configDir . '/audit.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertNotFalse($logLines);
        self::assertCount(25, $logLines);

        foreach ($logLines as $line) {
            $entry = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($entry);
            self::assertArrayHasKey('execution_id', $entry);
        }
    }

    private function createTempConfigDir(?string $inputDirectory = null): string
    {
        $dir = sys_get_temp_dir() . '/scan_cli_' . uniqid('', true);
        mkdir($dir, 0777, true);
        $this->tempDirs[] = $dir;

        $devices = json_decode(
            (string) file_get_contents(__DIR__ . '/../../../config/devices.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        self::assertIsArray($devices);
        $devices['devices']['filesystem']['input_directory'] = $inputDirectory ?? __DIR__ . '/../../fixtures/samples';
        file_put_contents($dir . '/devices.json', json_encode($devices, JSON_THROW_ON_ERROR));

        copy(__DIR__ . '/../../../config/extraction.json', $dir . '/extraction.json');

        file_put_contents($dir . '/logging.json', json_encode([
            'enabled' => true,
            'channel' => 'jsonl',
            'file_path' => $dir . '/audit.jsonl',
            'include_raw_codes' => true,
        ], JSON_THROW_ON_ERROR));

        copy(__DIR__ . '/../../fixtures/orders.json', $dir . '/orders.json');

        return $dir;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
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

        rmdir($dir);
    }
}
