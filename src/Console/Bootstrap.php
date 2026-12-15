<?php

declare(strict_types=1);

namespace ScanOrderIa\Console;

use ScanOrderIa\Capture\ImageSourceFactory;
use ScanOrderIa\Capture\ImageSourceInterface;
use ScanOrderIa\Extraction\CodeExtractorInterface;
use ScanOrderIa\Extraction\ExtractionConfig;
use ScanOrderIa\Extraction\ExtractionFactory;
use ScanOrderIa\Telemetry\AuditLoggerInterface;
use ScanOrderIa\Telemetry\JsonLinesAuditLogger;
use ScanOrderIa\Telemetry\LoggingConfig;
use ScanOrderIa\Telemetry\NullAuditLogger;
use ScanOrderIa\Validation\JsonOrderRepository;
use ScanOrderIa\Validation\OrderValidator;
use ScanOrderIa\Validation\OrderValidatorInterface;
use Symfony\Component\HttpClient\HttpClient;

final class Bootstrap
{
    /**
     * @return array{
     *     imageSource: ImageSourceInterface,
     *     codeExtractor: CodeExtractorInterface,
     *     orderValidator: OrderValidatorInterface,
     *     auditLogger: AuditLoggerInterface,
     *     aiModel: string
     * }
     */
    public static function createServices(string $configDir = 'config'): array
    {
        $projectRoot = dirname(__DIR__, 2);

        $envFile = $projectRoot . '/.env';
        if (file_exists($envFile)) {
            $dotenv = \Dotenv\Dotenv::createUnsafeImmutable($projectRoot);
            $dotenv->safeLoad();
        }

        $apiKey = getenv('GEMINI_API_KEY');
        $apiKey = is_string($apiKey) ? trim($apiKey) : '';

        $projectId = getenv('GEMINI_PROJECT_ID');
        $projectId = is_string($projectId) && trim($projectId) !== '' ? trim($projectId) : null;

        $location = getenv('GEMINI_LOCATION');
        $location = is_string($location) && trim($location) !== '' ? trim($location) : null;

        $devicesConfigPath = rtrim($configDir, '/') . '/devices.json';
        $extractionConfigPath = rtrim($configDir, '/') . '/extraction.json';
        $loggingConfigPath = rtrim($configDir, '/') . '/logging.json';
        $ordersConfigPath = rtrim($configDir, '/') . '/orders.json';

        if (!file_exists($loggingConfigPath)) {
            $loggingConfigPath = $projectRoot . '/config/logging.json';
        }

        if (!file_exists($ordersConfigPath)) {
            $ordersConfigPath = $projectRoot . '/tests/fixtures/orders.json';
        }

        $extractionConfig = ExtractionConfig::fromFile($extractionConfigPath);
        $loggingConfig = LoggingConfig::fromFile($loggingConfigPath);

        if ($extractionConfig->aiEnabled && $apiKey === '') {
            throw new \RuntimeException('GEMINI_API_KEY environment variable is missing or empty.');
        }

        if (!str_starts_with($loggingConfig->filePath, '/')) {
            $loggingConfig = $loggingConfig->withFilePath(
                $projectRoot . '/' . ltrim($loggingConfig->filePath, '/')
            );
        }

        $imageSource = ImageSourceFactory::fromConfigFile($devicesConfigPath, $projectRoot);

        $httpClient = HttpClient::create();
        $codeExtractor = ExtractionFactory::fromConfigFile(
            configPath: $extractionConfigPath,
            httpClient: $httpClient,
            apiKey: $apiKey,
            project: $projectId,
            location: $location,
        );

        $orderRepository = new JsonOrderRepository($ordersConfigPath);
        $orderValidator = new OrderValidator($orderRepository);

        $auditLogger = $loggingConfig->enabled
            ? new JsonLinesAuditLogger($loggingConfig)
            : new NullAuditLogger();

        return [
            'imageSource' => $imageSource,
            'codeExtractor' => $codeExtractor,
            'orderValidator' => $orderValidator,
            'auditLogger' => $auditLogger,
            'aiModel' => $extractionConfig->aiModel,
        ];
    }
}
