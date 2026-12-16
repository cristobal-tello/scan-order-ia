<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

/**
 * Decorator that retries barcode decoding with image preprocessing when
 * the inner decoder finds no codes on the original image.
 *
 * Two techniques are tried in order:
 *   1. Enhance → sharpen → normalize (histogram stretch) — good for low-contrast codes.
 *   2. Grayscale → adaptive threshold (local binarization) — good for uneven lighting.
 *
 * Results from both passes are merged. This improves readability on photographs
 * with low contrast, uneven lighting, or slight motion blur — common on
 * warehouse-floor captures.
 */
final class PreprocessingBarcodeDecoder implements BarcodeDecoderInterface
{
    public function __construct(
        private readonly BarcodeDecoderInterface $inner,
    ) {
    }

    /**
     * @return list<RawDecodedCode>
     */
    public function decode(string $imagePath): array
    {
        $codes = $this->inner->decode($imagePath);

        if ($codes !== []) {
            return $codes;
        }

        /** @var array<string, RawDecodedCode> $merged */
        $merged = [];

        // Pass 1: enhance + sharpen + normalize
        $this->decodePreprocessed($imagePath, 'enhance', $merged);

        // Pass 2: grayscale + adaptive threshold
        $this->decodePreprocessed($imagePath, 'threshold', $merged);

        return array_values($merged);
    }

    /**
     * @param array<string, RawDecodedCode> $merged
     */
    private function decodePreprocessed(string $imagePath, string $technique, array &$merged): void
    {
        $preprocessed = match ($technique) {
            'enhance' => $this->enhancePreprocess($imagePath),
            default => $this->thresholdPreprocess($imagePath),
        };

        try {
            foreach ($this->inner->decode($preprocessed) as $code) {
                $key = $code->symbology . '|' . $code->data;
                $merged[$key] ??= $code;
            }
        } finally {
            if (file_exists($preprocessed)) {
                unlink($preprocessed);
            }
        }
    }

    private function enhancePreprocess(string $imagePath): string
    {
        $imagick = new \Imagick($imagePath);
        $imagick->enhanceImage();
        $imagick->sharpenImage(0, 2);
        $imagick->normalizeImage();

        return $this->writeTempImage($imagick, 'enhance_');
    }

    private function thresholdPreprocess(string $imagePath): string
    {
        $imagick = new \Imagick($imagePath);
        $imagick->setImageColorspace(\Imagick::COLORSPACE_GRAY);

        $width = $imagick->getImageWidth();
        $height = $imagick->getImageHeight();
        $imagick->adaptiveThresholdImage(
            (int) ($width / 10),
            (int) ($height / 10),
            0,
        );

        return $this->writeTempImage($imagick, 'thresh_');
    }

    private function writeTempImage(\Imagick $imagick, string $prefix): string
    {
        $tempPath = tempnam(sys_get_temp_dir(), $prefix);
        if ($tempPath === false) {
            $imagick->destroy();
            throw new \RuntimeException('Failed to create temporary file for preprocessing.');
        }

        $pngPath = $tempPath . '.png';
        if (!rename($tempPath, $pngPath)) {
            $imagick->destroy();
            throw new \RuntimeException('Failed to prepare temporary preprocessed file.');
        }

        $imagick->writeImage($pngPath);
        $imagick->destroy();

        return $pngPath;
    }
}
