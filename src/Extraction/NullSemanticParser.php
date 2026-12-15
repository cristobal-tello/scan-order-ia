<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

final class NullSemanticParser implements SemanticParserInterface
{
    /**
     * @param list<RawDecodedCode> $rawCodes
     * @return list<ExtractedProduct>
     */
    public function parseProducts(array $rawCodes, string $imagePath): array
    {
        return [];
    }

    public function isAiBacked(): bool
    {
        return false;
    }
}
