<?php

namespace App\Services\Notify;

/**
 * EA-8 (F-02): a rule's optional "conditions" were saved but never read, so a rule meant for large amounts sent for
 * every amount. Conditions test the event's own values (never the recipient's behaviour): every condition must hold.
 *
 *   {"status": "overdue"}   the value equals it (a list means "is one of")
 *   {"amount_gt": 100}      greater than; also _gte, _lt, _lte, _not (not equal)
 *
 * A field that is not in the event does not satisfy a condition, so an incomplete event is held back, not sent.
 */
final class RuleConditions
{
    private const OPERATORS = ['_gte' => '>=', '_lte' => '<=', '_gt' => '>', '_lt' => '<', '_not' => '!='];

    /**
     * @param  array<string, mixed>|null  $conditions
     * @param  array<string, mixed>  $values  the event's data
     */
    public static function pass(?array $conditions, array $values): bool
    {
        foreach ($conditions ?? [] as $key => $expected) {
            if (! self::holds((string) $key, $expected, $values)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private static function holds(string $key, mixed $expected, array $values): bool
    {
        // A field literally called "x_gt" is an equality test on that field; otherwise the suffix is an operator.
        if (data_get($values, $key) === null) {
            foreach (self::OPERATORS as $suffix => $operator) {
                if (str_ends_with($key, $suffix) && strlen($key) > strlen($suffix)) {
                    return self::compare(data_get($values, substr($key, 0, -strlen($suffix))), $operator, $expected);
                }
            }
        }

        $actual = data_get($values, $key);

        if (is_array($expected)) {
            return $actual !== null && in_array((string) $actual, array_map('strval', $expected), true);
        }

        return $actual !== null && self::equal($actual, $expected);
    }

    private static function compare(mixed $actual, string $operator, mixed $expected): bool
    {
        if ($actual === null || is_array($actual) || is_array($expected)) {
            return false;
        }

        if ($operator === '!=') {
            return ! self::equal($actual, $expected);
        }

        if (! is_numeric($actual) || ! is_numeric($expected)) {
            return false;
        }

        return match ($operator) {
            '>' => $actual + 0 > $expected + 0,
            '>=' => $actual + 0 >= $expected + 0,
            '<' => $actual + 0 < $expected + 0,
            default => $actual + 0 <= $expected + 0,
        };
    }

    private static function equal(mixed $actual, mixed $expected): bool
    {
        if (is_array($actual)) {
            return false;
        }

        if (is_numeric($actual) && is_numeric($expected)) {
            return $actual + 0 == $expected + 0;
        }

        return strtolower((string) (is_bool($actual) ? ($actual ? 'true' : 'false') : $actual)) === strtolower((string) (is_bool($expected) ? ($expected ? 'true' : 'false') : $expected));
    }
}
