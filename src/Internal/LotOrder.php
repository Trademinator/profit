<?php

declare(strict_types=1);

namespace Trademinator\Profit\Internal;

use Trademinator\Profit\Exception\InvalidInput;

/** @internal Sort validated lots without changing their immutable ordering metadata. */
final class LotOrder
{
    public static function newest(array $lots): array
    {
        $groups = [];
        foreach ($lots as $lot) {
            $at = $lot['acquired_at'];
            $key = $lot['lifo_key'];
            $numeric = preg_match('/\A[0-9]+\z/', $key) === 1;
            if (isset($groups[$at]) && $groups[$at]['numeric'] !== $numeric) {
                throw new InvalidInput('Lots with the same acquired_at must not mix numeric and text lifo_key values.');
            }
            $groups[$at] = [
                'numeric' => $numeric,
                'width' => $numeric ? max($groups[$at]['width'] ?? 0, strlen($key) + 1) : 0,
            ];
        }

        $keys = [];
        foreach ($lots as $lot) {
            $group = $groups[$lot['acquired_at']];
            // Prefix protects numeric-looking lot IDs from PHP array-key coercion.
            $keys['lot:'.$lot['lot_id']] = $group['numeric']
                ? str_pad($lot['lifo_key'], $group['width'], '0', STR_PAD_LEFT)
                : $lot['lifo_key'];
        }
        usort($lots, static function (array $a, array $b) use ($keys): int {
            return strcmp($b['acquired_at'], $a['acquired_at'])
                ?: strcmp($keys['lot:'.$b['lot_id']], $keys['lot:'.$a['lot_id']])
                ?: strcmp($b['lot_id'], $a['lot_id']);
        });

        return $lots;
    }
}
