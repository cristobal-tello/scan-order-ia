<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

/**
 * Aggregates several decoders (for example zbarimg for 1D and dmtxread for Data Matrix)
 * behind a single BarcodeDecoderInterface.
 */
final class CompositeBarcodeDecoder implements BarcodeDecoderInterface
{
    /**
     * @param list<BarcodeDecoderInterface> $decoders
     */
    public function __construct(
        private readonly array $decoders,
    ) {
        if ($decoders === []) {
            throw new \InvalidArgumentException('CompositeBarcodeDecoder requires at least one decoder.');
        }
    }

    /**
     * @return list<RawDecodedCode>
     */
    public function decode(string $imagePath): array
    {
        /** @var array<string, RawDecodedCode> $merged */
        $merged = [];

        foreach ($this->decoders as $decoder) {
            foreach ($decoder->decode($imagePath) as $code) {
                $key = $code->symbology . '|' . $code->data;
                $existing = $merged[$key] ?? null;

                if ($existing === null) {
                    $merged[$key] = $code;

                    continue;
                }

                // Prefer the result with a band-derived vertical position.
                if ($existing->centerY === 0 && $code->centerY > 0) {
                    $merged[$key] = $code;
                }
            }
        }

        return array_values($merged);
    }
}
