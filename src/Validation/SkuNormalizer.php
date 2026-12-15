<?php

declare(strict_types=1);

namespace ScanOrderIa\Validation;

final class SkuNormalizer
{
    public static function normalize(string $value): string
    {
        $normalized = strtoupper(trim($value));

        if ($normalized === '' || !ctype_digit($normalized)) {
            return $normalized;
        }

        if (in_array(strlen($normalized), [8, 12, 13, 14], true)) {
            return str_pad($normalized, 14, '0', STR_PAD_LEFT);
        }

        return $normalized;
    }
}
