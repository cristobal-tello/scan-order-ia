<?php

declare(strict_types=1);

namespace ScanOrderIa\Telemetry;

final class ProductAuditEntry
{
    public function __construct(
        public readonly string $sku,
        public readonly int $detectedQuantity,
        public readonly int $expectedQuantity,
        public readonly float $matchPercentage,
        public readonly float $metadataCompletenessPercentage,
        public readonly string $status,
    ) {
    }

    /**
     * @return array<string, int|float|string>
     */
    public function toArray(): array
    {
        return [
            'sku' => $this->sku,
            'detected_quantity' => $this->detectedQuantity,
            'expected_quantity' => $this->expectedQuantity,
            'match_percentage' => $this->matchPercentage,
            'metadata_completeness_percentage' => $this->metadataCompletenessPercentage,
            'status' => $this->status,
        ];
    }
}
