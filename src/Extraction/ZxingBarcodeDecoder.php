<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

use ScanOrderIa\Extraction\Exception\DecoderExecutionException;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\Process;

/**
 * Decodes allowed barcodes via zxing-cpp (Python wrapper).
 *
 * Allowed symbologies: CODE-39 (exclusively for the order code), DataMatrix and
 * EAN (EAN-13/EAN-8, for product codes). CODE-128, QR, UPC and any other
 * symbology are prohibited.
 */
final class ZxingBarcodeDecoder implements BarcodeDecoderInterface
{
    public function __construct(
        private readonly string $scriptPath = 'bin/zxing-decode.py',
        private readonly int $timeoutSeconds = 30,
    ) {
    }

    /**
     * @param string[]|null $formats
     * @return list<RawDecodedCode>
     */
    public function decode(
        string $imagePath,
        ?array $formats = null,
        bool $preprocess = false,
    ): array {
        $command = ['python3', $this->scriptPath, $imagePath];

        if ($formats !== null) {
            $command[] = '--formats';
            $command[] = implode(',', $formats);
        }

        if ($preprocess) {
            $command[] = '--preprocess';
        }

        $process = new Process($command);
        $process->setTimeout($this->timeoutSeconds);

        try {
            $process->run();
        } catch (ProcessException $e) {
            throw new DecoderExecutionException(
                sprintf('zxing-decode process error on %s: %s', $imagePath, $e->getMessage()),
                0,
                $e
            );
        }

        if (!$process->isSuccessful()) {
            throw new DecoderExecutionException(
                sprintf('zxing-decode failed (exit %d): %s', $process->getExitCode(), $process->getErrorOutput())
            );
        }

        $output = trim($process->getOutput());
        if ($output === '') {
            return [];
        }

        /** @var mixed $decoded */
        $decoded = json_decode($output, true);
        if (!is_array($decoded)) {
            throw new DecoderExecutionException('zxing-decode returned invalid JSON.');
        }

        /** @var list<RawDecodedCode> $results */
        $results = [];

        /** @var mixed $item */
        foreach ($decoded as $item) {
            if (!is_array($item)) {
                continue;
            }

            $symbology = is_string($item['symbology'] ?? null) ? $item['symbology'] : '';
            $data = is_string($item['data'] ?? null) ? trim($item['data']) : '';

            if ($symbology === '' || $data === '') {
                continue;
            }

            // Normalize ZXing format names to match our conventions
            $symbology = self::normalizeSymbology($symbology);

            /** @var array<string, array{x: int, y: int}>|null $position */
            $position = is_array($item['position'] ?? null) ? $item['position'] : null;

            $results[] = new RawDecodedCode($symbology, $data, $position);
        }

        return $results;
    }

    private static function normalizeSymbology(string $format): string
    {
        return match ($format) {
            'Code 39' => 'CODE-39',
            'Code 128' => 'CODE-128',
            'Data Matrix' => 'DataMatrix',
            'EAN-8' => 'EAN-8',
            'EAN-13' => 'EAN-13',
            default => $format,
        };
    }
}
