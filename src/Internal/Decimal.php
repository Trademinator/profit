<?php

declare(strict_types=1);

namespace Trademinator\Profit\Internal;

use Trademinator\Profit\Algorithm;
use Trademinator\Profit\Exception\InvalidInput;

/** @internal Explicit-scale arithmetic; operands have already been validated. */
final class Decimal
{
    public static function input(mixed $value, string $path): string
    {
        // Reject oversized strings before regex work, normalization or BCMath.
        // This is an input bound; intermediate products retain their full precision.
        if (!is_string($value)
            || strlen($value) > Algorithm::MAX_INTEGER_DIGITS + 1 + Algorithm::AMOUNT_SCALE
            || strcspn($value, '.') > Algorithm::MAX_INTEGER_DIGITS
            || preg_match('/\A(0|[1-9][0-9]*)(\.[0-9]{1,24})?\z/', $value) !== 1) {
            throw new InvalidInput("$path must be a nonnegative decimal string with at most "
                .Algorithm::MAX_INTEGER_DIGITS.' integer digits and '.Algorithm::AMOUNT_SCALE.' fractional digits.');
        }

        return self::format($value);
    }

    public static function format(string $value): string
    {
        if (str_contains($value, '.')) {
            $value = rtrim(rtrim($value, '0'), '.');
        }

        return $value === '-0' ? '0' : $value;
    }

    public static function add(string $a, string $b): string
    {
        return self::format(bcadd($a, $b, Algorithm::AMOUNT_SCALE));
    }

    public static function sub(string $a, string $b): string
    {
        return self::format(bcsub($a, $b, Algorithm::AMOUNT_SCALE));
    }

    public static function compare(string $a, string $b): int
    {
        return bccomp($a, $b, Algorithm::COMPARISON_SCALE);
    }

    public static function min(string $a, string $b): string
    {
        return self::compare($a, $b) < 0 ? $a : $b;
    }

    public static function product(string $a, string $b): string
    {
        return self::format(bcmul($a, $b, Algorithm::COMPARISON_SCALE));
    }

    public static function divide(string $a, string $b): string
    {
        return self::format(bcdiv($a, $b, Algorithm::AMOUNT_SCALE));
    }

    public static function truncate(string $value): string
    {
        return self::format(bcadd($value, '0', Algorithm::AMOUNT_SCALE));
    }

    public static function roundUp(string $value): string
    {
        $truncated = self::truncate($value);

        return self::compare($value, $truncated) > 0
            ? self::add($truncated, '0.000000000000000000000001')
            : $truncated;
    }
}
