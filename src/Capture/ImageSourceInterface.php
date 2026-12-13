<?php

declare(strict_types=1);

namespace ScanOrderIa\Capture;

interface ImageSourceInterface
{
    public function capture(?string $imagePath = null): CapturedImage;

    public function getDeviceName(): string;
}
