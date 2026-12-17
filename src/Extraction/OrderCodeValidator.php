<?php

declare(strict_types=1);

namespace ScanOrderIa\Extraction;

use Psr\Clock\ClockInterface;
use ScanOrderIa\Clock\SystemClock;
use ScanOrderIa\Extraction\Exception\OrderCodeNotFoundException;

final class OrderCodeValidator implements OrderCodeValidatorInterface
{
    private readonly ClockInterface $clock;
    private readonly string $requiredSymbology;

    public function __construct(
        ?string $requiredSymbology = null,
        private readonly int $yearPrefixDigits = 2,
        private readonly int $transitionDays = 30,
        ?ClockInterface $clock = null,
    ) {
        $requiredSymbology ??= Symbology::CODE_39->value;
        $validSymbologies = Symbology::allFormats();
        if (!in_array($requiredSymbology, $validSymbologies, true)) {
            throw new \InvalidArgumentException(
                sprintf('Invalid order symbology "%s"; valid: %s', $requiredSymbology, implode(', ', $validSymbologies))
            );
        }
        $this->requiredSymbology = $requiredSymbology;
        $this->clock = $clock ?? new SystemClock();
    }

    public function requiredSymbology(): string
    {
        return $this->requiredSymbology;
    }

    /**
     * Finds and validates the order code from a list of decoded codes.
     * Returns the first CODE-39 code whose value starts with the expected year prefix.
     *
     * @param list<RawDecodedCode> $codes
     */
    public function findOrderCode(array $codes, ?\DateTimeImmutable $referenceDate = null): RawDecodedCode
    {
        $ref = $referenceDate ?? $this->clock->now();
        $allowedPrefixes = $this->computeAllowedPrefixes($ref);

        foreach ($codes as $code) {
            if ($code->symbology !== $this->requiredSymbology) {
                continue;
            }

            $prefix = substr($code->data, 0, $this->yearPrefixDigits);
            if (in_array($prefix, $allowedPrefixes, true)) {
                return $code;
            }
        }

        throw new OrderCodeNotFoundException(
            sprintf(
                'No valid %s code with year prefix [%s] found in order region.',
                $this->requiredSymbology,
                implode(', ', $allowedPrefixes)
            )
        );
    }

    /**
     * @return list<string>
     */
    private function computeAllowedPrefixes(\DateTimeImmutable $referenceDate): array
    {
        $currentYear = (int) $referenceDate->format('Y');
        $currentPrefix = substr((string) $currentYear, -$this->yearPrefixDigits);

        $prefixes = [$currentPrefix];

        // Check if we're within the transition window (first N days of the year)
        $dayOfYear = (int) $referenceDate->format('z'); // 0-based
        if ($dayOfYear < $this->transitionDays) {
            $previousYear = $currentYear - 1;
            $previousPrefix = substr((string) $previousYear, -$this->yearPrefixDigits);
            $prefixes[] = $previousPrefix;
        }

        return $prefixes;
    }
}
