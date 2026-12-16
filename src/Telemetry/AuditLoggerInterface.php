<?php

declare(strict_types=1);

namespace ScanOrderIa\Telemetry;

interface AuditLoggerInterface
{
    public function log(CaptureAuditLog $entry): void;
}
