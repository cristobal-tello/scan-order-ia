<?php

declare(strict_types=1);

namespace ScanOrderIa\Tests\Unit\Application;

use PHPUnit\Framework\TestCase;
use ScanOrderIa\Application\ProcessCaptureUseCase;
use ScanOrderIa\Capture\CapturedImage;
use ScanOrderIa\Capture\Exception\CaptureException;
use ScanOrderIa\Capture\ImageSourceInterface;
use ScanOrderIa\Extraction\CodeExtractorInterface;
use ScanOrderIa\Extraction\Exception\AiParsingException;
use ScanOrderIa\Extraction\Exception\DecoderExecutionException;
use ScanOrderIa\Extraction\Exception\NoProductsDetectedException;
use ScanOrderIa\Extraction\Exception\OrderCodeNotFoundException;
use ScanOrderIa\Extraction\ExtractionResult;
use ScanOrderIa\Extraction\RawDecodedCode;
use ScanOrderIa\Telemetry\AuditLoggerInterface;
use ScanOrderIa\Telemetry\CaptureAuditLog;
use ScanOrderIa\Validation\OrderValidatorInterface;
use ScanOrderIa\Validation\ValidationReport;

final class ProcessCaptureUseCaseTest extends TestCase
{
    private string $tempFile;

    protected function setUp(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'img_');
        if ($file === false) {
            $file = sys_get_temp_dir() . '/test.jpg';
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

    public function testExecuteSuccess(): void
    {
        $capturedImage = new CapturedImage($this->tempFile, 'fs', 'image/jpeg', new \DateTimeImmutable());
        $extractionResult = new ExtractionResult(
            orderNumber: 'ORD-1',
            rawOrderCode: new RawDecodedCode('CODE-39', 'ORD-1'),
            products: [],
            extractedAt: new \DateTimeImmutable(),
            aiInvoked: true,
        );
        $validationReport = new ValidationReport(
            orderNumber: 'ORD-1',
            extractedProducts: [],
            discrepancies: [],
            validatedAt: new \DateTimeImmutable(),
        );

        $imageSource = $this->createMock(ImageSourceInterface::class);
        $imageSource->expects(self::once())
            ->method('capture')
            ->with('sample_01.jpg')
            ->willReturn($capturedImage);

        $codeExtractor = $this->createMock(CodeExtractorInterface::class);
        $codeExtractor->expects(self::once())
            ->method('extract')
            ->with($capturedImage, null)
            ->willReturn($extractionResult);

        $orderValidator = $this->createMock(OrderValidatorInterface::class);
        $orderValidator->expects(self::once())
            ->method('validate')
            ->with($extractionResult, null)
            ->willReturn($validationReport);

        $auditLogger = $this->createMock(AuditLoggerInterface::class);
        $auditLogger->expects(self::once())
            ->method('log')
            ->with(self::callback(static fn (CaptureAuditLog $log): bool => $log->overallStatus === 'valid'
                && $log->orderNumber === 'ORD-1'
                && $log->aiInvoked === true
                && $log->aiModel === 'gemini-2.5-flash'));

        $useCase = new ProcessCaptureUseCase($imageSource, $codeExtractor, $orderValidator, $auditLogger, aiModel: 'gemini-2.5-flash');
        $result = $useCase->execute('sample_01.jpg');

        self::assertTrue($result->isSuccess);
        self::assertSame('ORD-1', $result->validationReport?->orderNumber);
        self::assertNull($result->errorMessage);

        $timings = $result->auditLog->timings;
        self::assertSame(0.0, $timings->cropMs);
        self::assertSame(0.0, $timings->zbarMs);
        self::assertSame(0.0, $timings->aiMs);
        self::assertGreaterThanOrEqual(0.0, $timings->captureMs);
        self::assertGreaterThanOrEqual(0.0, $timings->extractionMs);
        self::assertGreaterThanOrEqual(0.0, $timings->validationMs);
        self::assertGreaterThanOrEqual(
            $timings->captureMs + $timings->extractionMs + $timings->validationMs,
            $timings->totalMs
        );
    }

    /**
     * @return array<string, array{0: \Throwable}>
     */
    public static function extractionFailureProvider(): array
    {
        return [
            'order code not found' => [new OrderCodeNotFoundException('No order code')],
            'no products detected' => [new NoProductsDetectedException('No products')],
            'decoder execution failed' => [new DecoderExecutionException('zbarimg failed')],
            'ai parsing failed' => [new AiParsingException('Gemini failed')],
        ];
    }

    /**
     * @dataProvider extractionFailureProvider
     */
    public function testEveryExtractionFailureIsAudited(\Throwable $failure): void
    {
        $capturedImage = new CapturedImage($this->tempFile, 'fs', 'image/jpeg', new \DateTimeImmutable());

        $imageSource = $this->createMock(ImageSourceInterface::class);
        $imageSource->method('capture')->willReturn($capturedImage);

        $codeExtractor = $this->createMock(CodeExtractorInterface::class);
        $codeExtractor->method('extract')->willThrowException($failure);

        $orderValidator = $this->createMock(OrderValidatorInterface::class);
        $orderValidator->expects(self::never())->method('validate');

        $auditLogger = $this->createMock(AuditLoggerInterface::class);
        $auditLogger->expects(self::once())
            ->method('log')
            ->with(self::callback(static fn (CaptureAuditLog $log): bool => $log->overallStatus === 'extraction_failed'
                && $log->orderNumber === null
                && $log->deterministicBarcodeSuccessRate === 0.0
                && $log->hybridBarcodeSuccessRate === 0.0
                && $log->productSuccessRate === 0.0));

        $useCase = new ProcessCaptureUseCase($imageSource, $codeExtractor, $orderValidator, $auditLogger);
        $result = $useCase->execute('sample_02.jpg');

        self::assertFalse($result->isSuccess);
        self::assertSame($failure->getMessage(), $result->errorMessage);
        self::assertNull($result->validationReport);
        self::assertNull($result->extractionResult);
    }

    public function testAiModelIsNotLoggedWhenAiWasNotInvoked(): void
    {
        $capturedImage = new CapturedImage($this->tempFile, 'fs', 'image/jpeg', new \DateTimeImmutable());
        $extractionResult = new ExtractionResult(
            orderNumber: 'ORD-1',
            rawOrderCode: new RawDecodedCode('CODE-39', 'ORD-1'),
            products: [],
            extractedAt: new \DateTimeImmutable(),
            aiInvoked: false,
        );
        $validationReport = new ValidationReport(
            orderNumber: 'ORD-1',
            extractedProducts: [],
            discrepancies: [],
            validatedAt: new \DateTimeImmutable(),
        );

        $imageSource = $this->createMock(ImageSourceInterface::class);
        $imageSource->method('capture')->willReturn($capturedImage);

        $codeExtractor = $this->createMock(CodeExtractorInterface::class);
        $codeExtractor->method('extract')->willReturn($extractionResult);

        $orderValidator = $this->createMock(OrderValidatorInterface::class);
        $orderValidator->method('validate')->willReturn($validationReport);

        $auditLogger = $this->createMock(AuditLoggerInterface::class);
        $auditLogger->expects(self::once())
            ->method('log')
            ->with(self::callback(static fn (CaptureAuditLog $log): bool => $log->aiInvoked === false
                && $log->aiModel === null));

        $useCase = new ProcessCaptureUseCase(
            $imageSource,
            $codeExtractor,
            $orderValidator,
            $auditLogger,
            aiModel: 'gemini-2.5-flash',
        );
        $result = $useCase->execute('sample_01.jpg');

        self::assertTrue($result->isSuccess);
        self::assertFalse($result->auditLog->aiInvoked);
        self::assertNull($result->auditLog->aiModel);
    }

    public function testExecuteHandlesExtractionFailureGracefully(): void
    {
        $capturedImage = new CapturedImage($this->tempFile, 'fs', 'image/jpeg', new \DateTimeImmutable());

        $imageSource = $this->createMock(ImageSourceInterface::class);
        $imageSource->method('capture')->willReturn($capturedImage);

        $codeExtractor = $this->createMock(CodeExtractorInterface::class);
        $codeExtractor->method('extract')->willThrowException(new OrderCodeNotFoundException('No order code'));

        $orderValidator = $this->createMock(OrderValidatorInterface::class);
        $orderValidator->expects(self::never())->method('validate');

        $auditLogger = $this->createMock(AuditLoggerInterface::class);
        $auditLogger->expects(self::once())
            ->method('log')
            ->with(self::callback(static fn (CaptureAuditLog $log): bool => $log->overallStatus === 'extraction_failed' && $log->deterministicBarcodeSuccessRate === 0.0));

        $useCase = new ProcessCaptureUseCase($imageSource, $codeExtractor, $orderValidator, $auditLogger);
        $result = $useCase->execute('sample_02.jpg');

        self::assertFalse($result->isSuccess);
        self::assertNotNull($result->errorMessage);
        self::assertNull($result->validationReport);
    }

    public function testCaptureFailurePropagatesWithoutLogging(): void
    {
        $imageSource = $this->createMock(ImageSourceInterface::class);
        $imageSource->method('capture')->willThrowException(new CaptureException('Device offline'));

        $codeExtractor = $this->createMock(CodeExtractorInterface::class);
        $codeExtractor->expects(self::never())->method('extract');

        $orderValidator = $this->createMock(OrderValidatorInterface::class);
        $orderValidator->expects(self::never())->method('validate');

        $auditLogger = $this->createMock(AuditLoggerInterface::class);
        $auditLogger->expects(self::never())->method('log');

        $useCase = new ProcessCaptureUseCase($imageSource, $codeExtractor, $orderValidator, $auditLogger);

        $this->expectException(CaptureException::class);
        $useCase->execute();
    }
}
