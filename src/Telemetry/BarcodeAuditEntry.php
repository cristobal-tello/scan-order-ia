<?php

declare(strict_types=1);

namespace ScanOrderIa\Telemetry;

final class BarcodeAuditEntry
{
    public function __construct(
        public readonly string $region,
        public readonly string $symbology,
        public readonly string $rawValue,
        public readonly string $source,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public function toArray(bool $includeRawCode = true): array
    {
        $data = [
            'region' => $this->region,
            'symbology' => $this->symbology,
            'source' => $this->source,
        ];

        if ($includeRawCode) {
            $data['raw_value'] = $this->rawValue;
        }

        return $data;
    }
}
