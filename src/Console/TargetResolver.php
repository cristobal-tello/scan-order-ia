<?php

declare(strict_types=1);

namespace ScanOrderIa\Console;

use ScanOrderIa\Capture\BatchImageSourceInterface;
use ScanOrderIa\Capture\ImageSourceInterface;

final class TargetResolver
{
    /**
     * @return list<?string>
     */
    public static function resolveTargets(ImageSourceInterface $imageSource, ?string $specificTarget): array
    {
        if ($specificTarget !== null && trim($specificTarget) !== '') {
            return [$specificTarget];
        }

        if ($imageSource instanceof BatchImageSourceInterface) {
            $images = $imageSource->listImages();
            if ($images !== []) {
                return $images;
            }
        }

        return [null];
    }
}
