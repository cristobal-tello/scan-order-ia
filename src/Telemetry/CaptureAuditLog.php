<?php

declare(strict_types=1);

namespace ScanOrderIa\Telemetry;

final class CaptureAuditLog
{
    /**
     * @param list<BarcodeAuditEntry> $barcodes
     * @param list<ProductAuditEntry> $products
     */
    public function __construct(
        public readonly string $executionId,
        public readonly \DateTimeImmutable $timestamp,
        public readonly string $imageFile,
        public readonly string $deviceName,
        public readonly ?string $orderNumber,
        public readonly string $overallStatus,
        public readonly float $deterministicBarcodeSuccessRate,
        public readonly float $hybridBarcodeSuccessRate,
        public readonly float $productSuccessRate,
        public readonly bool $aiInvoked,
        public readonly bool $visualFallbackUsed,
        public readonly array $barcodes,
        public readonly array $products,
        public readonly StageTimings $timings,
        public readonly float $attributeCompletenessRate = 0.0,
        public readonly ?string $aiModel = null,
        public readonly ?int $imageWidth = null,
        public readonly ?int $imageHeight = null,
        public readonly ?string $imageMimeType = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(bool $includeRawCodes = true): array
    {
        return [
            'execution_id' => $this->executionId,
            'timestamp' => $this->timestamp->format(\DateTimeInterface::ATOM),
            'image_file' => $this->imageFile,
            'device_name' => $this->deviceName,
            'order_number' => $this->orderNumber,
            'overall_status' => $this->overallStatus,
            'deterministic_barcode_success_rate' => $this->deterministicBarcodeSuccessRate,
            'hybrid_barcode_success_rate' => $this->hybridBarcodeSuccessRate,
            'product_success_rate' => $this->productSuccessRate,
            'attribute_completeness_rate' => $this->attributeCompletenessRate,
            'ai_invoked' => $this->aiInvoked,
            'ai_model' => $this->aiModel,
            'visual_fallback_used' => $this->visualFallbackUsed,
            'image_width' => $this->imageWidth,
            'image_height' => $this->imageHeight,
            'image_mime_type' => $this->imageMimeType,
            'barcodes' => array_map(
                static fn (BarcodeAuditEntry $entry): array => $entry->toArray($includeRawCodes),
                $this->barcodes
            ),
            'products' => array_map(
                static fn (ProductAuditEntry $entry): array => $entry->toArray(),
                $this->products
            ),
            'timings' => $this->timings->toArray(),
        ];
    }
}
