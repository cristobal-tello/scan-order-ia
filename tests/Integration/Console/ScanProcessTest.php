<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Integration\Console;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Console\ProcessCaptureCommand;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;

final class ScanProcessTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            $this->removeDirectory($dir);
        }

        $this->tempDirs = [];
    }

    public function testCommandInvalidFormatReturnsInvalidCode(): void
    {
        $command = new ProcessCaptureCommand();
        $tester = new CommandTester($command);

        $exitCode = $tester->execute([
            'target' => 'tests/fixtures/samples/sample_001.jpg',
            '--format' => 'xml',
        ], ['capture_stderr_separately' => true]);

        self::assertSame(2, $exitCode);
        self::assertSame('', $tester->getDisplay());
        self::assertStringContainsString('Invalid format', $tester->getErrorOutput());
    }

    public function testCommandMissingApiKeyReturnsInvalidCodeAndWritesToStderr(): void
    {
        $origKey = getenv('GEMINI_API_KEY');
        putenv('GEMINI_API_KEY=');

        try {
            $command = new ProcessCaptureCommand();
            $tester = new CommandTester($command);

            $exitCode = $tester->execute([
                'target' => 'tests/fixtures/samples/sample_001.jpg',
                '--format' => 'table',
            ], ['capture_stderr_separately' => true]);

            self::assertSame(2, $exitCode);
            self::assertSame('', $tester->getDisplay());
            self::assertStringContainsString('GEMINI_API_KEY', $tester->getErrorOutput());
        } finally {
            $this->restoreApiKey($origKey);
        }
    }

    public function testJsonConfigurationErrorReturnsInvalidCodeAndJsonOnStdout(): void
    {
        $configDir = $this->createTempConfigDir();

        // AI enabled is what makes the API key mandatory.
        $extractionPath = $configDir . '/extraction.json';
        $extraction = json_decode(
            (string) file_get_contents($extractionPath),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        self::assertIsArray($extraction);
        $extraction['ai']['enabled'] = true;
        file_put_contents($extractionPath, json_encode($extraction, JSON_THROW_ON_ERROR));

        $origKey = getenv('GEMINI_API_KEY');
        putenv('GEMINI_API_KEY=');

        try {
            $command = new ProcessCaptureCommand();
            $tester = new CommandTester($command);

            $exitCode = $tester->execute([
                'target' => 'sample_001.jpg',
                '--format' => 'json',
                '--config-dir' => $configDir,
            ], ['capture_stderr_separately' => true]);

            self::assertSame(2, $exitCode);

            $decoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            self::assertNull($decoded['image_file']);
            self::assertFalse($decoded['is_success']);
            self::assertSame('configuration_error', $decoded['status']);
            self::assertStringContainsString('GEMINI_API_KEY', (string) $decoded['error_message']);
            self::assertStringContainsString('GEMINI_API_KEY', $tester->getErrorOutput());
        } finally {
            $this->restoreApiKey($origKey);
        }
    }

    public function testJsonOutputForValidTargetUsingOfflineFallback(): void
    {
        $configDir = $this->createTempConfigDir();
        $origKey = $this->useTestApiKey();

        try {
            $command = new ProcessCaptureCommand();
            $tester = new CommandTester($command);

            $exitCode = $tester->execute([
                'target' => 'sample_005.jpg',
                '--format' => 'json',
                '--config-dir' => $configDir,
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
        } finally {
            $this->restoreApiKey($origKey);
        }
    }

    public function testOfflineModeDoesNotRequireApiKey(): void
    {
        $configDir = $this->createTempConfigDir();
        $origKey = getenv('GEMINI_API_KEY');
        putenv('GEMINI_API_KEY=');

        try {
            $command = new ProcessCaptureCommand();
            $tester = new CommandTester($command);

            $exitCode = $tester->execute([
                'target' => 'sample_005.jpg',
                '--format' => 'json',
                '--config-dir' => $configDir,
            ], ['capture_stderr_separately' => true]);

            self::assertSame(0, $exitCode);
            self::assertSame('', $tester->getErrorOutput());

            $decoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            self::assertSame('valid', $decoded['status']);
            self::assertFalse($decoded['ai_invoked']);
        } finally {
            $this->restoreApiKey($origKey);
        }
    }

    public function testBatchModeWritesAuditLinesAndReturnsFailureWhenAnyTargetFails(): void
    {
        $configDir = $this->createTempConfigDir();
        $origKey = $this->useTestApiKey();

        try {
            $command = new ProcessCaptureCommand();
            $tester = new CommandTester($command);

            $exitCode = $tester->execute([
                '--format' => 'json',
                '--config-dir' => $configDir,
            ], ['capture_stderr_separately' => true]);

            self::assertSame(1, $exitCode);

            $decoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            self::assertCount(9, $decoded);

            $statuses = array_map(static fn (array $entry): string => (string) $entry['status'], $decoded);
            self::assertSame(2, count(array_filter($statuses, static fn (string $status): bool => $status === 'valid')));
            self::assertSame(2, count(array_filter($statuses, static fn (string $status): bool => $status === 'invalid')));
            self::assertSame(5, count(array_filter($statuses, static fn (string $status): bool => $status === 'extraction_failed')));

            $logLines = file($configDir . '/audit.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            self::assertNotFalse($logLines);
            self::assertCount(9, $logLines);

            foreach ($logLines as $line) {
                $entry = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                self::assertIsArray($entry);
                self::assertArrayHasKey('execution_id', $entry);
            }
        } finally {
            $this->restoreApiKey($origKey);
        }
    }

    public function testInvalidConfigDirectoryReturnsInvalidCode(): void
    {
        $origKey = $this->useTestApiKey();

        try {
            $command = new ProcessCaptureCommand();
            $tester = new CommandTester($command);

            $exitCode = $tester->execute([
                'target' => 'sample_001.jpg',
                '--format' => 'json',
                '--config-dir' => sys_get_temp_dir() . '/missing-scan-config-' . uniqid('', true),
            ]);

            self::assertSame(2, $exitCode);
        } finally {
            $this->restoreApiKey($origKey);
        }
    }

    public function testHelpListsArgumentsAndOptions(): void
    {
        $application = new Application();
        $application->setAutoExit(false);
        $application->add(new ProcessCaptureCommand());
        $tester = new ApplicationTester($application);

        $exitCode = $tester->run(['command' => 'scan:process', '--help' => true]);

        self::assertSame(0, $exitCode);
        $display = $tester->getDisplay();
        self::assertStringContainsString('target', $display);
        self::assertStringContainsString('--format', $display);
        self::assertStringContainsString('--config-dir', $display);
    }

    public function testTableFormatRendersSummary(): void
    {
        $configDir = $this->createTempConfigDir();
        $origKey = $this->useTestApiKey();

        try {
            $command = new ProcessCaptureCommand();
            $tester = new CommandTester($command);

            $exitCode = $tester->execute([
                'target' => 'sample_005.jpg',
                '--config-dir' => $configDir,
            ], ['capture_stderr_separately' => true]);

            self::assertSame(0, $exitCode);
            $display = $tester->getDisplay();
            self::assertStringContainsString('sample_005.jpg', $display);
            self::assertStringContainsString('269695803', $display);
            self::assertStringContainsString('valid', $display);
            self::assertStringContainsString('Summary: 1 valid, 0 failed/invalid.', $display);
        } finally {
            $this->restoreApiKey($origKey);
        }
    }

    public function testJsonOutputForInvalidExtractionReturnsFailureCode(): void
    {
        $configDir = $this->createTempConfigDir();
        $origKey = $this->useTestApiKey();

        try {
            $command = new ProcessCaptureCommand();
            $tester = new CommandTester($command);

            $exitCode = $tester->execute([
                'target' => 'sample_004.jpg',
                '--format' => 'json',
                '--config-dir' => $configDir,
            ], ['capture_stderr_separately' => true]);

            self::assertSame(1, $exitCode);

            $decoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            self::assertSame('sample_004.jpg', $decoded['image_file']);
            self::assertNull($decoded['order_number']);
            self::assertFalse($decoded['is_success']);
            self::assertSame('extraction_failed', $decoded['status']);
            self::assertIsString($decoded['error_message']);
            self::assertNotSame('', $decoded['error_message']);
        } finally {
            $this->restoreApiKey($origKey);
        }
    }

    public function testJsonOutputForCaptureFailureReturnsFailureCodeAndValidJson(): void
    {
        $configDir = $this->createTempConfigDir();
        $origKey = $this->useTestApiKey();

        try {
            $command = new ProcessCaptureCommand();
            $tester = new CommandTester($command);

            $exitCode = $tester->execute([
                'target' => 'missing_sample.jpg',
                '--format' => 'json',
                '--config-dir' => $configDir,
            ], ['capture_stderr_separately' => true]);

            self::assertSame(1, $exitCode);

            $decoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            self::assertSame('missing_sample.jpg', $decoded['image_file']);
            self::assertNull($decoded['order_number']);
            self::assertFalse($decoded['is_success']);
            self::assertSame('capture_failed', $decoded['status']);
            self::assertSame([], $decoded['discrepancies']);
            self::assertStringContainsString('missing_sample.jpg', $tester->getErrorOutput());
        } finally {
            $this->restoreApiKey($origKey);
        }
    }

    public function testJsonMissingInputDirectoryReturnsCaptureFailureJson(): void
    {
        $missingDir = sys_get_temp_dir() . '/scan_missing_' . uniqid('', true);
        $configDir = $this->createTempConfigDir($missingDir);
        $origKey = $this->useTestApiKey();

        try {
            $command = new ProcessCaptureCommand();
            $tester = new CommandTester($command);

            $exitCode = $tester->execute([
                '--format' => 'json',
                '--config-dir' => $configDir,
            ], ['capture_stderr_separately' => true]);

            self::assertSame(1, $exitCode);

            $decoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            self::assertNull($decoded['image_file']);
            self::assertFalse($decoded['is_success']);
            self::assertSame('capture_failed', $decoded['status']);
            self::assertStringContainsString('Capture error', (string) $decoded['error_message']);
            self::assertStringContainsString('Capture error', $tester->getErrorOutput());
        } finally {
            $this->restoreApiKey($origKey);
        }
    }

    public function testJsonEmptyInputDirectoryReturnsCaptureFailureJson(): void
    {
        $emptyDir = sys_get_temp_dir() . '/scan_empty_' . uniqid('', true);
        mkdir($emptyDir, 0777, true);
        $this->tempDirs[] = $emptyDir;
        $configDir = $this->createTempConfigDir($emptyDir);
        $origKey = $this->useTestApiKey();

        try {
            $command = new ProcessCaptureCommand();
            $tester = new CommandTester($command);

            $exitCode = $tester->execute([
                '--format' => 'json',
                '--config-dir' => $configDir,
            ], ['capture_stderr_separately' => true]);

            self::assertSame(1, $exitCode);

            $decoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            self::assertNull($decoded['image_file']);
            self::assertFalse($decoded['is_success']);
            self::assertSame('capture_failed', $decoded['status']);
            self::assertStringContainsString('No valid image files', (string) $decoded['error_message']);
        } finally {
            $this->restoreApiKey($origKey);
        }
    }

    public function testJsonProcessingFailureIsNotLabelledAsCaptureFailure(): void
    {
        $configDir = $this->createTempConfigDir();
        $blocker = $configDir . '/blocker';
        file_put_contents($blocker, 'not a directory');
        file_put_contents($configDir . '/logging.json', json_encode([
            'enabled' => true,
            'channel' => 'jsonl',
            'file_path' => $blocker . '/audit.jsonl',
            'include_raw_codes' => true,
        ], JSON_THROW_ON_ERROR));

        $origKey = $this->useTestApiKey();

        try {
            $command = new ProcessCaptureCommand();
            $tester = new CommandTester($command);

            $exitCode = $tester->execute([
                'target' => 'sample_001.jpg',
                '--format' => 'json',
                '--config-dir' => $configDir,
            ], ['capture_stderr_separately' => true]);

            self::assertSame(1, $exitCode);

            $decoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            self::assertSame('sample_001.jpg', $decoded['image_file']);
            self::assertFalse($decoded['is_success']);
            self::assertSame('processing_failed', $decoded['status']);
            self::assertStringContainsString('Could not create log directory', (string) $decoded['error_message']);
            self::assertStringContainsString('Could not create log directory', $tester->getErrorOutput());
        } finally {
            $this->restoreApiKey($origKey);
        }
    }

    /**
     * @param array<string, mixed>|null $orders
     */
    private function createTempConfigDir(?string $inputDirectory = null, ?array $orders = null): string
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

        $extraction = json_decode(
            (string) file_get_contents(__DIR__ . '/../../../config/extraction.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        self::assertIsArray($extraction);
        $extraction['ai']['enabled'] = false;
        $extraction['ai']['fallback_only'] = true;
        file_put_contents($dir . '/extraction.json', json_encode($extraction, JSON_THROW_ON_ERROR));

        file_put_contents($dir . '/logging.json', json_encode([
            'enabled' => true,
            'channel' => 'jsonl',
            'file_path' => $dir . '/audit.jsonl',
            'include_raw_codes' => true,
        ], JSON_THROW_ON_ERROR));

        if ($orders !== null) {
            file_put_contents($dir . '/orders.json', json_encode($orders, JSON_THROW_ON_ERROR));
        } else {
            copy(__DIR__ . '/../../fixtures/orders.json', $dir . '/orders.json');
        }

        return $dir;
    }

    /**
     * @return string|false
     */
    private function useTestApiKey(): string|false
    {
        $origKey = getenv('GEMINI_API_KEY');
        putenv('GEMINI_API_KEY=test-key');

        return $origKey;
    }

    /**
     * @param string|false $origKey
     */
    private function restoreApiKey(string|false $origKey): void
    {
        if ($origKey === false) {
            putenv('GEMINI_API_KEY');

            return;
        }

        putenv('GEMINI_API_KEY=' . $origKey);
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
