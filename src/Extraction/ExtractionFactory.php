<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

use Psr\Clock\ClockInterface;

final class ExtractionFactory
{
    public static function fromConfigFile(string $configPath, ?ClockInterface $clock = null): CodeExtractor
    {
        $config = ExtractionConfig::fromFile($configPath);

        $decoder = new ZxingBarcodeDecoder(
            timeoutSeconds: $config->decoderTimeoutSeconds,
        );

        return new CodeExtractor(
            cropper: new ImagickImageCropper(),
            decoder: $decoder,
            orderValidator: new OrderCodeValidator(
                requiredSymbology: $config->orderBarcodeSymbology,
                yearPrefixDigits: $config->yearPrefixDigits,
                transitionDays: $config->transitionDays,
                clock: $clock,
            ),
            orderRegion: new BoundingBox(
                x: $config->orderRegionX,
                y: $config->orderRegionY,
                width: $config->orderRegionWidth,
                height: $config->orderRegionHeight,
            ),
            clock: $clock,
            enabledProductSymbologies: $config->enabledProductSymbologies,
        );
    }
}
