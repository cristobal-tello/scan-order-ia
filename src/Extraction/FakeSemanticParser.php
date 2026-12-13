<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

/**
 * Stub implementation of SemanticParserInterface for testing the deterministic core.
 * Returns each raw code as an individual product with the data as SKU.
 * Will be replaced by the Gemini-backed implementation when the API key is available.
 */
final class FakeSemanticParser implements SemanticParserInterface
{
    /**
     * @param list<RawDecodedCode> $rawCodes
     * @return list<ExtractedProduct>
     */
    public function parseProducts(array $rawCodes, string $imagePath): array
    {
        $products = [];
        foreach ($rawCodes as $code) {
            $products[] = new ExtractedProduct(
                sku: $code->data,
                rawCodes: [$code],
            );
        }
        return $products;
    }
}
