<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

use ScanOrderIa\Capture\CapturedImage;

final class CodeExtractor implements CodeExtractorInterface
{
    /**
     * Product symbologies allowed by domain rule.
     *
     * @var list<string>
     */
    private const PRODUCT_SYMBOLOGIES = ['DataMatrix', 'EAN-13', 'EAN-8', 'CODE-128'];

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
            // Pass 1: Crop order region and find the order barcode
            $orderCrop = $this->cropper->crop($image->path, $this->orderRegion);
            $tempFiles[] = $orderCrop;

            $orderRegionCodes = $this->decoder->decode(
                $orderCrop,
                formats: [$this->orderValidator->requiredSymbology()],
                preprocess: true,
            );
            $orderCode = $this->orderValidator->findOrderCode($orderRegionCodes, $referenceDate);

            // Pass 2: Full image — only allowed product symbologies
            // (DataMatrix and EAN), original + adaptive threshold.
            $allCodes = $this->decoder->decode(
                $image->path,
                formats: self::PRODUCT_SYMBOLOGIES,
                preprocess: true,
            );

            $productCodes = array_values(array_filter(
                $allCodes,
                static fn (RawDecodedCode $c): bool => $c->data !== $orderCode->data
                    && in_array($c->symbology, self::PRODUCT_SYMBOLOGIES, true)
                    && self::isProductCode($c),
            ));

            // Remove codes whose data is a substring of another code (e.g. an
            // EAN-13 that appears inside a DataMatrix GS1 element string).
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
     * CODE-128 codes that are not valid GTINs and not GS1 element strings are
     * likely shipping/tracking labels, not product codes.
     */
    private static function isProductCode(RawDecodedCode $code): bool
    {
        if ($code->symbology !== 'CODE-128') {
            return true;
        }

        $data = trim($code->data);

        // GS1-128 (starts with AI) or valid GTIN → product code
        if (Gs1ElementStringParser::parse($data) !== null) {
            return true;
        }

        return Gs1ElementStringParser::isValidGtin($data);
    }

    /**
     * @param list<RawDecodedCode> $codes
     * @return list<RawDecodedCode>
     */
    private static function removeSubstringCodes(array $codes): array
    {
        return array_values(array_filter($codes, static function (RawDecodedCode $code) use ($codes): bool {
            foreach ($codes as $other) {
                if ($other !== $code && strlen($other->data) > strlen($code->data) && str_contains($other->data, $code->data)) {
                    return false;
                }
            }

            return true;
        }));
    }
}
