<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

use ScanOrderIa\Extraction\Exception\DecoderExecutionException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Decodes 1D and 2D barcodes via zxing-cpp (Python wrapper).
 *
 * Replaces ZbarBarcodeDecoder + DmtxBarcodeDecoder: a single engine that reads
 * CODE-39, CODE-128, EAN-13, DataMatrix, QR and others in one pass.
 */
final class ZxingBarcodeDecoder implements BarcodeDecoderInterface
{
    public function __construct(
        private readonly string $scriptPath = 'bin/zxing-decode.py',
        private readonly int $timeoutSeconds = 30,
    ) {
    }

    /**
     * @return list<RawDecodedCode>
     */
    public function decode(string $imagePath): array
    {
        $process = new Process(['python3', $this->scriptPath, $imagePath]);
        $process->setTimeout($this->timeoutSeconds);

        try {
            $process->run();
        } catch (ProcessTimedOutException $e) {
            throw new DecoderExecutionException(
                sprintf('zxing-decode timed out after %d seconds on: %s', $this->timeoutSeconds, $imagePath),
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

        /** @var array<string, RawDecodedCode> $seen */
        $seen = [];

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

            $key = $symbology . '|' . $data;
            $seen[$key] ??= new RawDecodedCode($symbology, $data, 0);
        }

        return array_values($seen);
    }

    private static function normalizeSymbology(string $format): string
    {
        return match ($format) {
            'Code 39' => 'CODE-39',
            'Code 128' => 'CODE-128',
            'EAN-8' => 'EAN-8',
            'EAN-13' => 'EAN-13',
            'UPC-A' => 'UPC-A',
            'UPC-E' => 'UPC-E',
            'Data Matrix' => 'DataMatrix',
            'QR Code' => 'QRCode',
            default => $format,
        };
    }
}
