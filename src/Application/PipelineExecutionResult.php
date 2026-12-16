<?php

declare(strict_types=1);

namespace ScanOrderIa\Application;

use ScanOrderIa\Capture\CapturedImage;
use ScanOrderIa\Extraction\ExtractionResult;
use ScanOrderIa\Telemetry\CaptureAuditLog;
use ScanOrderIa\Validation\ValidationReport;

final class PipelineExecutionResult
{
    public function __construct(
        public readonly CapturedImage $capturedImage,
        public readonly ?ExtractionResult $extractionResult,
        public readonly ?ValidationReport $validationReport,
        public readonly CaptureAuditLog $auditLog,
        public readonly ?string $errorMessage,
        public readonly bool $isSuccess,
    ) {
    }
}
