<?php

declare(strict_types=1);

namespace ScanOrderIa\Telemetry;

final class MetricsCalculator
{
    public const ATTRIBUTE_SLOTS_PER_PRODUCT = 3;

    public function percentage(int $part, int $total): float
    {
        if ($total <= 0) {
            return 0.0;
        }

        return $this->clampAndRound(($part / $total) * 100.0);
    }

    /**
     * @param list<float> $values
     */
    public function average(array $values): float
    {
        if ($values === []) {
            return 0.0;
        }

        return $this->clampAndRound(array_sum($values) / count($values));
    }

    public function productAttributeCompleteness(
        ?string $batchOrSerial,
        ?string $manufacturingDate,
        ?string $expirationDate,
    ): float {
        $present = 0;

        foreach ([$batchOrSerial, $manufacturingDate, $expirationDate] as $value) {
            if ($value !== null && trim($value) !== '') {
                $present++;
            }
        }

        return $this->percentage($present, self::ATTRIBUTE_SLOTS_PER_PRODUCT);
    }

    private function clampAndRound(float $value): float
    {
        return round(max(0.0, min(100.0, $value)), 1);
    }
}
