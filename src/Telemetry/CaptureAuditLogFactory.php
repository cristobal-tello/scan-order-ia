<?php

declare(strict_types=1);

namespace ScanOrderIa\Telemetry;

use ScanOrderIa\Capture\CapturedImage;
use ScanOrderIa\Extraction\DmtxBarcodeDecoder;
use ScanOrderIa\Extraction\ExtractedProduct;
use ScanOrderIa\Extraction\ExtractionResult;
use ScanOrderIa\Validation\DiscrepancyType;
use ScanOrderIa\Validation\ExpectedOrderLine;
use ScanOrderIa\Validation\SkuNormalizer;
use ScanOrderIa\Validation\ValidationReport;

final class CaptureAuditLogFactory
{
    private readonly MetricsCalculator $metrics;

    public function __construct(?MetricsCalculator $metrics = null)
    {
        $this->metrics = $metrics ?? new MetricsCalculator();
    }

    public function create(
        CapturedImage $image,
        ?ExtractionResult $extraction,
        ?ValidationReport $validation,
        StageTimings $timings,
        ?string $errorMessage,
        ?string $aiModel = null,
    ): CaptureAuditLog {
        $products = $extraction?->products ?? [];
        $consolidatedCount = ($extraction !== null ? 1 : 0) + count($products);
        $deterministicCount = $extraction !== null ? 1 : 0;

        foreach ($products as $product) {
            if ($product->rawCodes !== []) {
                $deterministicCount++;
            }
        }

        $overallStatus = $errorMessage !== null
            ? 'extraction_failed'
            : ($validation?->status->value ?? 'extraction_failed');

        // Best-effort metadata: non-image fixtures must not emit warnings during audit.
        $imageSize = @getimagesize($image->path);

        return new CaptureAuditLog(
            executionId: bin2hex(random_bytes(16)),
            timestamp: new \DateTimeImmutable(),
            imageFile: basename($image->path),
            deviceName: $image->deviceName,
            orderNumber: $extraction?->orderNumber,
            overallStatus: $overallStatus,
            deterministicBarcodeSuccessRate: $this->metrics->percentage($deterministicCount, $consolidatedCount),
            hybridBarcodeSuccessRate: $this->metrics->percentage($consolidatedCount, $consolidatedCount),
            productSuccessRate: $validation !== null
                ? $this->metrics->percentage($validation->matchedUnits, $validation->expectedUnits)
                : 0.0,
            aiInvoked: $extraction?->aiInvoked ?? false,
            visualFallbackUsed: $this->hasVisualFallback($products),
            barcodes: $this->mapBarcodes($extraction),
            products: $this->mapProducts($extraction, $validation),
            timings: $timings,
            attributeCompletenessRate: $this->attributeCompletenessRate($products),
            aiModel: $aiModel,
            imageWidth: $imageSize !== false ? $imageSize[0] : null,
            imageHeight: $imageSize !== false ? $imageSize[1] : null,
            imageMimeType: $image->mimeType,
        );
    }

    /**
     * @param list<ExtractedProduct> $products
     */
    private function hasVisualFallback(array $products): bool
    {
        foreach ($products as $product) {
            if ($product->rawCodes === []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<BarcodeAuditEntry>
     */
    private function mapBarcodes(?ExtractionResult $extraction): array
    {
        if ($extraction === null) {
            return [];
        }

        $entries = [
            new BarcodeAuditEntry(
                region: 'order',
                symbology: $extraction->rawOrderCode->symbology,
                rawValue: $extraction->rawOrderCode->data,
                source: self::sourceForSymbology($extraction->rawOrderCode->symbology),
            ),
        ];

        foreach ($extraction->products as $product) {
            if ($product->rawCodes === []) {
                $entries[] = new BarcodeAuditEntry(
                    region: 'products',
                    symbology: 'AI_VISUAL',
                    rawValue: $product->sku,
                    source: 'ai_visual',
                );

                continue;
            }

            foreach ($product->rawCodes as $code) {
                $entries[] = new BarcodeAuditEntry(
                    region: 'products',
                    symbology: $code->symbology,
                    rawValue: $code->data,
                    source: self::sourceForSymbology($code->symbology),
                );
            }
        }

        return $entries;
    }

    private static function sourceForSymbology(string $symbology): string
    {
        return $symbology === DmtxBarcodeDecoder::SYMBOLOGY ? 'dmtxread' : 'zbarimg';
    }

    /**
     * @return list<ProductAuditEntry>
     */
    private function mapProducts(?ExtractionResult $extraction, ?ValidationReport $validation): array
    {
        if ($extraction === null) {
            return [];
        }

        /** @var array<string, list<ExtractedProduct>> $groups */
        $groups = [];
        foreach ($extraction->products as $product) {
            $groups[self::normalize($product->sku)][] = $product;
        }

        /** @var array<string, ExpectedOrderLine> $expectedLines */
        $expectedLines = [];
        foreach ($validation?->expectedOrder?->lines ?? [] as $line) {
            $expectedLines[self::normalize($line->sku)] = $line;
        }

        $entries = [];

        foreach ($groups as $normalizedSku => $units) {
            $line = $expectedLines[$normalizedSku] ?? null;
            $expectedQuantity = $line?->quantity ?? 0;
            $detectedQuantity = count($units);

            $completenessValues = array_map(
                fn (ExtractedProduct $unit): float => $this->metrics->productAttributeCompleteness(
                    $unit->batchOrSerial,
                    $unit->manufacturingDate,
                    $unit->expirationDate,
                ),
                $units
            );

            $entries[] = new ProductAuditEntry(
                sku: $units[0]->sku,
                detectedQuantity: $detectedQuantity,
                expectedQuantity: $expectedQuantity,
                matchPercentage: $expectedQuantity > 0
                    ? $this->metrics->percentage(min($detectedQuantity, $expectedQuantity), $expectedQuantity)
                    : 0.0,
                metadataCompletenessPercentage: $this->metrics->average($completenessValues),
                status: $this->statusFor($normalizedSku, $line, $validation),
            );
        }

        foreach ($expectedLines as $normalizedSku => $line) {
            if (isset($groups[$normalizedSku])) {
                continue;
            }

            $entries[] = new ProductAuditEntry(
                sku: $line->sku,
                detectedQuantity: 0,
                expectedQuantity: $line->quantity,
                matchPercentage: 0.0,
                metadataCompletenessPercentage: 0.0,
                status: 'missing',
            );
        }

        return $entries;
    }

    private function statusFor(
        string $normalizedSku,
        ?ExpectedOrderLine $line,
        ?ValidationReport $validation,
    ): string {
        if ($line === null) {
            return 'unexpected';
        }

        /** @var array<string, true> $types */
        $types = [];
        foreach ($validation?->discrepancies ?? [] as $discrepancy) {
            if ($discrepancy->sku !== null && self::normalize($discrepancy->sku) === $normalizedSku) {
                $types[$discrepancy->type->value] = true;
            }
        }

        $priority = [
            DiscrepancyType::EXPIRED_PRODUCT->value => 'expired',
            DiscrepancyType::BATCH_MISMATCH->value => 'batch_mismatch',
            DiscrepancyType::QUANTITY_MISMATCH->value => 'quantity_mismatch',
        ];

        foreach ($priority as $typeValue => $status) {
            if (isset($types[$typeValue])) {
                return $status;
            }
        }

        return 'matched';
    }

    /**
     * @param list<ExtractedProduct> $products
     */
    private function attributeCompletenessRate(array $products): float
    {
        $values = array_map(
            fn (ExtractedProduct $product): float => $this->metrics->productAttributeCompleteness(
                $product->batchOrSerial,
                $product->manufacturingDate,
                $product->expirationDate,
            ),
            $products
        );

        return $this->metrics->average($values);
    }

    private static function normalize(string $value): string
    {
        return SkuNormalizer::normalize($value);
    }
}
