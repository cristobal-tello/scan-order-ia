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

        /** @var array<string, array{gs1: ?Gs1ParsedData, raw: list<RawDecodedCode>, originalData: string}> $byGtin */
        $byGtin = [];
        /** @var list<array{gs1: ?Gs1ParsedData, raw: list<RawDecodedCode>, originalData: string}> $noGtin */
        $noGtin = [];

        foreach ($rawCodes as $code) {
            $gs1 = Gs1ElementStringParser::parse($code->data);

            if ($gs1 !== null && $gs1->gtin !== null) {
                $normalizedGtin = $gs1->gtin;
                if (isset($byGtin[$normalizedGtin])) {
                    $existing = $byGtin[$normalizedGtin];
                    $existing['raw'][] = $code;
                    $existing['gs1'] = self::mergeGs1($existing['gs1'], $gs1);
                    $byGtin[$normalizedGtin] = $existing;
                } else {
                    $byGtin[$normalizedGtin] = [
                        'gs1' => $gs1,
                        'raw' => [$code],
                        'originalData' => $code->data,
                    ];
                }
            } else {
                // Check if a plain EAN can be matched to an existing GS1 GTIN
                $matchedGtin = self::findMatchingGtin($code->data, $byGtin);
                if ($matchedGtin !== null) {
                    $byGtin[$matchedGtin]['raw'][] = $code;
                } else {
                    $noGtin[] = [
                        'gs1' => $gs1,
                        'raw' => [$code],
                        'originalData' => $code->data,
                    ];
                }
            }
        }

        // Second pass: check if any no-GTIN plain codes match a GTIN added later
        $remaining = [];
        foreach ($noGtin as $entry) {
            $matchedGtin = self::findMatchingGtin($entry['originalData'], $byGtin);
            if ($matchedGtin !== null) {
                foreach ($entry['raw'] as $rawCode) {
                    $byGtin[$matchedGtin]['raw'][] = $rawCode;
                }
            } else {
                $remaining[] = $entry;
            }
        }

        /** @var list<ExtractedProduct> $products */
        $products = [];

        foreach ($byGtin as $gtin => $entry) {
            $gs1 = $entry['gs1'];
            $products[] = new ExtractedProduct(
                sku: $gtin,
                batchOrSerial: $gs1 !== null ? $gs1->batch : null,
                manufacturingDate: $gs1 !== null ? $gs1->manufacturingDate : null,
                expirationDate: $gs1 !== null ? $gs1->expirationDate : null,
                rawCodes: $entry['raw'],
            );
        }

        foreach ($remaining as $entry) {
            $gs1 = $entry['gs1'];
            $products[] = new ExtractedProduct(
                sku: $entry['originalData'],
                batchOrSerial: $gs1 !== null ? $gs1->batch : null,
                manufacturingDate: $gs1 !== null ? $gs1->manufacturingDate : null,
                expirationDate: $gs1 !== null ? $gs1->expirationDate : null,
                rawCodes: $entry['raw'],
            );
        }

        return $products;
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

    /**
     * Check if a plain code value (e.g. EAN-13 "0730822254878") matches any GTIN-14 key
     * in the lookup table. Matching is done by padding the code to 14 digits.
     *
     * @param array<string, mixed> $gtinLookup
     */
    private static function findMatchingGtin(string $codeData, array $gtinLookup): ?string
    {
        if ($gtinLookup === []) {
            return null;
        }

        $trimmed = trim($codeData);
        if ($trimmed === '' || !ctype_digit($trimmed)) {
            return null;
        }

        $padded = str_pad($trimmed, 14, '0', STR_PAD_LEFT);

        return isset($gtinLookup[$padded]) ? $padded : null;
    }
}
