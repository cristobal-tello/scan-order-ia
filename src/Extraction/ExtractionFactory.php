<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

final class ExtractionFactory
{
    public static function fromConfigFile(string $configPath): CodeExtractor
    {
        $config = ExtractionConfig::fromFile($configPath);

        $decoder = new PreprocessingBarcodeDecoder(
            new ZxingBarcodeDecoder(
                timeoutSeconds: $config->decoderTimeoutSeconds,
            ),
        );

        return new CodeExtractor(
            cropper: new ImagickImageCropper(),
            decoder: $decoder,
            orderValidator: new OrderCodeValidator(
                requiredSymbology: $config->orderBarcodeSymbology,
                yearPrefixDigits: $config->yearPrefixDigits,
                transitionDays: $config->transitionDays,
            ),
            orderRegion: new BoundingBox(
                x: $config->orderRegionX,
                y: $config->orderRegionY,
                width: $config->orderRegionWidth,
                height: $config->orderRegionHeight,
            ),
        );
    }
}
