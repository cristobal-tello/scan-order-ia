<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

/**
 * Allowed barcode symbologies.
 *
 * CODE_39 is exclusively for the order code.
 * DataMatrix, EAN_13, EAN_8 and CODE_128 are product symbologies.
 * QR, UPC and any other symbology are prohibited.
 */
enum Symbology: string
{
    case CODE_39 = 'CODE-39';
    case DATAMATRIX = 'DataMatrix';
    case EAN_13 = 'EAN-13';
    case EAN_8 = 'EAN-8';
    case CODE_128 = 'CODE-128';

    /**
     * Product-only symbologies (excludes CODE-39 which is order-only).
     *
     * @return list<string> Canonical symbology names
     */
    public static function productFormats(): array
    {
        return [
            self::DATAMATRIX->value,
            self::EAN_13->value,
            self::EAN_8->value,
            self::CODE_128->value,
        ];
    }

    /**
     * Translates a ZXing-reported format name to the canonical Symbology.
     *
     * @throws \ValueError if the ZXing name does not map to an allowed symbology
     */
    public static function fromZxingName(string $zxingFormat): self
    {
        return match ($zxingFormat) {
            'Code 39' => self::CODE_39,
            'Code 128' => self::CODE_128,
            'Data Matrix' => self::DATAMATRIX,
            'EAN-8' => self::EAN_8,
            'EAN-13' => self::EAN_13,
            default => throw new \ValueError(
                sprintf('Unknown ZXing symbology "%s"; allowed: %s', $zxingFormat, implode(', ', array_column(self::cases(), 'value')))
            ),
        };
    }

    /**
     * @return list<string> All canonical symbology names
     */
    public static function allFormats(): array
    {
        return array_column(self::cases(), 'value');
    }
}
