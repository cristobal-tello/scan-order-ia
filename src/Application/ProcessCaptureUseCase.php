<?php

declare(strict_types=1);

namespace ScanOrderIa\Application;

use ScanOrderIa\Capture\ImageSourceInterface;
use ScanOrderIa\Extraction\CodeExtractorInterface;
use ScanOrderIa\Extraction\Exception\AiParsingException;
use ScanOrderIa\Extraction\Exception\DecoderExecutionException;
use ScanOrderIa\Extraction\Exception\NoProductsDetectedException;
use ScanOrderIa\Extraction\Exception\OrderCodeNotFoundException;
use ScanOrderIa\Telemetry\AuditLoggerInterface;
use ScanOrderIa\Telemetry\CaptureAuditLogFactory;
use ScanOrderIa\Telemetry\StageTimings;
use ScanOrderIa\Validation\OrderValidatorInterface;

final class ProcessCaptureUseCase
{
    private readonly CaptureAuditLogFactory $auditLogFactory;

    public function __construct(
        private readonly ImageSourceInterface $imageSource,
        private readonly CodeExtractorInterface $codeExtractor,
        private readonly OrderValidatorInterface $orderValidator,
        private readonly AuditLoggerInterface $auditLogger,
        ?CaptureAuditLogFactory $auditLogFactory = null,
        private readonly ?string $aiModel = null,
    ) {
        $this->auditLogFactory = $auditLogFactory ?? new CaptureAuditLogFactory();
    }

    public function execute(?string $specificTarget = null, ?\DateTimeImmutable $referenceDate = null): PipelineExecutionResult
    {
        $startTime = hrtime(true);

        // 1. Capture phase. Capture errors propagate: a missing image must not be audited.
        $captureStart = hrtime(true);
        $capturedImage = $this->imageSource->capture($specificTarget);
        $captureMs = (hrtime(true) - $captureStart) / 1_000_000;

        $extractionResult = null;
        $validationReport = null;
        $errorMessage = null;
        $extractionMs = 0.0;
        $validationMs = 0.0;

        $extractionStart = hrtime(true);

        try {
            // 2. Extraction phase
            $extractionResult = $this->codeExtractor->extract($capturedImage, $referenceDate);
            $extractionMs = (hrtime(true) - $extractionStart) / 1_000_000;

            // 3. Validation phase
            $validationStart = hrtime(true);
            $validationReport = $this->orderValidator->validate($extractionResult, $referenceDate);
            $validationMs = (hrtime(true) - $validationStart) / 1_000_000;
        } catch (OrderCodeNotFoundException | NoProductsDetectedException | DecoderExecutionException | AiParsingException $e) {
            $extractionMs = (hrtime(true) - $extractionStart) / 1_000_000;
            $errorMessage = $e->getMessage();
        }

        $totalMs = (hrtime(true) - $startTime) / 1_000_000;

        $timings = new StageTimings(
            captureMs: $captureMs,
            cropMs: 0.0,
            zbarMs: 0.0,
            aiMs: 0.0,
            validationMs: $validationMs,
            totalMs: $totalMs,
            extractionMs: $extractionMs,
        );

        $auditLog = $this->auditLogFactory->create(
            image: $capturedImage,
            extraction: $extractionResult,
            validation: $validationReport,
            timings: $timings,
            errorMessage: $errorMessage,
            aiModel: ($extractionResult?->aiInvoked ?? false) ? $this->aiModel : null,
        );

        $this->auditLogger->log($auditLog);

        return new PipelineExecutionResult(
            capturedImage: $capturedImage,
            extractionResult: $extractionResult,
            validationReport: $validationReport,
            auditLog: $auditLog,
            errorMessage: $errorMessage,
            isSuccess: $validationReport?->isValid === true,
        );
    }
}
