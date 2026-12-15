<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

use ScanOrderIa\Capture\CapturedImage;
use ScanOrderIa\Extraction\Exception\NoProductsDetectedException;

final class CodeExtractor implements CodeExtractorInterface
{
    public function __construct(
        private readonly ImageCropperInterface $cropper,
        private readonly BarcodeDecoderInterface $decoder,
        private readonly SemanticParserInterface $semanticParser,
        private readonly OrderCodeValidator $orderValidator,
        private readonly BoundingBox $orderRegion,
        private readonly bool $fallbackOnly = false,
        private readonly ?BarcodeDecoderInterface $orderDecoder = null,
    ) {
    }

    public function extract(CapturedImage $image, ?\DateTimeImmutable $referenceDate = null): ExtractionResult
    {
        $tempFiles = [];

        try {
            // 1. Crop order region and decode to find order code
            $orderCrop = $this->cropper->crop($image->path, $this->orderRegion);
            $tempFiles[] = $orderCrop;

            $orderRegionCodes = ($this->orderDecoder ?? $this->decoder)->decode($orderCrop);
            $orderCode = $this->orderValidator->findOrderCode($orderRegionCodes, $referenceDate);

            // 2. Decode full image for all codes
            $allCodes = $this->decoder->decode($image->path);

            // 3. Exclude the order code from product codes
            $productCodes = array_values(array_filter(
                $allCodes,
                static fn (RawDecodedCode $c): bool => $c->data !== $orderCode->data
            ));

            // 4. Parse products via semantic parser (or fallback logic)
            $aiInvoked = $this->semanticParser->isAiBacked()
                && !($this->fallbackOnly && $productCodes !== []);
            $products = $this->resolveProducts($productCodes, $image->path);

            return new ExtractionResult(
                orderNumber: $orderCode->data,
                rawOrderCode: $orderCode,
                products: $products,
                extractedAt: new \DateTimeImmutable(),
                aiInvoked: $aiInvoked,
            );
        } finally {
            foreach ($tempFiles as $file) {
                if (file_exists($file)) {
                    unlink($file);
                }
            }
        }
    }

    /**
     * @param list<RawDecodedCode> $productCodes
     * @return list<ExtractedProduct>
     */
    private function resolveProducts(array $productCodes, string $imagePath): array
    {
        if ($this->fallbackOnly && $productCodes !== []) {
            // AI-backed parser in on-demand mode: never call the model when codes exist.
            if ($this->semanticParser->isAiBacked()) {
                return $this->rawProducts($productCodes);
            }

            // Deterministic parser: enrich the codes (e.g. GS1 element strings) without network.
            $products = $this->semanticParser->parseProducts($productCodes, $imagePath);

            return $products !== [] ? $products : $this->rawProducts($productCodes);
        }

        // Hybrid mode: always call semantic parser, or fallback-only with no codes
        $products = $this->semanticParser->parseProducts($productCodes, $imagePath);

        if ($products === []) {
            throw new NoProductsDetectedException('No products detected by decoder or semantic parser.');
        }

        return $products;
    }

    /**
     * @param list<RawDecodedCode> $productCodes
     * @return list<ExtractedProduct>
     */
    private function rawProducts(array $productCodes): array
    {
        $products = [];
        foreach ($productCodes as $code) {
            $products[] = new ExtractedProduct(
                sku: $code->data,
                rawCodes: [$code],
            );
        }

        return $products;
    }
}
