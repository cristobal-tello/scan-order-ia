<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

interface SemanticParserInterface
{
    /**
     * Parses raw decoded codes (possibly empty) and the source image into structured products.
     * When $rawCodes is empty, the implementation should attempt visual extraction from the image.
     *
     * @param list<RawDecodedCode> $rawCodes
     * @return list<ExtractedProduct>
     */
    public function parseProducts(array $rawCodes, string $imagePath): array;

    /**
     * Whether this parser performs a remote AI call.
     *
     * Deterministic parsers (GS1 element strings, null parser) return false so that the
     * orchestration and telemetry can distinguish offline decoding from real AI usage.
     */
    public function isAiBacked(): bool;
}
