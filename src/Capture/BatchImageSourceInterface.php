<?php

declare(strict_types=1);

namespace ScanOrderIa\Capture;

use ScanOrderIa\Capture\Exception\CaptureException;

interface BatchImageSourceInterface extends ImageSourceInterface
{
    /**
     * List all available image paths in sorted order.
     *
     * @return list<string>
     * @throws CaptureException If the image source directory does not exist or is not accessible.
     */
    public function listImages(): array;
}
