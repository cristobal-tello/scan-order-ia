<?php

declare(strict_types=1);

namespace ScanOrderIa\Capture;

interface ImageSourceInterface
{
    public function capture(?string $imagePath = null): CapturedImage;

    /**
     * @return list<string>
     */
    public function listImages(): array;

    public function getDeviceName(): string;
}
