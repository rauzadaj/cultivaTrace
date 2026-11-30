<?php

namespace App\Compliance\CTLS\Normalization;

final class CtlsValueNormalizer
{
    /**
     * @return array{year: string, month: string}
     */
    public function normalizePeriod(string $period): array
    {
        $period = trim($period);
        if (!preg_match('/^(?<year>\d{4})-(?<month>0[1-9]|1[0-2])$/', $period, $matches)) {
            throw new \InvalidArgumentException(sprintf('Invalid reporting period "%s". Expected YYYY-MM.', $period));
        }

        return [
            'year' => $matches['year'],
            'month' => $matches['month'],
        ];
    }

    public function normalizeRequiredInteger(mixed $value, string $field): string
    {
        $value = is_string($value) ? trim($value) : $value;
        if ($value === '' || $value === null) {
            throw new \InvalidArgumentException(sprintf('Missing required integer value for "%s".', $field));
        }

        if (filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false) {
            throw new \InvalidArgumentException(sprintf('Invalid non-negative integer value for "%s".', $field));
        }

        return (string) (int) $value;
    }

    public function normalizeRequiredDecimal(mixed $value, string $field): string
    {
        $value = is_string($value) ? trim($value) : $value;
        if ($value === '' || $value === null) {
            throw new \InvalidArgumentException(sprintf('Missing required decimal value for "%s".', $field));
        }

        if (!is_string($value) && !is_int($value)) {
            throw new \InvalidArgumentException(sprintf('Invalid decimal value for "%s".', $field));
        }

        // The official template requires two decimal places for areas. Refuse
        // excess precision instead of silently applying an unapproved rounding rule.
        $decimal = (string) $value;
        if (!preg_match('/^\d+(?:\.\d{1,2})?$/D', $decimal)) {
            throw new \InvalidArgumentException(sprintf('Invalid decimal value for "%s".', $field));
        }

        [$whole, $fraction] = array_pad(explode('.', $decimal, 2), 2, '');

        return $whole.'.'.str_pad($fraction, 2, '0');
    }

    /**
     * @param array<string, mixed> $row
     */
    public function isBlankRow(array $row): bool
    {
        foreach ($row as $value) {
            if (trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }
}
