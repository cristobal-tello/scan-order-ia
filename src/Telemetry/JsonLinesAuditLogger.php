<?php

declare(strict_types=1);

namespace ScanOrderIa\Telemetry;

use ScanOrderIa\Telemetry\Exception\AuditLogWriteException;

final class JsonLinesAuditLogger implements AuditLoggerInterface
{
    public function __construct(
        private readonly LoggingConfig $config,
    ) {
    }

    public function log(CaptureAuditLog $entry): void
    {
        if (!$this->config->enabled) {
            return;
        }

        $dir = dirname($this->config->filePath);
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0777, true) && !is_dir($dir)) {
                throw new AuditLogWriteException(sprintf('Could not create log directory: %s', $dir));
            }
        }

        try {
            $json = json_encode(
                $entry->toArray($this->config->includeRawCodes),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            );
        } catch (\JsonException $e) {
            throw new AuditLogWriteException(sprintf('Failed to serialize audit log: %s', $e->getMessage()), 0, $e);
        }

        $result = @file_put_contents($this->config->filePath, $json . PHP_EOL, FILE_APPEND | LOCK_EX);
        if ($result === false) {
            throw new AuditLogWriteException(sprintf('Could not write to audit log file: %s', $this->config->filePath));
        }
    }
}
