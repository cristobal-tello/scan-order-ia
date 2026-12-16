<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

final class Gs1DeterministicParser
{
    /**
     * @param list<RawDecodedCode> $rawCodes
     * @return list<ExtractedProduct>
     */
    public function parseProducts(array $rawCodes): array
    {
        if ($rawCodes === []) {
            return [];
        }

        /** @var list<array{gs1: Gs1ParsedData, raw: list<RawDecodedCode>, originalData: string}> $gs1Entries */
        $gs1Entries = [];
        /** @var list<array{gs1: ?Gs1ParsedData, raw: list<RawDecodedCode>, originalData: string}> $unmatched */
        $unmatched = [];

        foreach ($rawCodes as $code) {
            $gs1 = Gs1ElementStringParser::parse($code->data);

            if ($gs1 !== null && $gs1->gtin !== null) {
                $index = self::findMergeIndex($gs1Entries, $gs1, $code);
                if ($index !== null) {
                    $gs1Entries[$index]['raw'][] = $code;
                    $gs1Entries[$index]['gs1'] = self::mergeGs1($gs1Entries[$index]['gs1'], $gs1);
                } else {
                    $gs1Entries[] = [
                        'gs1' => $gs1,
                        'raw' => [$code],
                        'originalData' => $code->data,
                    ];
                }

                continue;
            }

            $index = self::findGtinEntryIndex($gs1Entries, $code->data);
            if ($index !== null) {
                $gs1Entries[$index]['raw'][] = $code;

                continue;
            }

            // Standalone GTIN (e.g. EAN-13 without GS1 wrapper): promote to
            // gs1Entry so DataMatrix codes with batch/expiry can pair with it.
            $trimmedData = trim($code->data);
            if (Gs1ElementStringParser::isValidGtin($trimmedData)) {
                $gs1Entries[] = [
                    'gs1' => new Gs1ParsedData(
                        gtin: str_pad($trimmedData, 14, '0', STR_PAD_LEFT),
                        batch: null,
                        manufacturingDate: null,
                        expirationDate: null,
                        serialNumber: null,
                    ),
                    'raw' => [$code],
                    'originalData' => $code->data,
                ];

                continue;
            }

            $unmatched[] = [
                'gs1' => $gs1,
                'raw' => [$code],
                'originalData' => $code->data,
            ];
        }

        // Second pass: plain codes that appeared before their GTIN entry.
        $remaining = [];
        foreach ($unmatched as $entry) {
            $index = self::findGtinEntryIndex($gs1Entries, $entry['originalData']);
            if ($index !== null) {
                foreach ($entry['raw'] as $rawCode) {
                    $gs1Entries[$index]['raw'][] = $rawCode;
                }
            } else {
                $remaining[] = $entry;
            }
        }

        // Third pass: pair GS1 entries that have batch/expiry but no GTIN
        // with GTIN entries that lack batch, using spatial proximity when
        // position data is available (DataMatrix + EAN on the same box are
        // physically close to each other).
        $stillRemaining = [];
        foreach ($remaining as $entry) {
            $gs1 = $entry['gs1'];
            if ($gs1 === null || ($gs1->batch === null && $gs1->expirationDate === null)) {
                $stillRemaining[] = $entry;
                continue;
            }

            $bestIndex = self::findClosestUnpairedGtinEntry($entry, $gs1Entries);

            if ($bestIndex !== null) {
                $gs1Entries[$bestIndex]['gs1'] = self::mergeGs1($gs1Entries[$bestIndex]['gs1'], $gs1);
                foreach ($entry['raw'] as $rawCode) {
                    $gs1Entries[$bestIndex]['raw'][] = $rawCode;
                }
            } else {
                $stillRemaining[] = $entry;
            }
        }
        $remaining = $stillRemaining;

        /** @var list<ExtractedProduct> $products */
        $products = [];

        foreach ($gs1Entries as $entry) {
            $products[] = new ExtractedProduct(
                sku: $entry['gs1']->gtin ?? $entry['originalData'],
                batchOrSerial: $entry['gs1']->batch ?? $entry['gs1']->serialNumber,
                manufacturingDate: $entry['gs1']->manufacturingDate,
                expirationDate: $entry['gs1']->expirationDate,
                rawCodes: $entry['raw'],
                packagingDate: $entry['gs1']->packagingDate,
                bestBeforeDate: $entry['gs1']->bestBeforeDate,
            );
        }

        foreach ($remaining as $entry) {
            $gs1 = $entry['gs1'];
            $products[] = new ExtractedProduct(
                sku: $entry['originalData'],
                batchOrSerial: $gs1?->batch ?? $gs1?->serialNumber,
                manufacturingDate: $gs1?->manufacturingDate,
                expirationDate: $gs1?->expirationDate,
                rawCodes: $entry['raw'],
                packagingDate: $gs1?->packagingDate,
                bestBeforeDate: $gs1?->bestBeforeDate,
            );
        }

        return $products;
    }

    /**
     * @param list<array{gs1: Gs1ParsedData, raw: list<RawDecodedCode>, originalData: string}> $entries
     */
    private static function findMergeIndex(array $entries, Gs1ParsedData $candidate, ?RawDecodedCode $candidateCode = null): ?int
    {
        $fallback = null;

        foreach ($entries as $index => $entry) {
            if ($entry['gs1']->gtin !== $candidate->gtin) {
                continue;
            }

            if (self::sameValue($entry['gs1']->batch, $candidate->batch)
                && self::sameValue($entry['gs1']->serialNumber, $candidate->serialNumber)) {
                // Same GTIN+batch+serial: only merge if physically close
                // (two identical boxes should stay separate)
                if ($candidateCode !== null && self::arePhysicallySeparate($entry['raw'][0] ?? null, $candidateCode)) {
                    continue;
                }

                return $index;
            }

            if ($fallback === null
                && self::valuesCompatible($entry['gs1']->batch, $candidate->batch)
                && self::valuesCompatible($entry['gs1']->serialNumber, $candidate->serialNumber)) {
                $fallback = $index;
            }
        }

        return $fallback;
    }

    private static function arePhysicallySeparate(?RawDecodedCode $a, ?RawDecodedCode $b): bool
    {
        $centerA = self::codeCenter($a);
        $centerB = self::codeCenter($b);

        if ($centerA === null || $centerB === null) {
            return false;
        }

        $dx = $centerA[0] - $centerB[0];
        $dy = $centerA[1] - $centerB[1];
        $distSq = $dx * $dx + $dy * $dy;

        // Min separation: use the larger barcode's width as threshold
        $sizeA = self::codeWidth($a);
        $sizeB = self::codeWidth($b);
        $threshold = max($sizeA, $sizeB, 100.0);

        return $distSq > ($threshold * $threshold);
    }

    private static function codeWidth(?RawDecodedCode $code): float
    {
        if ($code === null || $code->position === null) {
            return 100.0;
        }

        $pos = $code->position;
        if (!isset($pos['topLeft']['x'], $pos['topRight']['x'], $pos['topLeft']['y'], $pos['topRight']['y'])) {
            return 100.0;
        }

        $dx = (float) $pos['topRight']['x'] - (float) $pos['topLeft']['x'];
        $dy = (float) $pos['topRight']['y'] - (float) $pos['topLeft']['y'];

        return max(($dx * $dx + $dy * $dy) ** 0.5, 50.0);
    }

    /**
     * @param list<array{gs1: Gs1ParsedData, raw: list<RawDecodedCode>, originalData: string}> $entries
     */
    private static function findGtinEntryIndex(array $entries, string $codeData): ?int
    {
        if ($entries === []) {
            return null;
        }

        $trimmed = trim($codeData);
        if ($trimmed === '' || !Gs1ElementStringParser::isValidGtin($trimmed)) {
            return null;
        }

        $padded = str_pad($trimmed, 14, '0', STR_PAD_LEFT);

        foreach ($entries as $index => $entry) {
            if ($entry['gs1']->gtin === $padded) {
                return $index;
            }
        }

        return null;
    }

    private static function sameValue(?string $left, ?string $right): bool
    {
        return self::normalizeKey($left) === self::normalizeKey($right);
    }

    private static function valuesCompatible(?string $left, ?string $right): bool
    {
        return $left === null || $right === null || self::sameValue($left, $right);
    }

    private static function normalizeKey(?string $value): string
    {
        return $value === null ? '' : strtoupper(trim($value));
    }

    private static function mergeGs1(?Gs1ParsedData $existing, Gs1ParsedData $new): Gs1ParsedData
    {
        if ($existing === null) {
            return $new;
        }

        return new Gs1ParsedData(
            gtin: $existing->gtin ?? $new->gtin,
            batch: $existing->batch ?? $new->batch,
            manufacturingDate: $existing->manufacturingDate ?? $new->manufacturingDate,
            expirationDate: $existing->expirationDate ?? $new->expirationDate,
            serialNumber: $existing->serialNumber ?? $new->serialNumber,
            packagingDate: $existing->packagingDate ?? $new->packagingDate,
            bestBeforeDate: $existing->bestBeforeDate ?? $new->bestBeforeDate,
        );
    }

    /**
     * Find the closest GTIN entry (without batch) to a DataMatrix entry,
     * using spatial proximity when position data is available.
     *
     * @param array{gs1: ?Gs1ParsedData, raw: list<RawDecodedCode>, originalData: string} $dmEntry
     * @param list<array{gs1: Gs1ParsedData, raw: list<RawDecodedCode>, originalData: string}> $gtinEntries
     */
    private static function findClosestUnpairedGtinEntry(array $dmEntry, array $gtinEntries): ?int
    {
        $candidates = [];
        foreach ($gtinEntries as $index => $gtinEntry) {
            if ($gtinEntry['gs1']->batch !== null) {
                continue;
            }
            $candidates[] = $index;
        }

        if ($candidates === []) {
            return null;
        }

        if (count($candidates) === 1) {
            return $candidates[0];
        }

        // Multiple candidates — use spatial proximity if positions are available
        $dmCenter = self::codeCenter($dmEntry['raw'][0] ?? null);
        if ($dmCenter === null) {
            return $candidates[0];
        }

        $bestIndex = null;
        $bestDist = PHP_FLOAT_MAX;

        foreach ($candidates as $index) {
            $gtinCenter = self::codeCenter($gtinEntries[$index]['raw'][0] ?? null);
            if ($gtinCenter === null) {
                continue;
            }

            $dist = ($dmCenter[0] - $gtinCenter[0]) ** 2 + ($dmCenter[1] - $gtinCenter[1]) ** 2;
            if ($dist < $bestDist) {
                $bestDist = $dist;
                $bestIndex = $index;
            }
        }

        return $bestIndex ?? $candidates[0];
    }

    /**
     * @return array{0: float, 1: float}|null Center point [x, y]
     */
    private static function codeCenter(?RawDecodedCode $code): ?array
    {
        if ($code === null || $code->position === null) {
            return null;
        }

        $pos = $code->position;
        $corners = ['topLeft', 'topRight', 'bottomRight', 'bottomLeft'];
        $sumX = 0.0;
        $sumY = 0.0;
        $count = 0;

        foreach ($corners as $corner) {
            if (isset($pos[$corner]['x'], $pos[$corner]['y'])) {
                $sumX += (float) $pos[$corner]['x'];
                $sumY += (float) $pos[$corner]['y'];
                $count++;
            }
        }

        if ($count === 0) {
            return null;
        }

        return [$sumX / $count, $sumY / $count];
    }
}
