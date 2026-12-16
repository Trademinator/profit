<?php

declare(strict_types=1);

require __DIR__.'/bootstrap.php';

use Trademinator\Profit\Calculator;
use Trademinator\Profit\PackageRevision;

$calculator = new Calculator(new PackageRevision('historical-test', str_repeat('b', 40)));
$assertions = 0;
function equal(mixed $expected, mixed $actual, string $label): void
{
    global $assertions;
    ++$assertions;
    if ($expected !== $actual) {
        throw new RuntimeException($label."\nExpected: ".json_encode($expected)."\nActual: ".json_encode($actual));
    }
}
function decimal(string $value): string
{
    $value = str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;

    return $value === '-0' ? '0' : $value;
}
function add(string $left, string $right): string { return decimal(bcadd($left, $right, 24)); }
function subtract(string $left, string $right): string { return decimal(bcsub($left, $right, 24)); }
function multiply(string $left, string $right): string { return decimal(bcmul($left, $right, 24)); }
function total(array $lots, string $field): string
{
    return array_reduce($lots, fn (string $sum, array $lot): string => add($sum, $lot[$field]), '0');
}
function snapshot(array $lots): array
{
    return ['lots' => $lots, 'scope_id' => 'p3', 'base_currency' => 'XRP', 'quote_currency' => 'USD'];
}
function historyLot(string $id, string $quantity, ?string $cost, int $sequence = 0, array $changes = []): array
{
    return array_replace([
        'lot_id' => $id, 'scope_id' => 'p3', 'base_currency' => 'XRP', 'quote_currency' => 'USD',
        'acquired_at' => '2020-01-01T00:00:00.000000Z', 'lifo_key' => sprintf('%010d', $sequence), 'basis_id' => $id,
        'acquisition_quantity' => $quantity, 'acquisition_cost' => $cost,
        'remaining_quantity' => $quantity, 'remaining_cost' => $cost,
    ], $changes);
}
function preview(array $lots, string $price, string $rate = '0', string $mode = 'quote', string $minimum = '0', string $reserved = '0', bool $competing = false): array
{
    global $calculator;

    return $calculator->capacity(snapshot($lots) + ['price' => $price, 'fee_rate' => $rate, 'fee_mode' => $mode,
        'minimum_profit' => $minimum, 'reserved_base' => $reserved, 'competing_spend' => $competing]);
}
function simulated(array $lots, string $quantity, string $price, string $rate = '0', string $mode = 'quote', string $minimum = '0'): array
{
    global $calculator;

    return $calculator->syntheticSale(snapshot($lots) + ['sold_base' => $quantity, 'price' => $price,
        'fee_rate' => $rate, 'fee_mode' => $mode, 'minimum_profit' => $minimum]);
}
function sequence(array $steps): array
{
    $lots = [historyLot('buy', '2.97', '3')];
    $profit = $net = $basis = '0';
    foreach ($steps as [$quantity, $price]) {
        $result = simulated($lots, $quantity, $price, '0.01');
        equal(true, $result['filled'], 'historical sequence fills');
        $profit = add($profit, $result['sale']['realized_profit']);
        $net = add($net, $result['sale']['net_quote_proceeds']);
        $basis = add($basis, $result['sale']['total_basis']);
        $lots = $result['remaining_lots'];
    }
    equal('3', $basis, 'closed historical sequence allocates all original basis');
    equal([], $lots, 'closed historical sequence leaves no inventory');

    return ['profit' => $profit, 'cash_change' => subtract($net, '3')];
}
function probes(): array
{
    global $calculator;
    $old = historyLot('baseline:old', '5', '5');
    $new = historyLot('baseline:new', '3', '9', 1);
    $lots = [$old, $new];
    $out = [];
    $out['A'] = [preview($lots, '2')['sell_quantity'], simulated($lots, '5', '2')['filled']];
    $sale = simulated($lots, '2', '4')['sale'];
    $out['B'] = [$sale['matches'][0]['lot_id'], $sale['matches'][0]['quantity'], $sale['realized_profit']];
    $out['C'] = array_map(fn ($r) => preview($lots, '4', '0.02', 'quote', '0', $r)['sell_quantity'], ['0', '3', '9']);
    $out['D'] = array_map(fn ($m) => preview($lots, '3.08', '0.02', $m)['sell_quantity'], ['quote', 'base', 'either']);
    $out['E'] = [preview([$old, historyLot('unknown', '3', null, 1)], '4')['sell_quantity']];
    $out['F'] = [preview([$old, historyLot('cad', '3', '9', 1, ['quote_currency' => 'CAD'])], '4')['sell_quantity']];
    $out['G'] = [preview([$old], '4')['sell_quantity'], preview([$old], '4', competing: true)['sell_quantity']];
    $breakEven = [historyLot('fee-buy', '1', '99.99')];
    $out['H'] = [preview($breakEven, '101', '0.01')['sell_quantity'], simulated($breakEven, '1', '101', '0.01')['filled']];
    $minimum = [historyLot('minimum', '1', '100')];
    $out['I'] = [preview($minimum, '101')['sell_quantity'], preview($minimum, '101', minimum: '0.01')['sell_quantity'], simulated($minimum, '1', '101')['filled']];
    $partial = simulated([historyLot('get-buy', '24.75', '250')], '24', '11', '0.01');
    $out['J'] = [total($partial['remaining_lots'], 'remaining_quantity'), $partial['sale']['realized_profit']];
    $ratio = historyLot('transfer', '99', '33');
    $out['K'] = [preview([$ratio], '0.3434', '0.01', 'base', '0.02')['sell_quantity'], simulated([$ratio], '1', '0.3434', '0.01', 'base', '0.02')['filled']];
    $closed = sequence([['1.5', '2'], ['1.42', '2.1'], ['0.05', '3']]);
    $out['L'] = [$closed['profit'], subtract($closed['profit'], $closed['cash_change'])];
    $a = sequence([['2.22', '1.35'], ['0.75', '2.01']]);
    $b = sequence([['1.98', '1.51'], ['0.99', '1.53']]);
    // Only compare computed profit here. Application cohort/ranking integration is P4.
    $out['M'] = [$a['profit'], $b['profit'], bccomp($a['profit'], $b['profit'], 24)];
    $transfer = $calculator->split(['lot' => $ratio, 'quantity' => '99', 'destination_lot_id' => 'destination', 'destination_scope_id' => 'p3']);
    $destination = $transfer['destination'];
    $out['N'] = [$ratio['acquisition_cost'], $destination['remaining_cost'], preview([$destination], '0.3434', '0.01', 'base', '0.02')['sell_quantity']];
    $out['O'] = [preview([$ratio], '0.34', '0.02', 'base')['sell_quantity'], preview([$destination], '0.34', '0.02', 'base')['sell_quantity']];

    return $out;
}

try {
    $baseline = json_decode(file_get_contents(__DIR__.'/historical/p0-baseline.json'), true, 512, JSON_THROW_ON_ERROR);
    $expectations = json_decode(file_get_contents(__DIR__.'/historical/probe-expectations.json'), true, 512, JSON_THROW_ON_ERROR);
    equal(1, $baseline['schema_version'], 'fixture schema');
    equal('synthetic-historical-baseline', $baseline['kind'], 'fixture origin');
    equal('d14c93888c3d4ccb30e6e69b4b5da3232c8d3f0d', $baseline['sources']['client'], 'Client pin');
    equal('cad5737da76bb7dda71630224aa7c04d9ca64cc4', $baseline['sources']['server'], 'Server pin');
    equal($baseline['sources']['audit_sha256'], hash_file('sha256', __DIR__.'/historical/p0-audit.php'), 'unchanged P0 audit');
    equal(252, count($baseline['grid']), 'complete grid');
    equal(252, count(array_unique(array_column($baseline['grid'], 'id'))), 'unique cases');
    equal(range('A', 'O'), array_keys($expectations), 'complete probe expectations');
    $originalScale = bcscale();
    try {
        foreach ([0, 7, 24, 100] as $scale) {
            bcscale($scale);
            $sold = $blocked = 0;
            foreach ($baseline['grid'] as $case) {
                $input = $case['input'];
                $rate = $input['fee_rate'];
                $mode = $input['fee_mode'];
                $buyMode = $calculator->feeMode(['side' => 'buy', 'fee_mode' => $mode])['fee_mode'];
                $sellMode = $calculator->feeMode(['side' => 'sell', 'fee_mode' => $mode])['fee_mode'];
                $lots = [];
                $cash = '1000';
                foreach ($input['purchases'] as $index => $purchase) {
                    $quantity = $purchase['quantity'];
                    $cost = multiply($quantity, $purchase['price']);
                    $baseFee = $buyMode === 'base' ? multiply($quantity, $rate) : '0';
                    $quoteFee = $buyMode === 'quote' ? multiply($cost, $rate) : '0';
                    $receipt = $calculator->acquisition(['gross_base' => $quantity, 'gross_quote_cost' => $cost,
                        'base_fee' => $baseFee, 'quote_fee' => $quoteFee, 'other_fee_quote_cost' => '0']);
                    $lots[] = historyLot('buy-'.$index, $receipt['acquisition_quantity'], $receipt['acquisition_cost'], $index);
                    $cash = subtract($cash, add($cost, $quoteFee));
                }
                $label = $case['id']." scale=$scale";
                equal(decimal($case['server_before']['quote']), $cash, $label.' initial quote');
                equal(decimal($case['server_before']['base']), total($lots, 'remaining_quantity'), $label.' initial base');
                equal($case['server_before']['buys'], count($lots), $label.' purchases');
                $capacity = preview($lots, $input['sell_price'], $rate, $sellMode);
                equal($case['client_capacity'], $capacity['sell_quantity'], $label.' Client capacity');
                equal($capacity, preview(array_reverse($lots), $input['sell_price'], $rate, $sellMode), $label.' ordering');
                $quantity = decimal(bcmul(bcdiv($capacity['sell_quantity'], $input['amount_step'], 0), $input['amount_step'], 24));
                $profit = '0';
                if ($quantity !== '0') {
                    $result = simulated($lots, $quantity, $input['sell_price'], $rate, $sellMode);
                    equal(true, $result['filled'], $label.' synthetic fill');
                    $cash = add($cash, $result['sale']['net_quote_proceeds']);
                    $profit = $result['sale']['realized_profit'];
                    equal(total($lots, 'remaining_cost'), add($result['sale']['total_basis'], total($result['remaining_lots'], 'remaining_cost')), $label.' cost conserved');
                    $lots = $result['remaining_lots'];
                    ++$sold;
                } else {
                    ++$blocked;
                    equal(false, simulated($lots, '0.01', $input['sell_price'], $rate, $sellMode)['filled'], $label.' blocked fill');
                }
                equal($case['server_after']['sells'], $quantity === '0' ? 0 : 1, $label.' Server sell occurrence');
                equal(decimal($case['server_after']['base']), total($lots, 'remaining_quantity'), $label.' ending base');
                equal(decimal($case['server_after']['quote']), $cash, $label.' ending quote');
                equal(decimal($case['server_after']['realized_profit']), $profit, $label.' realized profit');
            }
            equal([192, 60], [$sold, $blocked], 'historical outcome counts');
            foreach (probes() as $id => $actual) {
                equal($expectations[$id]['legacy'], $baseline['probes'][$id], $id.' frozen legacy evidence');
                equal($expectations[$id]['strict'], $actual, $id.' '.$expectations[$id]['classification']);
            }
            equal($scale, bcscale(), 'global BCMath scale unchanged');
        }
    } finally {
        bcscale($originalScale);
    }
    echo "PASS: 252 historical comparisons (192 sells, 60 blocks), 15 P0 probes at four BCMath scales; $assertions assertions.\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    exit(1);
}
