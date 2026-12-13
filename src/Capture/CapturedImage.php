<?php

declare(strict_types=1);

namespace ScanOrderIa\Capture;

final class CapturedImage
{
    public function __construct(
        public readonly string $path,
        public readonly string $deviceName,
        public readonly string $mimeType,
        public readonly \DateTimeImmutable $capturedAt,
    ) {
        if (!file_exists($this->path) || !is_readable($this->path)) {
            throw new \InvalidArgumentException(sprintf('Captured image file does not exist or is not readable: %s', $this->path));
        }
    }
}
