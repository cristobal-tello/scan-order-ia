<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

final class Gs1ElementStringParser
{
    private const GS = "\x1D";

    /** Fixed-length AIs we recognise and their data length in characters. */
    private const FIXED_LENGTH_AIS = [
        '01' => 14,
        '02' => 14,
        '11' => 6,
        '12' => 6,
        '13' => 6,
        '15' => 6,
        '16' => 6,
        '17' => 6,
        '20' => 2,
    ];

    /** Variable-length AIs we recognise (terminated by FNC1/GS or end-of-string). */
    private const VARIABLE_AIS = ['10', '21'];

    /**
     * Parse a raw barcode string as a GS1 element string.
     *
     * Returns null if the string is not recognised as GS1.
     */
    public static function parse(string $data): ?Gs1ParsedData
    {
        $data = trim($data);
        if ($data === '') {
            return null;
        }

        $data = self::stripSymbologyPrefix($data);

        // Try parenthesized format first: (01)...(10)...
        if (self::isParenthesized($data)) {
            return self::parseParenthesized($data);
        }

        // Try raw concatenated format
        return self::parseRaw($data);
    }

    /**
     * Validate a GTIN-8/12/13/14 with the GS1 modulo-10 check digit.
     */
    public static function isValidGtin(string $value): bool
    {
        $value = trim($value);

        if (!ctype_digit($value) || !in_array(strlen($value), [8, 12, 13, 14], true)) {
            return false;
        }

        $padded = str_pad($value, 14, '0', STR_PAD_LEFT);
        $digits = array_map(static fn (string $digit): int => (int) $digit, str_split($padded));
        $check = (int) array_pop($digits);

        $sum = 0;
        foreach (array_reverse($digits) as $index => $digit) {
            $sum += $digit * ($index % 2 === 0 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10 === $check;
    }

    private static function stripSymbologyPrefix(string $data): string
    {
        // GS1 symbology identifiers: ]d2 (GS1 Data Matrix), ]Q3 (GS1 QR), ]C1 (GS1-128),
        // ]e0 (GS1 EAN/UPC), ]J1 (GS1 DataBar)
        if (preg_match('/^\][A-Za-z]\d/', $data) === 1) {
            return substr($data, 3);
        }

        return $data;
    }

    private static function isParenthesized(string $data): bool
    {
        return preg_match('/\(\d{2,4}\)/', $data) === 1;
    }

    private static function parseParenthesized(string $data): ?Gs1ParsedData
    {
        $matched = preg_match_all('/\((\d{2,4})\)([^(]*)/', $data, $matches, PREG_SET_ORDER);

        if ($matched === 0 || $matched === false) {
            return null;
        }

        /** @var list<array{0: string, 1: string, 2: string}> $matches */

        $gtin = null;
        $batch = null;
        $mfgDate = null;
        $expDate = null;
        $serial = null;
        $pkgDate = null;
        $bestBefore = null;

        foreach ($matches as $match) {
            $ai = $match[1];
            $value = trim($match[2]);
            self::assignField($ai, $value, $gtin, $batch, $mfgDate, $expDate, $serial, $pkgDate, $bestBefore);
        }

        return self::buildResult($gtin, $batch, $mfgDate, $expDate, $serial, $pkgDate, $bestBefore);
    }

    private static function parseRaw(string $data): ?Gs1ParsedData
    {
        $pos = 0;
        $len = strlen($data);
        $foundAny = false;

        $gtin = null;
        $batch = null;
        $mfgDate = null;
        $expDate = null;
        $serial = null;
        $pkgDate = null;
        $bestBefore = null;

        while ($pos < $len) {
            // Skip GS separator
            if ($data[$pos] === self::GS) {
                $pos++;
                continue;
            }

            $parsed = false;

            // Try 2-digit AI codes
            if ($pos + 2 <= $len) {
                $ai = substr($data, $pos, 2);

                if (isset(self::FIXED_LENGTH_AIS[$ai])) {
                    $fieldLen = self::FIXED_LENGTH_AIS[$ai];
                    if ($pos + 2 + $fieldLen <= $len) {
                        $value = substr($data, $pos + 2, $fieldLen);
                        self::assignField($ai, $value, $gtin, $batch, $mfgDate, $expDate, $serial, $pkgDate, $bestBefore);
                        $pos += 2 + $fieldLen;
                        $parsed = true;
                        $foundAny = true;
                    }
                } elseif (in_array($ai, self::VARIABLE_AIS, true)) {
                    $start = $pos + 2;
                    $gsPos = strpos($data, self::GS, $start);
                    $end = $gsPos !== false ? $gsPos : $len;
                    $value = substr($data, $start, $end - $start);
                    self::assignField($ai, $value, $gtin, $batch, $mfgDate, $expDate, $serial, $pkgDate, $bestBefore);
                    $pos = $gsPos !== false ? $gsPos + 1 : $len;
                    $parsed = true;
                    $foundAny = true;
                }
            }

            if (!$parsed) {
                break;
            }
        }

        if (!$foundAny) {
            return null;
        }

        return self::buildResult($gtin, $batch, $mfgDate, $expDate, $serial, $pkgDate, $bestBefore);
    }

    private static function assignField(
        string $ai,
        string $value,
        ?string &$gtin,
        ?string &$batch,
        ?string &$mfgDate,
        ?string &$expDate,
        ?string &$serial,
        ?string &$pkgDate = null,
        ?string &$bestBefore = null,
    ): void {
        switch ($ai) {
            case '01':
                $gtin = self::normalizeGtin($value);
                break;
            case '10':
                $batch = $value;
                break;
            case '11':
                $mfgDate = self::normalizeDate($value);
                break;
            case '13':
                $pkgDate = self::normalizeDate($value);
                break;
            case '15':
                $bestBefore = self::normalizeDate($value);
                break;
            case '17':
                $expDate = self::normalizeDate($value);
                break;
            case '21':
                $serial = $value;
                break;
        }
    }

    private static function buildResult(
        ?string $gtin,
        ?string $batch,
        ?string $mfgDate,
        ?string $expDate,
        ?string $serial,
        ?string $pkgDate = null,
        ?string $bestBefore = null,
    ): ?Gs1ParsedData {
        if ($gtin === null && $batch === null && $mfgDate === null
            && $expDate === null && $serial === null
            && $pkgDate === null && $bestBefore === null) {
            return null;
        }

        return new Gs1ParsedData(
            gtin: $gtin,
            batch: $batch,
            manufacturingDate: $mfgDate,
            expirationDate: $expDate,
            serialNumber: $serial,
            packagingDate: $pkgDate,
            bestBeforeDate: $bestBefore,
        );
    }

    private static function normalizeGtin(string $value): ?string
    {
        $value = trim($value);

        if (!self::isValidGtin($value)) {
            return null;
        }

        return str_pad($value, 14, '0', STR_PAD_LEFT);
    }

    /**
     * Convert GS1 YYMMDD to ISO-8601 YYYY-MM-DD.
     *
     * Century rule: GS1 uses 2000-2099 range for all YY values.
     * Day 00 means "unknown day" and is normalised to 01.
     */
    private static function normalizeDate(string $yymmdd): ?string
    {
        if (strlen($yymmdd) !== 6 || !ctype_digit($yymmdd)) {
            return null;
        }

        $yy = (int) substr($yymmdd, 0, 2);
        $mm = (int) substr($yymmdd, 2, 2);
        $dd = substr($yymmdd, 4, 2);

        $year = 2000 + $yy;

        if ($dd === '00') {
            $dd = '01';
        }

        if ($mm < 1 || $mm > 12 || !checkdate($mm, (int) $dd, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%s', $year, $mm, $dd);
    }
}
