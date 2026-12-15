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
        ?string $project = null,
        ?string $location = null,
    ): CodeExtractor {
        $config = ExtractionConfig::fromFile($configPath);

        $resolvedProject = $project !== null && trim($project) !== '' ? trim($project) : $config->aiProject;
        $resolvedLocation = $location !== null && trim($location) !== '' ? trim($location) : $config->aiLocation;

        $cropper = new ImagickImageCropper();

        $linearDecoder = new ZbarBarcodeDecoder(
            binary: $config->decoderBinary,
            timeoutSeconds: $config->decoderTimeoutSeconds,
            bands: $config->decoderBands,
        );

        $decoder = new CompositeBarcodeDecoder([
            $linearDecoder,
            new DmtxBarcodeDecoder(
                binary: $config->decoderDataMatrixBinary,
                timeoutSeconds: $config->decoderDataMatrixTimeoutSeconds,
                scanGapPixels: $config->decoderDataMatrixScanGap,
            ),
        ]);

        $semanticParser = self::createSemanticParser($config, $httpClient, $apiKey, $resolvedProject, $resolvedLocation);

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
            orderDecoder: $linearDecoder,
        );
    }

    private static function createSemanticParser(
        ExtractionConfig $config,
        HttpClientInterface $httpClient,
        string $apiKey,
        string $project,
        string $location,
    ): SemanticParserInterface {
        if (!$config->aiEnabled) {
            return new Gs1DeterministicParser();
        }

        if (!in_array($config->aiProvider, ['gemini', 'vertex'], true)) {
            throw new InvalidConfigException(sprintf(
                'Unsupported AI provider: "%s". Supported providers: "gemini", "vertex".',
                $config->aiProvider,
            ));
        }

        if ($config->aiProvider === 'vertex' && trim($project) === '') {
            throw new InvalidConfigException(
                'Config key "ai.project" (or GEMINI_PROJECT_ID) is required when ai.provider is "vertex".'
            );
        }

        return new GeminiSemanticParser(
            httpClient: $httpClient,
            apiKey: $apiKey,
            model: $config->aiModel,
            temperature: $config->aiTemperature,
            timeoutSeconds: $config->aiTimeoutSeconds,
            provider: $config->aiProvider,
            project: $project,
            location: $location,
        );
    }
}
