<?php

declare(strict_types=1);

namespace ScanOrderIa\Console;

use ScanOrderIa\Application\PipelineExecutionResult;
use ScanOrderIa\Application\ProcessCaptureUseCase;
use ScanOrderIa\Capture\Exception\CaptureException;
use ScanOrderIa\Capture\ImageSourceInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'scan:process', description: 'Captures an image, extracts codes, validates order, and logs metrics.')]
final class ProcessCaptureCommand extends Command
{
    public function __construct(
        private readonly ?ProcessCaptureUseCase $injectedUseCase = null,
        private readonly ?ImageSourceInterface $injectedImageSource = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('target', InputArgument::OPTIONAL, 'Specific image file to process')
            ->addOption('format', 'f', InputOption::VALUE_REQUIRED, 'Output format (table|json)', 'table')
            ->addOption('config-dir', 'c', InputOption::VALUE_REQUIRED, 'Configuration directory', 'config');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $input->getOption('format');
        if (!is_string($format) || !in_array($format, ['table', 'json'], true)) {
            $this->writeError($output, 'Invalid format. Allowed values: table, json');

            return self::INVALID;
        }

        $configDir = $input->getOption('config-dir');
        if (!is_string($configDir)) {
            $configDir = 'config';
        }

        if ($this->injectedUseCase !== null && $this->injectedImageSource !== null) {
            $useCase = $this->injectedUseCase;
            $imageSource = $this->injectedImageSource;
        } else {
            try {
                $services = Bootstrap::createServices($configDir);
            } catch (\Throwable $e) {
                $message = sprintf('Configuration/API key error: %s', $e->getMessage());
                $this->writeError($output, $message);

                if ($format === 'json') {
                    $this->writeJson($output, $this->jsonErrorPayload(null, 'configuration_error', $message));
                }

                return self::INVALID;
            }

            $useCase = new ProcessCaptureUseCase(
                imageSource: $services['imageSource'],
                codeExtractor: $services['codeExtractor'],
                orderValidator: $services['orderValidator'],
                auditLogger: $services['auditLogger'],
                aiModel: $services['aiModel'],
            );
            $imageSource = $services['imageSource'];
        }

        $specificTarget = $input->getArgument('target');
        if ($specificTarget !== null && !is_string($specificTarget)) {
            $specificTarget = null;
        }

        try {
            $targets = TargetResolver::resolveTargets($imageSource, $specificTarget);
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
                $result = $useCase->execute($target);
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
            $table->setHeaders(['Image', 'Order', 'Status', 'SKU', 'Batch', 'Expiry', 'Success']);

            $validCount = 0;
            $failedCount = 0;

            foreach ($results as $res) {
                $status = $res->validationReport?->status->value ?? 'extraction_failed';
                $successStr = $res->isSuccess ? 'YES' : 'NO';
                if ($res->isSuccess) {
                    $validCount++;
                } else {
                    $failedCount++;
                }

                $products = $res->extractionResult?->products ?? [];

                if ($products === []) {
                    $table->addRow([
                        basename($res->capturedImage->path),
                        $res->extractionResult?->orderNumber ?? 'N/A',
                        $status,
                        '-',
                        '-',
                        '-',
                        $successStr,
                    ]);
                } else {
                    foreach ($products as $i => $product) {
                        $isFirst = $i === 0;
                        $table->addRow([
                            $isFirst ? basename($res->capturedImage->path) : '',
                            $isFirst ? ($res->extractionResult?->orderNumber ?? 'N/A') : '',
                            $isFirst ? $status : '',
                            $product->sku,
                            $product->batchOrSerial ?? '-',
                            $product->expirationDate ?? '-',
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
            'ai_invoked' => $extraction?->aiInvoked ?? false,
            'products' => array_map(static fn ($p) => [
                'sku' => $p->sku,
                'batch_or_serial' => $p->batchOrSerial,
                'manufacturing_date' => $p->manufacturingDate,
                'expiration_date' => $p->expirationDate,
                'raw_codes' => array_map(static fn ($c) => [
                    'symbology' => $c->symbology,
                    'data' => $c->data,
                ], $p->rawCodes),
            ], $extraction?->products ?? []),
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
