<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

use Psr\Clock\ClockInterface;
use ScanOrderIa\Capture\CapturedImage;
use ScanOrderIa\Clock\SystemClock;

final class CodeExtractor implements CodeExtractorInterface
{
    private readonly ClockInterface $clock;

    /** @var list<string> */
    private readonly array $enabledProductSymbologies;

    /**
     * @param list<string>|null $enabledProductSymbologies Symbologies to decode/accept. Defaults to all product formats.
     */
    public function __construct(
        private readonly ImageCropperInterface $cropper,
        private readonly BarcodeDecoderInterface $decoder,
        private readonly OrderCodeValidatorInterface $orderValidator,
        private readonly BoundingBox $orderRegion,
        ?ClockInterface $clock = null,
        private readonly ProductCodeFilterInterface $productCodeFilter = new Gs1ProductCodeFilter(),
        ?array $enabledProductSymbologies = null,
    ) {
        $this->clock = $clock ?? new SystemClock();
        $this->enabledProductSymbologies = $enabledProductSymbologies ?? Symbology::productFormats();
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

            // Pass 2: Full image — enabled product symbologies, with preprocessing.
            $allCodes = $this->decoder->decode(
                $image->path,
                formats: $this->enabledProductSymbologies,
                preprocess: true,
            );

            $filter = $this->productCodeFilter;
            $enabledSymbologies = $this->enabledProductSymbologies;
            $productCodes = array_values(array_filter(
                $allCodes,
                static fn (RawDecodedCode $c): bool => $c->data !== $orderCode->data
                    && in_array($c->symbology, $enabledSymbologies, true)
                    && $filter->isProductCode($c),
            ));

            // Remove codes whose data is a substring of another code (e.g. an
            // EAN-13 that appears inside a DataMatrix GS1 element string).
            $productCodes = self::removeSubstringCodes($productCodes);

            return new ExtractionResult(
                orderNumber: $orderCode->data,
                rawOrderCode: $orderCode,
                productCodes: $productCodes,
                extractedAt: $this->clock->now(),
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
                if ($other !== $code && strlen($other->data) > strlen($code->data) && str_contains($other->data, $code->data)) {
                    return false;
                }
            }

            return true;
        }));
    }
}
