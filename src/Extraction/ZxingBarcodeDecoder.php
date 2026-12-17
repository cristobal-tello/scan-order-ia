<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

use ScanOrderIa\Extraction\Exception\DecoderExecutionException;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\Process;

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
        if ($formats !== null) {
            $allowed = Symbology::allFormats();
            foreach ($formats as $f) {
                if (!in_array($f, $allowed, true)) {
                    throw new DecoderExecutionException(
                        sprintf('Symbology "%s" is not allowed; valid: %s', $f, implode(', ', $allowed))
                    );
                }
            }
        }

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

            $rawSymbology = is_string($item['symbology'] ?? null) ? $item['symbology'] : '';
            $data = is_string($item['data'] ?? null) ? trim($item['data']) : '';

            if ($rawSymbology === '' || $data === '') {
                continue;
            }

            try {
                $symbology = Symbology::fromZxingName($rawSymbology)->value;
            } catch (\ValueError) {
                continue;
            }

            /** @var array<string, array{x: int, y: int}>|null $position */
            $position = is_array($item['position'] ?? null) ? $item['position'] : null;

            $results[] = new RawDecodedCode($symbology, $data, $position);
        }

        return $results;
    }
}
