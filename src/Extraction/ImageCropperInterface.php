<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

interface ImageCropperInterface
{
    /**
     * Crops the image at $imagePath using the given normalized region.
     * Returns the absolute path to a temporary cropped image file.
     */
    public function crop(string $imagePath, BoundingBox $region): string;
}
