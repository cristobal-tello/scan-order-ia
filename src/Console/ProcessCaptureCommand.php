<?php

declare(strict_types=1);

namespace ScanOrderIa\Console;

use Psr\Clock\ClockInterface;
use ScanOrderIa\Application\PipelineExecutionResult;
use ScanOrderIa\Capture\Exception\CaptureException;
use ScanOrderIa\Capture\ImageSourceFactory;
use ScanOrderIa\Capture\ImageSourceInterface;
use ScanOrderIa\Clock\SystemClock;
use ScanOrderIa\Extraction\CodeExtractorInterface;
use ScanOrderIa\Extraction\Exception\DecoderExecutionException;
use ScanOrderIa\Extraction\Exception\OrderCodeNotFoundException;
use ScanOrderIa\Extraction\ExtractionFactory;
use ScanOrderIa\Extraction\RawDecodedCode;
use ScanOrderIa\Extraction\Symbology;
use ScanOrderIa\Telemetry\AuditLoggerInterface;
use ScanOrderIa\Telemetry\CaptureAuditLogFactory;
use ScanOrderIa\Telemetry\JsonLinesAuditLogger;
use ScanOrderIa\Telemetry\LoggingConfig;
use ScanOrderIa\Telemetry\NullAuditLogger;
use ScanOrderIa\Telemetry\StageTimings;
use ScanOrderIa\Validation\JsonOrderRepository;
use ScanOrderIa\Validation\OrderValidator;
use ScanOrderIa\Validation\OrderValidatorInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Helper\TableSeparator;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'scan:process', description: 'Captures an image, extracts codes, validates order, and logs metrics.')]
final class ProcessCaptureCommand extends Command
{
    private readonly ?ImageSourceInterface $imageSource;
    private readonly ?CodeExtractorInterface $codeExtractor;
    private readonly ?OrderValidatorInterface $orderValidator;
    private readonly ?AuditLoggerInterface $auditLogger;
    private readonly CaptureAuditLogFactory $auditLogFactory;
    private readonly ?string $configurationErrorMessage;

    public function __construct(
        ?ImageSourceInterface $imageSource = null,
        ?CodeExtractorInterface $codeExtractor = null,
        ?OrderValidatorInterface $orderValidator = null,
        ?AuditLoggerInterface $auditLogger = null,
        string $configDir = 'config',
        ?CaptureAuditLogFactory $auditLogFactory = null,
        ?ClockInterface $clock = null,
    ) {
        parent::__construct();

        $clock ??= new SystemClock();
        $this->auditLogFactory = $auditLogFactory ?? new CaptureAuditLogFactory(clock: $clock);

        try {
            if ($imageSource !== null) {
                if ($codeExtractor === null || $orderValidator === null || $auditLogger === null) {
                    throw new \InvalidArgumentException(
                        'When injecting dependencies, all four services must be provided: imageSource, codeExtractor, orderValidator, auditLogger.'
                    );
                }
                $this->imageSource = $imageSource;
                $this->codeExtractor = $codeExtractor;
                $this->orderValidator = $orderValidator;
                $this->auditLogger = $auditLogger;
            } else {
                $s = $this->buildServices($configDir, $clock);
                $this->imageSource = $s['imageSource'];
                $this->codeExtractor = $s['codeExtractor'];
                $this->orderValidator = $s['orderValidator'];
                $this->auditLogger = $s['auditLogger'];
            }
            $this->configurationErrorMessage = null;
        } catch (\Throwable $e) {
            $this->imageSource = null;
            $this->codeExtractor = null;
            $this->orderValidator = null;
            $this->auditLogger = null;
            $this->configurationErrorMessage = $e->getMessage();
        }
    }

    protected function configure(): void
    {
        $this
            // target is only useful with filesystem source (debug/testing); with a camera, images are captured live.
            ->addArgument('target', InputArgument::OPTIONAL, 'Image file to process (filesystem only). Omit to process all.')
            ->addOption('format', 'f', InputOption::VALUE_REQUIRED, 'Output format (table|json)', 'table')
            ->addOption('config-dir', 'c', InputOption::VALUE_REQUIRED, 'Configuration directory', 'config')
            ->addOption('reference-date', null, InputOption::VALUE_REQUIRED, 'Reference date for validation (Y-m-d), defaults to today');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $input->getOption('format');
        if (!is_string($format) || !in_array($format, ['table', 'json'], true)) {
            $this->writeError($output, 'Invalid format. Allowed values: table, json');

            return self::INVALID;
        }

        if ($this->configurationErrorMessage !== null) {
            $message = sprintf('Configuration error: %s', $this->configurationErrorMessage);
            $this->writeError($output, $message);

            if ($format === 'json') {
                $this->writeJson($output, $this->jsonErrorPayload(null, 'configuration_error', $message));
            }

            return self::INVALID;
        }

        $referenceDateStr = $input->getOption('reference-date');
        $referenceDate = null;
        if (is_string($referenceDateStr) && $referenceDateStr !== '') {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $referenceDateStr);
            $errors = \DateTimeImmutable::getLastErrors();
            if ($parsed === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
                $this->writeError($output, sprintf('Invalid reference date: "%s". Expected a valid Y-m-d date.', $referenceDateStr));

                return self::INVALID;
            }
            $referenceDate = $parsed;
        }

        $imageSource = $this->imageSource;
        if ($imageSource === null) {
            throw new \LogicException('ProcessCaptureCommand services are not initialised.');
        }

        $specificTarget = $input->getArgument('target');
        if ($specificTarget !== null && !is_string($specificTarget)) {
            $specificTarget = null;
        }

        try {
            if ($specificTarget !== null && trim($specificTarget) !== '') {
                $targets = [$specificTarget];
            } else {
                $images = $imageSource->listImages();
                $targets = $images !== [] ? $images : [null];
            }
        } catch (\Throwable $e) {
            $message = sprintf('Capture error: %s', $e->getMessage());
            $this->writeError($output, $message);

            if ($format === 'json') {
                $this->writeJson($output, $this->jsonErrorPayload(null, 'capture_failed', $message));
            }

            return self::FAILURE;
        }

        /** @var list<PipelineExecutionResult> $results */
        $results = [];
        /** @var list<array<string, mixed>> $jsonEntries */
        $jsonEntries = [];
        $hasFailure = false;
        $failedExecutions = 0;

        foreach ($targets as $target) {
            try {
                $result = $this->processTarget($target, $referenceDate);
                $results[] = $result;
                $jsonEntries[] = $this->jsonPayloadForResult($result);

                if (!$result->isSuccess) {
                    $hasFailure = true;
                }
            } catch (CaptureException $e) {
                $hasFailure = true;
                $failedExecutions++;
                $message = $e->getMessage();

                $this->writeError($output, sprintf(
                    'Capture error for target "%s": %s',
                    $this->targetLabel($target),
                    $message
                ));

                $jsonEntries[] = $this->jsonErrorPayload(
                    $this->imageFileForTarget($target),
                    'capture_failed',
                    $message
                );
            } catch (\Throwable $e) {
                $hasFailure = true;
                $failedExecutions++;
                $message = $e->getMessage();

                $this->writeError($output, sprintf(
                    'Error processing target "%s": %s',
                    $this->targetLabel($target),
                    $message
                ));

                $jsonEntries[] = $this->jsonErrorPayload(
                    $this->imageFileForTarget($target),
                    'processing_failed',
                    $message
                );
            }
        }

        if ($format === 'json') {
            $outputData = count($jsonEntries) === 1 ? $jsonEntries[0] : $jsonEntries;
            $this->writeJson($output, $outputData);
        } else {
            $table = new Table($output);
            $table->setHeaders(['Image', 'Order', 'Status', 'Barcode', 'SKU', 'Batch', 'Mfg Date', 'Expiry', 'Raw Data', 'Success']);

            $validCount = 0;
            $failedCount = 0;

            $resultIndex = 0;
            foreach ($results as $res) {
                if ($resultIndex > 0) {
                    $table->addRow(new TableSeparator());
                }
                $resultIndex++;

                $status = $res->validationReport?->status->value ?? 'extraction_failed';
                $successStr = $res->isSuccess ? 'YES' : 'NO';
                if ($res->isSuccess) {
                    $validCount++;
                } else {
                    $failedCount++;
                }

                $products = $res->validationReport?->extractedProducts ?? [];

                if ($products === []) {
                    $table->addRow([
                        basename($res->capturedImage->path),
                        $res->extractionResult?->orderNumber ?? 'N/A',
                        $status,
                        '-',
                        '-',
                        '-',
                        '-',
                        '-',
                        '-',
                        $successStr,
                    ]);
                } else {
                    foreach ($products as $i => $product) {
                        $isFirst = $i === 0;
                        $productNum = sprintf('#%d', $i + 1);
                        $symbologies = array_map(
                            static fn (RawDecodedCode $c): string => $c->symbology,
                            $product->rawCodes,
                        );
                        $barcodeCol = $symbologies !== []
                            ? $productNum . ' ' . implode(', ', array_unique($symbologies))
                            : $productNum;

                        $rawDataParts = [];
                        foreach ($product->rawCodes as $code) {
                            if ($code->symbology === Symbology::DATAMATRIX->value) {
                                $rawDataParts[] = $code->data;
                            }
                        }
                        $rawDataCol = $rawDataParts !== [] ? implode(' | ', $rawDataParts) : '-';

                        $table->addRow([
                            $isFirst ? basename($res->capturedImage->path) : '',
                            $isFirst ? ($res->extractionResult?->orderNumber ?? 'N/A') : '',
                            $isFirst ? $status : '',
                            $barcodeCol,
                            $product->sku,
                            $product->batchOrSerial ?? '-',
                            $product->manufacturingDate ?? '-',
                            $product->expirationDate ?? '-',
                            $rawDataCol,
                            $isFirst ? $successStr : '',
                        ]);
                    }
                }
            }

            $failedCount += $failedExecutions;

            $table->render();
            $output->writeln(sprintf('Summary: %d valid, %d failed/invalid.', $validCount, $failedCount));
        }

        return $hasFailure ? self::FAILURE : self::SUCCESS;
    }

    private function processTarget(?string $specificTarget, ?\DateTimeImmutable $referenceDate = null): PipelineExecutionResult
    {
        $imageSource = $this->imageSource;
        $codeExtractor = $this->codeExtractor;
        $orderValidator = $this->orderValidator;
        $auditLogger = $this->auditLogger;
        if (
            $imageSource === null
            || $codeExtractor === null
            || $orderValidator === null
            || $auditLogger === null
        ) {
            throw new \LogicException('ProcessCaptureCommand services are not initialised.');
        }

        $startTime = hrtime(true);

        $captureStart = hrtime(true);
        $capturedImage = $imageSource->capture($specificTarget);
        $captureMs = (hrtime(true) - $captureStart) / 1_000_000;

        $extractionResult = null;
        $validationReport = null;
        $errorMessage = null;
        $extractionMs = 0.0;
        $validationMs = 0.0;

        $extractionStart = hrtime(true);

        try {
            $extractionResult = $codeExtractor->extract($capturedImage, $referenceDate);
            $extractionMs = (hrtime(true) - $extractionStart) / 1_000_000;

            $validationStart = hrtime(true);
            $validationReport = $orderValidator->validate($extractionResult, $referenceDate);
            $validationMs = (hrtime(true) - $validationStart) / 1_000_000;
        } catch (OrderCodeNotFoundException | DecoderExecutionException $e) {
            $extractionMs = (hrtime(true) - $extractionStart) / 1_000_000;
            $errorMessage = $e->getMessage();
        }

        $totalMs = (hrtime(true) - $startTime) / 1_000_000;

        $timings = new StageTimings(
            captureMs: $captureMs,
            validationMs: $validationMs,
            totalMs: $totalMs,
            extractionMs: $extractionMs,
        );

        $auditLog = $this->auditLogFactory->create(
            image: $capturedImage,
            extraction: $extractionResult,
            validation: $validationReport,
            timings: $timings,
            errorMessage: $errorMessage,
        );

        $auditLogger->log($auditLog);

        return new PipelineExecutionResult(
            capturedImage: $capturedImage,
            extractionResult: $extractionResult,
            validationReport: $validationReport,
            auditLog: $auditLog,
            errorMessage: $errorMessage,
            isSuccess: $validationReport?->isValid === true,
        );
    }

    /**
     * @return array{
     *     imageSource: ImageSourceInterface,
     *     codeExtractor: CodeExtractorInterface,
     *     orderValidator: OrderValidatorInterface,
     *     auditLogger: AuditLoggerInterface
     * }
     */
    private function buildServices(string $configDir, ?ClockInterface $clock = null): array
    {
        $projectRoot = dirname(__DIR__, 2);

        $configPathPrefix = rtrim($configDir, '/');
        $devicesConfigPath = $configPathPrefix . '/devices.json';
        $extractionConfigPath = $configPathPrefix . '/extraction.json';
        $loggingConfigPath = $configPathPrefix . '/logging.json';
        $ordersConfigPath = $configPathPrefix . '/orders.json';

        if (!file_exists($loggingConfigPath)) {
            $loggingConfigPath = $projectRoot . '/config/logging.json';
        }

        if (!file_exists($ordersConfigPath)) {
            throw new \RuntimeException(sprintf(
                'Orders configuration file not found: %s. Provide an orders.json in your config directory.',
                $ordersConfigPath
            ));
        }

        $loggingConfig = LoggingConfig::fromFile($loggingConfigPath);

        if (!str_starts_with($loggingConfig->filePath, '/')) {
            $loggingConfig = $loggingConfig->withFilePath(
                $projectRoot . '/' . ltrim($loggingConfig->filePath, '/')
            );
        }

        $imageSource = ImageSourceFactory::fromConfigFile($devicesConfigPath, $projectRoot, $clock);
        $codeExtractor = ExtractionFactory::fromConfigFile($extractionConfigPath, $clock);

        $orderRepository = new JsonOrderRepository($ordersConfigPath);
        $orderValidator = new OrderValidator($orderRepository, clock: $clock);

        $auditLogger = $loggingConfig->enabled
            ? new JsonLinesAuditLogger($loggingConfig)
            : new NullAuditLogger();

        return [
            'imageSource' => $imageSource,
            'codeExtractor' => $codeExtractor,
            'orderValidator' => $orderValidator,
            'auditLogger' => $auditLogger,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonPayloadForResult(PipelineExecutionResult $result): array
    {
        $extraction = $result->extractionResult;

        return [
            'image_file' => basename($result->capturedImage->path),
            'order_number' => $extraction?->orderNumber,
            'order_code' => $extraction?->rawOrderCode !== null ? [
                'symbology' => $extraction->rawOrderCode->symbology,
                'data' => $extraction->rawOrderCode->data,
            ] : null,
            'products' => array_map(static fn ($p) => [
                'sku' => $p->sku,
                'batch_or_serial' => $p->batchOrSerial,
                'manufacturing_date' => $p->manufacturingDate,
                'expiration_date' => $p->expirationDate,
                'raw_codes' => array_map(static fn ($c) => [
                    'symbology' => $c->symbology,
                    'data' => $c->data,
                ], $p->rawCodes),
            ], $result->validationReport?->extractedProducts ?? []),
            'is_success' => $result->isSuccess,
            'error_message' => $result->errorMessage,
            'status' => $result->validationReport?->status->value ?? 'extraction_failed',
            'discrepancies' => array_map(static fn ($d) => [
                'type' => $d->type->value,
                'sku' => $d->sku,
                'message' => $d->message,
            ], $result->validationReport?->discrepancies ?? []),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonErrorPayload(?string $imageFile, string $status, string $message): array
    {
        return [
            'image_file' => $imageFile,
            'order_number' => null,
            'order_code' => null,
            'products' => [],
            'is_success' => false,
            'error_message' => $message,
            'status' => $status,
            'discrepancies' => [],
        ];
    }

    /**
     * @param array<mixed> $data
     */
    private function writeJson(OutputInterface $output, array $data): void
    {
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $output->writeln($json, OutputInterface::OUTPUT_RAW);
    }

    private function targetLabel(?string $target): string
    {
        return $target ?? '(batch)';
    }

    private function imageFileForTarget(?string $target): ?string
    {
        return $target !== null ? basename($target) : null;
    }

    private function writeError(OutputInterface $output, string $message): void
    {
        $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $errorOutput->writeln(sprintf('<error>%s</error>', $message));
    }
}
