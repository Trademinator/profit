<?php

declare(strict_types=1);

namespace Trademinator\Profit;

use Trademinator\Profit\Exception\InsufficientInventory;
use Trademinator\Profit\Exception\InvalidInput;
use Trademinator\Profit\Internal\Decimal as D;
use Trademinator\Profit\Internal\Input;

/** Pure calculations over complete normalized inventory snapshots. See docs/API.md. */
final readonly class Calculator
{
    public function __construct(private PackageRevision $revision)
    {
    }

    public function acquisition(mixed $input): array
    {
        $r = Input::fields($input, [
            'gross_base' => 'decimal', 'gross_quote_cost' => 'decimal', 'base_fee' => 'decimal',
            'quote_fee' => 'decimal', 'other_fee_quote_cost' => 'nullable_decimal',
        ]);
        $quantity = D::sub($r['gross_base'], $r['base_fee']);
        if (D::compare($quantity, '0') < 0) {
            throw new InvalidInput('base_fee exceeds gross_base.');
        }
        $cost = $quantity === '0' || $r['other_fee_quote_cost'] === null
            ? null : D::add(D::add($r['gross_quote_cost'], $r['quote_fee']), $r['other_fee_quote_cost']);

        return $this->result('acquisition', $r, [
            'acquisition_quantity' => $quantity, 'acquisition_cost' => $cost, 'creates_lot' => $quantity !== '0',
        ]);
    }

    /**
     * Original-ratio eligibility, not a guarantee of gain after final-basis rounding.
     * syntheticSale() also checks modeled proceeds against the allocated basis.
     */
    public function capacity(mixed $input): array
    {
        $r = Input::inventory($input, [
            'price' => 'positive', ...Input::SELL_FEES, 'minimum_profit' => 'decimal',
            'reserved_base' => 'decimal', 'competing_spend' => 'bool',
        ]);

        return $this->result('capacity', $r, self::capacityData($r));
    }

    public function consume(mixed $input): array
    {
        $r = Input::inventory($input, ['base_debit' => 'decimal']);

        return $this->result('consume', $r, self::consumeData($r['lots'], $r['base_debit'], $r['quote_currency']));
    }

    /** Validate a complete inventory and return its normalized lots in newest-first order. */
    public function orderedLots(mixed $input): array
    {
        return Input::inventory($input, [])['lots'];
    }

    public function split(mixed $input): array
    {
        $r = Input::fields($input, [
            'lot' => 'lot', 'quantity' => 'positive', 'destination_lot_id' => 'id', 'destination_scope_id' => 'id',
        ]);
        $source = $r['lot'];
        if ($source['lot_id'] === $r['destination_lot_id']) {
            throw new InvalidInput('Destination lot_id must differ from source lot_id.');
        }
        if (D::compare($r['quantity'], $source['remaining_quantity']) > 0) {
            throw new InsufficientInventory();
        }
        $cost = self::matchCost($source, $r['quantity']);
        $destination = array_replace($source, [
            'lot_id' => $r['destination_lot_id'], 'scope_id' => $r['destination_scope_id'],
            'remaining_quantity' => $r['quantity'], 'remaining_cost' => $cost,
        ]);
        $source['remaining_quantity'] = D::sub($source['remaining_quantity'], $r['quantity']);
        $source['remaining_cost'] = $cost === null ? null : D::sub($source['remaining_cost'], $cost);

        return $this->result('split', $r, ['source' => $source, 'destination' => $destination]);
    }

    /** Profit from an already valued aggregate basis; sale() also performs matching. */
    public function realization(mixed $input): array
    {
        $r = Input::fields($input, [
            'matched_basis' => 'nullable_decimal', 'gross_quote_proceeds' => 'decimal',
            'quote_fee' => 'decimal', 'other_fee_quote_cost' => 'nullable_decimal',
        ]);

        return $this->result('realization', $r, self::realizationData($r));
    }

    /** Record an observed SELL, even if eligibility would have rejected it. */
    public function sale(mixed $input): array
    {
        $r = Input::inventory($input, Input::ACTUAL_SALE);

        return $this->result('sale', $r, self::saleData($r));
    }

    /** Conservative debit to reserve after the caller has sized a SELL. */
    public function reservation(mixed $input): array
    {
        $r = Input::fields($input, ['sold_base' => 'decimal', ...Input::SELL_FEES]);

        return $this->result('reservation', $r, [
            'base_debit' => D::roundUp(D::product($r['sold_base'], self::baseMultiplier($r))),
        ]);
    }

    /** Normalize venue aliases for either side; either is only a prospective SELL bound. */
    public function feeMode(mixed $input): array
    {
        $r = Input::fields($input, ['side' => 'side', 'fee_mode' => 'alias']);
        if ($r['side'] === 'buy' && $r['fee_mode'] === 'either') {
            throw new InvalidInput('either is a SELL bound, not a BUY fee currency.');
        }
        $mode = match ($r['fee_mode']) {
            'get' => $r['side'] === 'buy' ? 'base' : 'quote',
            'give' => $r['side'] === 'buy' ? 'quote' : 'base',
            default => $r['fee_mode'],
        };

        return $this->result('fee_mode', $r, ['fee_mode' => $mode]);
    }

    /**
     * Model one fully executed SELL on an unreserved wallet. The execution model
     * supplies its final price and quantity. A rejected proposal retains inventory.
     */
    public function syntheticSale(mixed $input): array
    {
        $r = Input::inventory($input, [
            'sold_base' => 'positive', 'price' => 'positive', ...Input::SELL_FEES, 'minimum_profit' => 'decimal',
        ]);
        if ($r['fee_mode'] === 'either') {
            throw new InvalidInput('A synthetic fill needs a resolved base or quote fee currency.');
        }
        $capacity = self::capacityData($r + ['reserved_base' => '0', 'competing_spend' => false]);
        if (D::compare($r['sold_base'], $capacity['sell_quantity']) > 0) {
            return $this->result('synthetic_sale', $r, [
                'filled' => false, 'stop_reason' => 'exceeds_profitable_capacity', 'capacity' => $capacity,
                'sale' => null, 'remaining_lots' => self::nonempty($r['lots']),
            ]);
        }
        $gross = D::truncate(D::product($r['price'], $r['sold_base']));
        $baseFee = $r['fee_mode'] === 'base' ? D::truncate(D::product($r['sold_base'], $r['fee_rate'])) : '0';
        $quoteFee = $r['fee_mode'] === 'quote' ? D::truncate(D::product($gross, $r['fee_rate'])) : '0';
        $sale = self::saleData($r + [
            'base_fee' => $baseFee, 'gross_quote_proceeds' => $gross,
            'quote_fee' => $quoteFee, 'other_fee_quote_cost' => '0',
        ]);
        // Cross-product at full precision: the final remainder can remove a tiny
        // apparent gain even when the original-ratio eligibility test passed.
        $filled = $sale['total_basis'] !== null && $sale['net_quote_proceeds'] !== null
            && D::compare($sale['net_quote_proceeds'], D::product($sale['total_basis'], D::add('1', $r['minimum_profit']))) > 0;

        return $this->result('synthetic_sale', $r, [
            'filled' => $filled, 'stop_reason' => $filled ? null : 'quantized_margin_not_met',
            'capacity' => $capacity, 'sale' => $filled ? $sale : null,
            'remaining_lots' => $filled ? $sale['remaining_lots'] : self::nonempty($r['lots']),
        ]);
    }

    private function result(string $operation, array $input, array $data): array
    {
        return [
            'algorithm' => Algorithm::ID, 'package' => $this->revision->toArray(),
            'operation' => $operation, 'inputs' => $input, ...$data,
        ];
    }

    private static function baseMultiplier(array $r): string
    {
        return in_array($r['fee_mode'], ['base', 'either'], true) ? D::add('1', $r['fee_rate']) : '1';
    }

    private static function totalQuantity(array $lots): string
    {
        $total = '0';
        foreach ($lots as $lot) {
            $total = D::add($total, $lot['remaining_quantity']);
        }

        return $total;
    }

    private static function nonempty(array $lots): array
    {
        return array_values(array_filter($lots, static fn (array $lot): bool => $lot['remaining_quantity'] !== '0'));
    }

    private static function capacityData(array $r): array
    {
        $result = ['sell_quantity' => '0', 'eligible_base' => '0', 'stop_reason' => 'inventory_exhausted', 'blocking_lot_id' => null];
        if ($r['competing_spend']) {
            return array_replace($result, ['stop_reason' => 'competing_spend']);
        }
        $reserved = $r['reserved_base'];
        if (D::compare($reserved, self::totalQuantity($r['lots'])) > 0) {
            return array_replace($result, ['stop_reason' => 'reservation_exceeds_inventory']);
        }
        $u = self::baseMultiplier($r);
        $v = in_array($r['fee_mode'], ['quote', 'either'], true)
            ? D::product($r['price'], D::sub('1', $r['fee_rate'])) : $r['price'];
        foreach ($r['lots'] as $lot) {
            $used = D::min($reserved, $lot['remaining_quantity']);
            $reserved = D::sub($reserved, $used);
            $quantity = D::sub($lot['remaining_quantity'], $used);
            if ($quantity === '0') {
                continue;
            }
            if ($lot['quote_currency'] !== $r['quote_currency']) {
                $reason = 'quote_mismatch';
            } elseif ($lot['acquisition_cost'] === null) {
                $reason = 'unknown_cost';
            } elseif (D::compare(
                D::product($v, $lot['acquisition_quantity']),
                D::product(D::product($lot['acquisition_cost'], $u), D::add('1', $r['minimum_profit'])),
            ) <= 0) {
                $reason = 'not_strictly_profitable';
            } else {
                $result['eligible_base'] = D::add($result['eligible_base'], $quantity);
                continue;
            }
            $result['stop_reason'] = $reason;
            $result['blocking_lot_id'] = $lot['lot_id'];
            break;
        }
        $result['sell_quantity'] = D::divide($result['eligible_base'], $u);

        return $result;
    }

    private static function matchCost(array $lot, string $quantity): ?string
    {
        if ($lot['acquisition_cost'] === null) {
            return null;
        }

        return D::compare($quantity, $lot['remaining_quantity']) === 0
            ? $lot['remaining_cost']
            : D::divide(D::product($quantity, $lot['acquisition_cost']), $lot['acquisition_quantity']);
    }

    private static function consumeData(array $lots, string $debit, string $quote): array
    {
        if (D::compare($debit, self::totalQuantity($lots)) > 0) {
            throw new InsufficientInventory();
        }
        $matches = [];
        $remaining = [];
        $basis = '0';
        foreach ($lots as $lot) {
            $quantity = D::min($debit, $lot['remaining_quantity']);
            if ($quantity !== '0') {
                $cost = self::matchCost($lot, $quantity);
                $matches[] = [
                    'lot_id' => $lot['lot_id'], 'quantity' => $quantity,
                    'cost' => $cost, 'quote_currency' => $lot['quote_currency'],
                ];
                $basis = $basis === null || $cost === null || $lot['quote_currency'] !== $quote
                    ? null : D::add($basis, $cost);
                $debit = D::sub($debit, $quantity);
                $lot['remaining_quantity'] = D::sub($lot['remaining_quantity'], $quantity);
                $lot['remaining_cost'] = $cost === null ? null : D::sub($lot['remaining_cost'], $cost);
            }
            if ($lot['remaining_quantity'] !== '0') {
                $remaining[] = $lot;
            }
        }

        return ['total_basis' => $basis, 'matches' => $matches, 'remaining_lots' => $remaining];
    }

    private static function realizationData(array $r): array
    {
        $net = $r['other_fee_quote_cost'] === null
            ? null : D::sub(D::sub($r['gross_quote_proceeds'], $r['quote_fee']), $r['other_fee_quote_cost']);
        $profit = $net === null || $r['matched_basis'] === null ? null : D::sub($net, $r['matched_basis']);

        return [
            'net_quote_proceeds' => $net, 'realized_profit' => $profit,
            'unavailable_reason' => $net === null ? 'unknown_fee_valuation' : ($profit === null ? 'unknown_basis' : null),
        ];
    }

    private static function saleData(array $r): array
    {
        $debit = D::add($r['sold_base'], $r['base_fee']);
        $consumed = self::consumeData($r['lots'], $debit, $r['quote_currency']);
        $profit = self::realizationData($r + ['matched_basis' => $consumed['total_basis']]);

        return [
            'quote_currency' => $r['quote_currency'], 'base_debit' => $debit,
            'gross_quote_proceeds' => $r['gross_quote_proceeds'], 'base_fee' => $r['base_fee'],
            'quote_fee' => $r['quote_fee'], 'other_fee_quote_cost' => $r['other_fee_quote_cost'],
            ...$consumed, ...$profit,
        ];
    }
}
