<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

use ScanOrderIa\Extraction\Exception\DecoderExecutionException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Decodes 2D Data Matrix codes through the libdmtx command line tool (dmtxread).
 *
 * libdmtx scans the image on a configurable pixel grid. A coarse grid keeps the scan
 * fast on full-resolution captures, at the cost of missing symbols smaller than the gap.
 */
final class DmtxBarcodeDecoder implements BarcodeDecoderInterface
{
    public const SYMBOLOGY = 'DataMatrix';

    public function __construct(
        private readonly string $binary = 'dmtxread',
        private readonly int $timeoutSeconds = 30,
        private readonly int $scanGapPixels = 64,
    ) {
    }

    /**
     * @return list<RawDecodedCode>
     */
    public function decode(string $imagePath): array
    {
        $process = new Process([
            $this->binary,
            '--gap=' . $this->scanGapPixels,
            '--newline',
            $imagePath,
        ]);
        $process->setTimeout($this->timeoutSeconds);

        try {
            $process->run();
        } catch (ProcessTimedOutException $e) {
            throw new DecoderExecutionException(
                sprintf('dmtxread timed out after %d seconds on: %s', $this->timeoutSeconds, $imagePath),
                0,
                $e
            );
        }

        // dmtxread exits with 1 when no Data Matrix symbol is found — that is not an error.
        if (!$process->isSuccessful() && $process->getExitCode() !== 1) {
            throw new DecoderExecutionException(
                sprintf('dmtxread failed (exit %d): %s', $process->getExitCode(), $process->getErrorOutput())
            );
        }

        /** @var array<string, RawDecodedCode> $seen */
        $seen = [];

        foreach (explode("\n", $process->getOutput()) as $line) {
            $data = trim($line);

            if ($data === '') {
                continue;
            }

            $key = self::SYMBOLOGY . '|' . $data;
            // dmtxread may report the same symbol more than once per scan.
            $seen[$key] = new RawDecodedCode(self::SYMBOLOGY, $data, 0);
        }

        return array_values($seen);
    }
}
