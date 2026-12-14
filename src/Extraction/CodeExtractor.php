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
    ) {
    }

    public function extract(CapturedImage $image, ?\DateTimeImmutable $referenceDate = null): ExtractionResult
    {
        $tempFiles = [];

        try {
            // 1. Crop order region and decode to find order code
            $orderCrop = $this->cropper->crop($image->path, $this->orderRegion);
            $tempFiles[] = $orderCrop;

            $orderRegionCodes = $this->decoder->decode($orderCrop);
            $orderCode = $this->orderValidator->findOrderCode($orderRegionCodes, $referenceDate);

            // 2. Decode full image for all codes
            $allCodes = $this->decoder->decode($image->path);

            // 3. Exclude the order code from product codes
            $productCodes = array_values(array_filter(
                $allCodes,
                static fn (RawDecodedCode $c): bool => $c->data !== $orderCode->data
            ));

            // 4. Parse products via semantic parser (or fallback logic)
            $aiInvoked = !($this->fallbackOnly && $productCodes !== []);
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
            // In fallback-only mode with codes available, build products locally
            $products = [];
            foreach ($productCodes as $code) {
                $products[] = new ExtractedProduct(
                    sku: $code->data,
                    rawCodes: [$code],
                );
            }
            return $products;
        }

        // Hybrid mode: always call semantic parser, or fallback-only with no codes
        $products = $this->semanticParser->parseProducts($productCodes, $imagePath);

        if ($products === []) {
            throw new NoProductsDetectedException('No products detected by decoder or semantic parser.');
        }

        return $products;
    }
}
