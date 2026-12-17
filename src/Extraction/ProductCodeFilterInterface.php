<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

interface ProductCodeFilterInterface
{
    public function isProductCode(RawDecodedCode $code): bool;
}
