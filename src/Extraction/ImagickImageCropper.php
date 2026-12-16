<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

final class ImagickImageCropper implements ImageCropperInterface
{
    public function crop(string $imagePath, BoundingBox $region): string
    {
        $imagick = new \Imagick($imagePath);

        $imageWidth = $imagick->getImageWidth();
        $imageHeight = $imagick->getImageHeight();

        $cropX = (int) round($region->x * $imageWidth);
        $cropY = (int) round($region->y * $imageHeight);
        $cropW = (int) round($region->width * $imageWidth);
        $cropH = (int) round($region->height * $imageHeight);

        $imagick->cropImage($cropW, $cropH, $cropX, $cropY);
        $imagick->setImagePage(0, 0, 0, 0);

        $tempPath = tempnam(sys_get_temp_dir(), 'crop_');
        if ($tempPath === false) {
            $imagick->destroy();
            throw new \RuntimeException('Failed to create temporary file for crop.');
        }

        $pngPath = $tempPath . '.png';
        if (!rename($tempPath, $pngPath)) {
            $imagick->destroy();
            throw new \RuntimeException('Failed to prepare temporary crop file.');
        }

        $imagick->writeImage($pngPath);
        $imagick->destroy();

        return $pngPath;
    }
}
