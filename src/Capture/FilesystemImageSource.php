<?php

declare(strict_types=1);

namespace ScanOrderIa\Capture;

use Psr\Clock\ClockInterface;
use ScanOrderIa\Capture\Exception\CaptureException;
use ScanOrderIa\Clock\SystemClock;

final class FilesystemImageSource implements ImageSourceInterface
{
    private readonly ClockInterface $clock;

    /**
     * @param string[] $allowedExtensions
     */
    public function __construct(
        private readonly string $deviceName,
        private readonly string $inputDirectory,
        private readonly array $allowedExtensions = ['jpg', 'jpeg', 'png'],
        ?ClockInterface $clock = null,
    ) {
        $this->clock = $clock ?? new SystemClock();
    }

    public function getDeviceName(): string
    {
        return $this->deviceName;
    }

    /**
     * @return list<string>
     */
    public function listImages(): array
    {
        $resolvedDir = $this->inputDirectory;
        if (!is_dir($resolvedDir) && !str_starts_with($this->inputDirectory, '/')) {
            $resolvedDir = rtrim(getcwd() ?: '.', '/') . '/' . $this->inputDirectory;
        }

        if (!is_dir($resolvedDir) || !is_readable($resolvedDir)) {
            throw new CaptureException(sprintf('Input directory does not exist or is not readable: %s', $this->inputDirectory));
        }

        $files = [];
        $iterator = new \DirectoryIterator($resolvedDir);
        foreach ($iterator as $fileInfo) {
            if ($fileInfo->isFile()) {
                $ext = strtolower($fileInfo->getExtension());
                if (in_array($ext, $this->allowedExtensions, true)) {
                    $realPath = $fileInfo->getRealPath();
                    if ($realPath !== false) {
                        $files[] = $realPath;
                    }
                }
            }
        }

        sort($files);
        return $files;
    }

    public function capture(?string $imagePath = null): CapturedImage
    {
        if ($imagePath !== null) {
            $isBareFilename = basename($imagePath) === $imagePath && !str_contains($imagePath, '\\');

            $candidates = $isBareFilename
                ? [
                    rtrim($this->inputDirectory, '/') . '/' . $imagePath,
                    $imagePath,
                    rtrim(getcwd() ?: '.', '/') . '/' . $imagePath,
                ]
                : (str_starts_with($imagePath, '/')
                    ? [$imagePath]
                    : [
                        $imagePath,
                        rtrim(getcwd() ?: '.', '/') . '/' . $imagePath,
                    ]);

            $resolvedPath = null;
            foreach ($candidates as $candidate) {
                if (is_file($candidate)) {
                    $resolvedPath = $candidate;
                    break;
                }
            }

            if ($resolvedPath === null) {
                throw new CaptureException(sprintf('Specified image file does not exist or is not a file: %s', $imagePath));
            }

            $ext = strtolower(pathinfo($resolvedPath, PATHINFO_EXTENSION));
            if (!in_array($ext, $this->allowedExtensions, true)) {
                throw new CaptureException(sprintf('Image extension .%s is not allowed. Allowed: %s', $ext, implode(', ', $this->allowedExtensions)));
            }

            $realPath = realpath($resolvedPath);
            if ($realPath === false) {
                throw new CaptureException(sprintf('Could not resolve real path for image: %s', $imagePath));
            }

            $mimeType = match ($ext) {
                'png' => 'image/png',
                default => 'image/jpeg',
            };

            return new CapturedImage(
                path: $realPath,
                deviceName: $this->deviceName,
                mimeType: $mimeType,
                capturedAt: $this->clock->now(),
            );
        }

        $files = $this->listImages();

        if (empty($files)) {
            throw new CaptureException(sprintf('No valid image files found in directory: %s', $this->inputDirectory));
        }

        $selectedPath = $files[0];
        $mimeType = match (strtolower(pathinfo($selectedPath, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            default => 'image/jpeg',
        };

        return new CapturedImage(
            path: $selectedPath,
            deviceName: $this->deviceName,
            mimeType: $mimeType,
            capturedAt: $this->clock->now(),
        );
    }
}
