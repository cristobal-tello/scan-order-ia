<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

use ScanOrderIa\Capture\CapturedImage;

final class CodeExtractor implements CodeExtractorInterface
{
    public function __construct(
        private readonly ImageCropperInterface $cropper,
        private readonly BarcodeDecoderInterface $decoder,
        private readonly OrderCodeValidator $orderValidator,
        private readonly BoundingBox $orderRegion,
    ) {
    }

    public function extract(CapturedImage $image, ?\DateTimeImmutable $referenceDate = null): ExtractionResult
    {
        $tempFiles = [];

        try {
            // 1. Find order code in the order region
            $orderCrop = $this->cropper->crop($image->path, $this->orderRegion);
            $tempFiles[] = $orderCrop;

            $orderRegionCodes = $this->decoder->decode($orderCrop);
            $orderCode = $this->orderValidator->findOrderCode($orderRegionCodes, $referenceDate);

            // 2. Decode full image and exclude the order code
            $allCodes = $this->decoder->decode($image->path);

            $productCodes = array_values(array_filter(
                $allCodes,
                static fn (RawDecodedCode $c): bool => $c->data !== $orderCode->data
            ));

            // Remove codes whose data is a substring of another code (e.g. a batch
            // number printed as a standalone CODE-128 that also appears inside a
            // DataMatrix GS1 element string).
            $productCodes = self::removeSubstringCodes($productCodes);

            return new ExtractionResult(
                orderNumber: $orderCode->data,
                rawOrderCode: $orderCode,
                productCodes: $productCodes,
                extractedAt: new \DateTimeImmutable(),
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
     * @param list<RawDecodedCode> $codes
     * @return list<RawDecodedCode>
     */
    private static function removeSubstringCodes(array $codes): array
    {
        return array_values(array_filter($codes, static function (RawDecodedCode $code) use ($codes): bool {
            foreach ($codes as $other) {
                if ($other !== $code && str_contains($other->data, $code->data)) {
                    return false;
                }
            }

            return true;
        }));
    }
}
