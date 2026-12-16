<?php

declare(strict_types=1);

namespace ScanOrderIa\Telemetry;

final class StageTimings
{
    public function __construct(
        public readonly float $captureMs,
        public readonly float $validationMs,
        public readonly float $totalMs,
        public readonly float $extractionMs = 0.0,
    ) {
    }

    /**
     * @return array<string, float>
     */
    public function toArray(): array
    {
        return [
            'capture_ms' => $this->captureMs,
            'extraction_ms' => $this->extractionMs,
            'validation_ms' => $this->validationMs,
            'total_ms' => $this->totalMs,
        ];
    }
}
