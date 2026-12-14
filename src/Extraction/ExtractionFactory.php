<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

use ScanOrderIa\Extraction\Exception\InvalidConfigException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class ExtractionFactory
{
    public static function fromConfigFile(
        string $configPath,
        HttpClientInterface $httpClient,
        string $apiKey,
    ): CodeExtractor {
        $config = ExtractionConfig::fromFile($configPath);

        $cropper = new ImagickImageCropper();

        $decoder = new ZbarBarcodeDecoder(
            binary: $config->decoderBinary,
            timeoutSeconds: $config->decoderTimeoutSeconds,
            bands: $config->decoderBands,
        );

        $semanticParser = self::createSemanticParser($config, $httpClient, $apiKey);

        $orderValidator = new OrderCodeValidator(
            requiredSymbology: $config->orderBarcodeSymbology,
            yearPrefixDigits: $config->yearPrefixDigits,
            transitionDays: $config->transitionDays,
        );

        $orderRegion = new BoundingBox(
            x: $config->orderRegionX,
            y: $config->orderRegionY,
            width: $config->orderRegionWidth,
            height: $config->orderRegionHeight,
        );

        return new CodeExtractor(
            cropper: $cropper,
            decoder: $decoder,
            semanticParser: $semanticParser,
            orderValidator: $orderValidator,
            orderRegion: $orderRegion,
            fallbackOnly: $config->aiFallbackOnly,
        );
    }

    private static function createSemanticParser(
        ExtractionConfig $config,
        HttpClientInterface $httpClient,
        string $apiKey,
    ): SemanticParserInterface {
        if (!$config->aiEnabled) {
            return new NullSemanticParser();
        }

        if ($config->aiProvider !== 'gemini') {
            throw new InvalidConfigException(sprintf(
                'Unsupported AI provider: "%s". Only "gemini" is supported.',
                $config->aiProvider,
            ));
        }

        return new GeminiSemanticParser(
            httpClient: $httpClient,
            apiKey: $apiKey,
            model: $config->aiModel,
            temperature: $config->aiTemperature,
            timeoutSeconds: $config->aiTimeoutSeconds,
        );
    }
}
