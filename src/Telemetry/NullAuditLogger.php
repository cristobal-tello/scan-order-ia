<?php

declare(strict_types=1);

namespace ScanOrderIa\Telemetry;

final class NullAuditLogger implements AuditLoggerInterface
{
    public function log(CaptureAuditLog $entry): void
    {
    }
}
