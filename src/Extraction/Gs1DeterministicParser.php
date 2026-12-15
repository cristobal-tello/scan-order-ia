<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

final class Gs1DeterministicParser implements SemanticParserInterface
{
    public function isAiBacked(): bool
    {
        return false;
    }

    /**
     * @param list<RawDecodedCode> $rawCodes
     * @return list<ExtractedProduct>
     */
    public function parseProducts(array $rawCodes, string $imagePath): array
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
                $index = self::findMergeIndex($gs1Entries, $gs1);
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

        /** @var list<ExtractedProduct> $products */
        $products = [];

        foreach ($gs1Entries as $entry) {
            $products[] = new ExtractedProduct(
                sku: $entry['gs1']->gtin ?? $entry['originalData'],
                batchOrSerial: $entry['gs1']->batch ?? $entry['gs1']->serialNumber,
                manufacturingDate: $entry['gs1']->manufacturingDate,
                expirationDate: $entry['gs1']->expirationDate,
                rawCodes: $entry['raw'],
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
            );
        }

        return $products;
    }

    /**
     * @param list<array{gs1: Gs1ParsedData, raw: list<RawDecodedCode>, originalData: string}> $entries
     */
    private static function findMergeIndex(array $entries, Gs1ParsedData $candidate): ?int
    {
        $fallback = null;

        foreach ($entries as $index => $entry) {
            if ($entry['gs1']->gtin !== $candidate->gtin) {
                continue;
            }

            if (self::sameValue($entry['gs1']->batch, $candidate->batch)
                && self::sameValue($entry['gs1']->serialNumber, $candidate->serialNumber)) {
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
        );
    }
}
