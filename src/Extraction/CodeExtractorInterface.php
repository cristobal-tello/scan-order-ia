<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

use ScanOrderIa\Capture\CapturedImage;

interface CodeExtractorInterface
{
    public function extract(CapturedImage $image, ?\DateTimeImmutable $referenceDate = null): ExtractionResult;
}
