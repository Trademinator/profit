<?php

declare(strict_types=1);

namespace Trademinator\Profit\Internal;

use Trademinator\Profit\Exception\InvalidInput;

/** @internal Validate before evaluating any blocking/unknown-evidence shortcut. */
final class Input
{
    public const INVENTORY = [
        'lots' => 'lots', 'scope_id' => 'id', 'base_currency' => 'id', 'quote_currency' => 'id',
    ];

    public const SELL_FEES = ['fee_rate' => 'rate', 'fee_mode' => 'sell_mode'];

    public const ACTUAL_SALE = [
        'sold_base' => 'decimal', 'base_fee' => 'decimal', 'gross_quote_proceeds' => 'decimal',
        'quote_fee' => 'decimal', 'other_fee_quote_cost' => 'nullable_decimal',
    ];

    public static function fields(mixed $input, array $schema, string $path = 'input'): array
    {
        if (!is_array($input)) {
            throw new InvalidInput("$path must be an associative array.");
        }
        foreach ($input as $key => $_) {
            if (!array_key_exists($key, $schema)) {
                throw new InvalidInput("$path contains an unexpected field: $key.");
            }
        }
        $out = [];
        foreach ($schema as $key => $type) {
            if (!array_key_exists($key, $input)) {
                throw new InvalidInput("$path.$key is required.");
            }
            $out[$key] = self::value($input[$key], $type, "$path.$key");
        }

        return $out;
    }

    private static function value(mixed $value, string $type, string $path): mixed
    {
        if ($type === 'nullable_decimal' && $value === null) {
            return null;
        }
        if (in_array($type, ['decimal', 'positive', 'rate', 'nullable_decimal'], true)) {
            $number = Decimal::input($value, $path);
            if (($type === 'positive' && $number === '0')
                || ($type === 'rate' && Decimal::compare($number, '1') >= 0)) {
                throw new InvalidInput("$path is outside its permitted range.");
            }

            return $number;
        }
        if ($type === 'id') {
            return self::identifier($value, $path);
        }
        if ($type === 'lot') {
            return self::lot($value, $path);
        }
        if ($type === 'lots') {
            if (!is_array($value) || !array_is_list($value)) {
                throw new InvalidInput("$path must be a list of lots.");
            }
            $lots = [];
            $seen = [];
            foreach ($value as $i => $lot) {
                $lot = self::lot($lot, "$path.$i");
                // Prefix avoids PHP's integer coercion of numeric-looking array keys.
                $key = 'lot:'.$lot['lot_id'];
                if (isset($seen[$key])) {
                    throw new InvalidInput("$path contains duplicate lot_id values.");
                }
                $seen[$key] = true;
                $lots[] = $lot;
            }
            usort($lots, static function (array $a, array $b): int {
                foreach (['acquired_at', 'lifo_key', 'lot_id'] as $field) {
                    $order = strcmp($b[$field], $a[$field]);
                    if ($order !== 0) {
                        return $order;
                    }
                }

                return 0;
            });

            return $lots;
        }
        if ($type === 'timestamp') {
            if (!is_string($value)
                || preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})T([0-9]{2}):([0-9]{2}):([0-9]{2})\.[0-9]{6}Z\z/', $value, $parts) !== 1
                || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
                || (int) $parts[4] > 23 || (int) $parts[5] > 59 || (int) $parts[6] > 59) {
                throw new InvalidInput("$path must be a valid UTC timestamp with exactly six microsecond digits.");
            }

            return $value;
        }
        if ($type === 'bool' && is_bool($value)) {
            return $value;
        }
        if ($type === 'sell_mode' && in_array($value, ['base', 'quote', 'either'], true)) {
            return $value;
        }
        if ($type === 'side' && in_array($value, ['buy', 'sell'], true)) {
            return $value;
        }
        if ($type === 'alias' && in_array($value, ['base', 'quote', 'either', 'get', 'give'], true)) {
            return $value;
        }

        throw new InvalidInput("$path is not a valid $type.");
    }

    public static function identifier(mixed $value, string $path): string
    {
        if (!is_string($value) || preg_match('/\A[!-~]+\z/', $value) !== 1) {
            throw new InvalidInput("$path must be nonempty printable ASCII without whitespace.");
        }

        return $value;
    }

    public static function lot(mixed $input, string $path = 'lot'): array
    {
        $lot = self::fields($input, [
            'lot_id' => 'id', 'scope_id' => 'id', 'base_currency' => 'id', 'quote_currency' => 'id',
            'acquired_at' => 'timestamp', 'lifo_key' => 'id', 'basis_id' => 'id',
            'acquisition_quantity' => 'positive', 'acquisition_cost' => 'nullable_decimal',
            'remaining_quantity' => 'decimal', 'remaining_cost' => 'nullable_decimal',
        ], $path);
        if (Decimal::compare($lot['remaining_quantity'], $lot['acquisition_quantity']) > 0) {
            throw new InvalidInput("$path remaining quantity exceeds original acquisition quantity.");
        }
        $cost = $lot['acquisition_cost'];
        $remaining = $lot['remaining_cost'];
        if (($cost === null) !== ($remaining === null)) {
            throw new InvalidInput("$path acquisition and remaining cost must be both known or both null.");
        }
        if ($cost !== null) {
            $floor = Decimal::divide(Decimal::product($lot['remaining_quantity'], $cost), $lot['acquisition_quantity']);
            if (Decimal::compare($remaining, $cost) > 0 || Decimal::compare($remaining, $floor) < 0
                || ($lot['remaining_quantity'] === '0' && $remaining !== '0')) {
                throw new InvalidInput("$path contains an inconsistent remaining cost.");
            }
        }

        return $lot;
    }

    public static function inventory(mixed $input, array $extra): array
    {
        $out = self::fields($input, self::INVENTORY + $extra);
        foreach ($out['lots'] as $lot) {
            if ($lot['scope_id'] !== $out['scope_id'] || $lot['base_currency'] !== $out['base_currency']) {
                throw new InvalidInput('Inventory must contain only the requested scope and base currency.');
            }
        }

        return $out;
    }
}
