<?php

declare(strict_types=1);

namespace ScanOrderIa\Validation;

use Psr\Clock\ClockInterface;
use ScanOrderIa\Clock\SystemClock;
use ScanOrderIa\Extraction\ExtractedProduct;
use ScanOrderIa\Extraction\ExtractionResult;
use ScanOrderIa\Extraction\Gs1DeterministicParser;

final class OrderValidator implements OrderValidatorInterface
{
    private readonly ClockInterface $clock;

    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly Gs1DeterministicParser $productParser = new Gs1DeterministicParser(),
        ?ClockInterface $clock = null,
    ) {
        $this->clock = $clock ?? new SystemClock();
    }

    public function validate(
        ExtractionResult $extractionResult,
        ?\DateTimeImmutable $referenceDate = null,
    ): ValidationReport {
        $referenceDate ??= $this->clock->now();
        $referenceDay = $referenceDate->format('Y-m-d');

        // Parse raw codes into structured products
        $products = $this->productParser->parseProducts($extractionResult->productCodes);
        if ($products === []) {
            $products = self::rawProducts($extractionResult);
        }

        $order = $this->orderRepository->findByOrderNumber($extractionResult->orderNumber);

        if ($order === null) {
            return new ValidationReport(
                orderNumber: $extractionResult->orderNumber,
                extractedProducts: $products,
                discrepancies: [
                    new ValidationDiscrepancy(
                        type: DiscrepancyType::ORDER_NOT_FOUND,
                        sku: null,
                        message: sprintf('Order "%s" was not found.', $extractionResult->orderNumber),
                        context: ['order_number' => $extractionResult->orderNumber],
                    ),
                ],
                validatedAt: $this->clock->now(),
            );
        }

        /** @var array<string, list<ExtractedProduct>> $detectedBySku */
        $detectedBySku = [];
        foreach ($products as $product) {
            $detectedBySku[SkuNormalizer::normalize($product->sku)][] = $product;
        }

        $discrepancies = [];
        $expectedSkus = [];
        $expectedUnits = 0;
        $matchedUnits = 0;

        foreach ($order->lines as $line) {
            $normalizedSku = SkuNormalizer::normalize($line->sku);
            $expectedSkus[$normalizedSku] = true;
            $expectedUnits += $line->quantity;
            $units = $detectedBySku[$normalizedSku] ?? [];

            if ($units === []) {
                $discrepancies[] = new ValidationDiscrepancy(
                    type: DiscrepancyType::MISSING_PRODUCT,
                    sku: $line->sku,
                    message: sprintf(
                        'Product "%s" is missing from the capture (expected %d, detected 0).',
                        $line->sku,
                        $line->quantity
                    ),
                    context: ['expected' => $line->quantity, 'actual' => 0],
                );

                continue;
            }

            $actualQuantity = count($units);

            $matchedUnits += $this->countMatchedUnits($line, $units, $referenceDay);

            if ($actualQuantity !== $line->quantity) {
                $discrepancies[] = new ValidationDiscrepancy(
                    type: DiscrepancyType::QUANTITY_MISMATCH,
                    sku: $line->sku,
                    message: sprintf(
                        'Product "%s" quantity mismatch (expected %d, detected %d).',
                        $line->sku,
                        $line->quantity,
                        $actualQuantity
                    ),
                    context: ['expected' => $line->quantity, 'actual' => $actualQuantity],
                );
            }

            $batchDiscrepancy = $this->checkBatch($line, $units);
            if ($batchDiscrepancy !== null) {
                $discrepancies[] = $batchDiscrepancy;
            }

            $expirationDiscrepancy = $this->checkExpiration($line, $units, $referenceDay);
            if ($expirationDiscrepancy !== null) {
                $discrepancies[] = $expirationDiscrepancy;
            }
        }

        $unexpectedBySku = array_diff_key($detectedBySku, $expectedSkus);
        ksort($unexpectedBySku);

        foreach ($unexpectedBySku as $sku => $units) {
            $sku = (string) $sku;
            $discrepancies[] = new ValidationDiscrepancy(
                type: DiscrepancyType::UNEXPECTED_PRODUCT,
                sku: $sku,
                message: sprintf(
                    'Product "%s" is not part of the order (detected %d).',
                    $sku,
                    count($units)
                ),
                context: ['detected' => count($units)],
            );

            foreach ($units as $unit) {
                if ($this->isExpired($unit, $referenceDay)) {
                    $discrepancies[] = new ValidationDiscrepancy(
                        type: DiscrepancyType::EXPIRED_PRODUCT,
                        sku: $sku,
                        message: sprintf(
                            'Product "%s" expired on %s (reference date %s).',
                            $sku,
                            (string) $unit->expirationDate,
                            $referenceDay
                        ),
                        context: [
                            'expiration_date' => (string) $unit->expirationDate,
                            'reference_date' => $referenceDay,
                        ],
                    );
                    break;
                }
            }
        }

        return new ValidationReport(
            orderNumber: $order->orderNumber,
            extractedProducts: $products,
            discrepancies: $discrepancies,
            validatedAt: $this->clock->now(),
            expectedUnits: $expectedUnits,
            matchedUnits: $matchedUnits,
            expectedOrder: $order,
        );
    }

    /**
     * @return list<ExtractedProduct>
     */
    private static function rawProducts(ExtractionResult $extractionResult): array
    {
        return array_map(
            static fn ($code) => new ExtractedProduct(sku: $code->data, rawCodes: [$code]),
            $extractionResult->productCodes,
        );
    }

    /**
     * @param list<ExtractedProduct> $units
     */
    private function countMatchedUnits(
        ExpectedOrderLine $line,
        array $units,
        string $referenceDay,
    ): int {
        $matched = 0;

        foreach ($units as $unit) {
            if ($this->batchMatches($line, $unit) && !$this->isExpired($unit, $referenceDay)) {
                $matched++;
            }
        }

        return min($matched, $line->quantity);
    }

    /**
     * @param list<ExtractedProduct> $units
     */
    private function checkBatch(ExpectedOrderLine $line, array $units): ?ValidationDiscrepancy
    {
        if ($line->expectedBatch === null) {
            return null;
        }

        $actualBatches = [];
        $allMatch = true;

        foreach ($units as $unit) {
            $actualBatches[] = $unit->batchOrSerial ?? '(none)';

            if (!$this->batchMatches($line, $unit)) {
                $allMatch = false;
            }
        }

        if ($allMatch) {
            return null;
        }

        return new ValidationDiscrepancy(
            type: DiscrepancyType::BATCH_MISMATCH,
            sku: $line->sku,
            message: sprintf(
                'Product "%s" batch mismatch (expected "%s", detected "%s").',
                $line->sku,
                $line->expectedBatch,
                implode(', ', $actualBatches)
            ),
            context: [
                'expected_batch' => $line->expectedBatch,
                'actual_batches' => implode(', ', $actualBatches),
            ],
        );
    }

    /**
     * @param list<ExtractedProduct> $units
     */
    private function checkExpiration(
        ExpectedOrderLine $line,
        array $units,
        string $referenceDay,
    ): ?ValidationDiscrepancy {
        foreach ($units as $unit) {
            if (!$this->isExpired($unit, $referenceDay)) {
                continue;
            }

            return new ValidationDiscrepancy(
                type: DiscrepancyType::EXPIRED_PRODUCT,
                sku: $line->sku,
                message: sprintf(
                    'Product "%s" expired on %s (reference date %s).',
                    $line->sku,
                    (string) $unit->expirationDate,
                    $referenceDay
                ),
                context: [
                    'expiration_date' => (string) $unit->expirationDate,
                    'reference_date' => $referenceDay,
                ],
            );
        }

        return null;
    }

    private function batchMatches(ExpectedOrderLine $line, ExtractedProduct $unit): bool
    {
        if ($line->expectedBatch === null) {
            return true;
        }

        if ($unit->batchOrSerial === null) {
            return false;
        }

        return self::normalizeKey($unit->batchOrSerial) === self::normalizeKey($line->expectedBatch);
    }

    private function isExpired(ExtractedProduct $unit, string $referenceDay): bool
    {
        $expirationDate = $unit->expirationDate;

        if ($expirationDate === null || !self::isValidDate($expirationDate)) {
            return false;
        }

        return $expirationDate < $referenceDay;
    }

    private static function isValidDate(string $date): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }

    private static function normalizeKey(string $value): string
    {
        return strtoupper(trim($value));
    }
}
