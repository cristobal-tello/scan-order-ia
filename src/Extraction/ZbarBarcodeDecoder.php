<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

use ScanOrderIa\Extraction\Exception\DecoderExecutionException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

final class ZbarBarcodeDecoder implements BarcodeDecoderInterface
{
    public function __construct(
        private readonly string $binary = 'zbarimg',
        private readonly int $timeoutSeconds = 10,
        private readonly int $bands = 10,
    ) {
    }

    /**
     * @return list<RawDecodedCode>
     */
    public function decode(string $imagePath): array
    {
        // Full-image pass (centerY = 0)
        $fullResults = $this->runZbar($imagePath);
        /** @var array<string, RawDecodedCode> $seen */
        $seen = [];
        foreach ($fullResults as $code) {
            $key = $code->symbology . '|' . $code->data;
            $seen[$key] = new RawDecodedCode($code->symbology, $code->data, 0);
        }

        // Band passes
        if ($this->bands > 0) {
            $imagick = new \Imagick($imagePath);
            $imageHeight = $imagick->getImageHeight();
            $imageWidth = $imagick->getImageWidth();
            $bandHeight = (int) ceil($imageHeight / $this->bands);
            $imagick->destroy();

            for ($i = 0; $i < $this->bands; $i++) {
                $bandY = $i * $bandHeight;
                $actualHeight = min($bandHeight, $imageHeight - $bandY);
                if ($actualHeight <= 0) {
                    break;
                }

                $centerY = $bandY + (int) round($actualHeight / 2);

                $bandPath = $this->cropBand($imagePath, $imageWidth, $imageHeight, $bandY, $actualHeight);
                try {
                    $bandResults = $this->runZbar($bandPath);
                } finally {
                    if (file_exists($bandPath)) {
                        unlink($bandPath);
                    }
                }

                foreach ($bandResults as $code) {
                    $key = $code->symbology . '|' . $code->data;
                    // Band centerY takes precedence over full-pass centerY=0
                    $seen[$key] = new RawDecodedCode($code->symbology, $code->data, $centerY);
                }
            }
        }

        return array_values($seen);
    }

    /**
     * @return list<RawDecodedCode>
     */
    private function runZbar(string $imagePath): array
    {
        $process = new Process([$this->binary, '-q', '--xml', $imagePath]);
        $process->setTimeout($this->timeoutSeconds);

        try {
            $process->run();
        } catch (ProcessTimedOutException $e) {
            throw new DecoderExecutionException(
                sprintf('zbarimg timed out after %d seconds on: %s', $this->timeoutSeconds, $imagePath),
                0,
                $e
            );
        }

        // zbarimg returns exit code 4 when no codes found — that's not an error
        if (!$process->isSuccessful() && $process->getExitCode() !== 4) {
            throw new DecoderExecutionException(
                sprintf('zbarimg failed (exit %d): %s', $process->getExitCode(), $process->getErrorOutput())
            );
        }

        $output = trim($process->getOutput());
        if ($output === '') {
            return [];
        }

        return $this->parseXmlOutput($output);
    }

    /**
     * @return list<RawDecodedCode>
     */
    private function parseXmlOutput(string $xml): array
    {
        libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml);
        if ($doc === false) {
            return [];
        }

        $results = [];
        if (!isset($doc->source, $doc->source->index, $doc->source->index->symbol)) {
            return [];
        }
        foreach ($doc->source->index->symbol as $symbol) {
            $type = (string) $symbol['type'];
            $data = trim((string) $symbol->data);
            if ($data !== '') {
                $results[] = new RawDecodedCode($type, $data, 0);
            }
        }

        return $results;
    }

    private function cropBand(string $imagePath, int $imageWidth, int $imageHeight, int $bandY, int $bandHeight): string
    {
        $imagick = new \Imagick($imagePath);
        $imagick->cropImage($imageWidth, $bandHeight, 0, $bandY);
        $imagick->setImagePage(0, 0, 0, 0);

        $tempPath = tempnam(sys_get_temp_dir(), 'band_');
        if ($tempPath === false) {
            $imagick->destroy();
            throw new \RuntimeException('Failed to create temporary file for band crop.');
        }

        $pngPath = $tempPath . '.png';
        if (!rename($tempPath, $pngPath)) {
            $imagick->destroy();
            throw new \RuntimeException('Failed to prepare temporary band crop file.');
        }

        $imagick->writeImage($pngPath);
        $imagick->destroy();

        return $pngPath;
    }
}
