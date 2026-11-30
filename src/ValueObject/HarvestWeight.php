<?php

declare(strict_types=1);

namespace App\ValueObject;

/**
 * Exact gram weight at the precision of harvest_record NUMERIC(10,2).
 * The scale and maximum come from the existing column, not a regulatory limit.
 */
final readonly class HarvestWeight
{
    private function __construct(private int $cents)
    {
    }

    public static function fromString(string $value): self
    {
        if (!preg_match('/^(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,2})?$/D', $value)) {
            throw new \InvalidArgumentException('Weight must fit NUMERIC(10,2) in grams.');
        }

        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');

        return new self(((int) $whole * 100) + (int) str_pad($fraction, 2, '0'));
    }

    public function cents(): int
    {
        return $this->cents;
    }

    public function toDecimalString(): string
    {
        return self::formatCents($this->cents);
    }

    /** Format an aggregate that may exceed the size of one NUMERIC(10,2) value. */
    public static function formatCents(int $cents): string
    {
        if ($cents < 0) {
            throw new \InvalidArgumentException('Weight cannot be negative.');
        }

        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }

    /** @param iterable<self> $weights */
    public static function sumCents(iterable $weights): int
    {
        $total = 0;
        foreach ($weights as $weight) {
            if ($total > PHP_INT_MAX - $weight->cents) {
                throw new \OverflowException('Harvest weight total exceeds integer range.');
            }
            $total += $weight->cents;
        }

        return $total;
    }

    public function compareTo(self $other): int
    {
        return $this->cents <=> $other->cents;
    }

    /** Returns a percentage rounded half up to one decimal place. */
    public function yieldRatio(self $gross): float
    {
        if ($gross->cents === 0) {
            return 0.0;
        }

        // Both operands are bounded by NUMERIC(10,2); this fits a 64-bit integer.
        $tenthsOfPercent = intdiv($this->cents * 1000 + intdiv($gross->cents, 2), $gross->cents);

        return $tenthsOfPercent / 10;
    }
}
