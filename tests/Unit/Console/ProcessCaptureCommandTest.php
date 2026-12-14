<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Unit\Console;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Application\ProcessCaptureUseCase;
use ScanOrderIa\Capture\BatchImageSourceInterface;
use ScanOrderIa\Capture\CapturedImage;
use ScanOrderIa\Capture\ImageSourceInterface;
use ScanOrderIa\Console\ProcessCaptureCommand;
use ScanOrderIa\Extraction\CodeExtractorInterface;
use ScanOrderIa\Extraction\Exception\OrderCodeNotFoundException;
use ScanOrderIa\Extraction\ExtractionResult;
use ScanOrderIa\Extraction\RawDecodedCode;
use ScanOrderIa\Telemetry\AuditLoggerInterface;
use ScanOrderIa\Validation\DiscrepancyType;
use ScanOrderIa\Validation\OrderValidatorInterface;
use ScanOrderIa\Validation\ValidationDiscrepancy;
use ScanOrderIa\Validation\ValidationReport;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;

final class ProcessCaptureCommandTest extends TestCase
{
    private string $tempFile;

    protected function setUp(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'cmd_');
        if ($file === false) {
            $file = sys_get_temp_dir() . '/test_cmd.jpg';
        }
        $this->tempFile = $file;
        // Minimal 1x1 GIF so getimagesize() does not emit a notice.
        file_put_contents($this->tempFile, base64_decode(
            'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7',
            true
        ));
    }

    protected function tearDown(): void
    {
        if (file_exists($this->tempFile)) {
            unlink($this->tempFile);
        }
    }

    public function testInvalidFormatReturnsExitCodeTwo(): void
    {
        $command = new ProcessCaptureCommand();
        $tester = new CommandTester($command);

        $exitCode = $tester->execute(
            ['--format' => 'xml'],
            ['capture_stderr_separately' => true]
        );

        self::assertSame(2, $exitCode);
        self::assertSame('', $tester->getDisplay());
        self::assertStringContainsString('Invalid format', $tester->getErrorOutput());
    }

    public function testMissingConfigDirReturnsExitCodeTwo(): void
    {
        $command = new ProcessCaptureCommand();
        $tester = new CommandTester($command);

        $exitCode = $tester->execute(
            [
                'target' => 'sample.jpg',
                '--format' => 'json',
                '--config-dir' => sys_get_temp_dir() . '/missing_cmd_config_' . uniqid('', true),
            ],
            ['capture_stderr_separately' => true]
        );

        self::assertSame(2, $exitCode);
        self::assertNotSame('', $tester->getErrorOutput());

        $decoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertFalse($decoded['is_success']);
        self::assertSame('configuration_error', $decoded['status']);
    }

    public function testJsonValidResultIsDecodableAndExitsZero(): void
    {
        $command = $this->buildCommand();
        $tester = new CommandTester($command);

        $exitCode = $tester->execute(
            ['target' => 'sample.jpg', '--format' => 'json'],
            ['capture_stderr_separately' => true]
        );

        self::assertSame(0, $exitCode);
        self::assertSame('', $tester->getErrorOutput());

        $decoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertTrue($decoded['is_success']);
        self::assertSame('valid', $decoded['status']);
        self::assertSame('ORD-1', $decoded['order_number']);
        self::assertSame([], $decoded['discrepancies']);
    }

    public function testJsonExtractionFailureIsDecodableAndExitsOne(): void
    {
        $command = $this->buildCommand(extractionFails: true);
        $tester = new CommandTester($command);

        $exitCode = $tester->execute(
            ['target' => 'sample.jpg', '--format' => 'json'],
            ['capture_stderr_separately' => true]
        );

        self::assertSame(1, $exitCode);

        $decoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertFalse($decoded['is_success']);
        self::assertSame('extraction_failed', $decoded['status']);
        self::assertNull($decoded['order_number']);
        self::assertIsString($decoded['error_message']);
    }

    public function testJsonInvalidValidationExitsOne(): void
    {
        $command = $this->buildCommand(validOrder: false);
        $tester = new CommandTester($command);

        $exitCode = $tester->execute(
            ['target' => 'sample.jpg', '--format' => 'json'],
            ['capture_stderr_separately' => true]
        );

        self::assertSame(1, $exitCode);

        $decoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertFalse($decoded['is_success']);
        self::assertSame('invalid', $decoded['status']);
        self::assertNotEmpty($decoded['discrepancies']);
    }

    public function testBatchContinuesAfterFailureAndSummarizes(): void
    {
        $command = $this->buildBatchCommand(['success', 'fail', 'success']);
        $tester = new CommandTester($command);

        $exitCode = $tester->execute(
            ['--format' => 'table'],
            ['capture_stderr_separately' => true]
        );

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('Summary: 2 valid, 1 failed/invalid.', $tester->getDisplay());
    }

    public function testBatchJsonOutputIsArrayWithAllEntries(): void
    {
        $command = $this->buildBatchCommand(['success', 'fail', 'success']);
        $tester = new CommandTester($command);

        $exitCode = $tester->execute(
            ['--format' => 'json'],
            ['capture_stderr_separately' => true]
        );

        self::assertSame(1, $exitCode);

        $decoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertCount(3, $decoded);

        $successes = array_filter(
            $decoded,
            static fn (array $entry): bool => $entry['is_success'] === true
        );
        self::assertCount(2, $successes);
    }

    public function testTableFormatRendersOrderStatusAndSummary(): void
    {
        $command = $this->buildCommand();
        $tester = new CommandTester($command);

        $exitCode = $tester->execute(
            ['target' => 'sample.jpg'],
            ['capture_stderr_separately' => true]
        );

        self::assertSame(0, $exitCode);
        $display = $tester->getDisplay();
        self::assertStringContainsString('ORD-1', $display);
        self::assertStringContainsString('valid', $display);
        self::assertStringContainsString('Summary: 1 valid, 0 failed/invalid.', $display);
    }

    public function testHelpDisplaysTargetFormatAndConfigDirOptions(): void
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

    private function buildCommand(bool $extractionFails = false, bool $validOrder = true): ProcessCaptureCommand
    {
        $capturedImage = new CapturedImage($this->tempFile, 'fs', 'image/jpeg', new \DateTimeImmutable());

        $imageSource = $this->createMock(ImageSourceInterface::class);
        $imageSource->method('capture')->willReturn($capturedImage);

        $codeExtractor = $this->createMock(CodeExtractorInterface::class);

        if ($extractionFails) {
            $codeExtractor->method('extract')
                ->willThrowException(new OrderCodeNotFoundException('No order code'));
        } else {
            $extractionResult = new ExtractionResult(
                orderNumber: 'ORD-1',
                rawOrderCode: new RawDecodedCode('CODE-39', 'ORD-1'),
                products: [],
                extractedAt: new \DateTimeImmutable(),
            );
            $codeExtractor->method('extract')->willReturn($extractionResult);
        }

        $orderValidator = $this->createMock(OrderValidatorInterface::class);
        if (!$extractionFails) {
            $discrepancies = $validOrder ? [] : [
                new ValidationDiscrepancy(
                    type: DiscrepancyType::MISSING_PRODUCT,
                    sku: 'SKU-MISSING',
                    message: 'Product SKU-MISSING not found',
                ),
            ];
            $validationReport = new ValidationReport(
                orderNumber: 'ORD-1',
                extractedProducts: [],
                discrepancies: $discrepancies,
                validatedAt: new \DateTimeImmutable(),
            );
            $orderValidator->method('validate')->willReturn($validationReport);
        }

        $auditLogger = $this->createMock(AuditLoggerInterface::class);

        $useCase = new ProcessCaptureUseCase($imageSource, $codeExtractor, $orderValidator, $auditLogger);

        return new ProcessCaptureCommand($useCase, $imageSource);
    }

    /**
     * @param list<'success'|'fail'> $outcomes
     */
    private function buildBatchCommand(array $outcomes): ProcessCaptureCommand
    {
        $capturedImage = new CapturedImage($this->tempFile, 'fs', 'image/jpeg', new \DateTimeImmutable());

        $captureSource = $this->createMock(ImageSourceInterface::class);
        $captureSource->method('capture')->willReturn($capturedImage);

        $callIndex = 0;
        $codeExtractor = $this->createMock(CodeExtractorInterface::class);
        $codeExtractor->method('extract')
            ->willReturnCallback(function () use (&$callIndex, $outcomes): ExtractionResult {
                $outcome = $outcomes[$callIndex] ?? 'success';
                $callIndex++;

                if ($outcome === 'fail') {
                    throw new OrderCodeNotFoundException('No order code');
                }

                return new ExtractionResult(
                    orderNumber: 'ORD-1',
                    rawOrderCode: new RawDecodedCode('CODE-39', 'ORD-1'),
                    products: [],
                    extractedAt: new \DateTimeImmutable(),
                );
            });

        $validationReport = new ValidationReport(
            orderNumber: 'ORD-1',
            extractedProducts: [],
            discrepancies: [],
            validatedAt: new \DateTimeImmutable(),
        );

        $orderValidator = $this->createMock(OrderValidatorInterface::class);
        $orderValidator->method('validate')->willReturn($validationReport);

        $auditLogger = $this->createMock(AuditLoggerInterface::class);

        $useCase = new ProcessCaptureUseCase($captureSource, $codeExtractor, $orderValidator, $auditLogger);

        $targets = array_map(
            static fn (int $i): string => sprintf('img_%d.jpg', $i + 1),
            array_keys($outcomes)
        );
        $batchSource = $this->createMock(BatchImageSourceInterface::class);
        $batchSource->method('listImages')->willReturn($targets);

        return new ProcessCaptureCommand($useCase, $batchSource);
    }
}
