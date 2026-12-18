<?php

declare(strict_types=1);

require __DIR__.'/bootstrap.php';

use Trademinator\Profit\Algorithm;
use Trademinator\Profit\Calculator;
use Trademinator\Profit\Exception\ProfitException;
use Trademinator\Profit\PackageRevision;

// Synthetic test provenance, never used to label a production calculation.
$revision = new PackageRevision('test-suite', str_repeat('a', 40));
$calculator = new Calculator($revision);
$assertions = 0;

function canonical(mixed $value): mixed
{
    if (is_array($value)) {
        if (!array_is_list($value)) {
            ksort($value);
        }
        $value = array_map(canonical(...), $value);
    }

    return $value;
}

function same(mixed $expected, mixed $actual, string $label): void
{
    global $assertions;
    ++$assertions;
    if (canonical($expected) !== canonical($actual)) {
        throw new RuntimeException($label."\nExpected: ".json_encode($expected)."\nActual: ".json_encode($actual));
    }
}

function rejects(callable $call, string $reason, string $label): void
{
    try {
        $call();
    } catch (ProfitException $e) {
        same($reason, $e->reason, $label);

        return;
    }
    throw new RuntimeException("$label did not reject its input.");
}

function plus(string $a, string $b): string
{
    $s = rtrim(rtrim(bcadd($a, $b, 24), '0'), '.');

    return $s === '-0' ? '0' : $s;
}

function lot(array $changes = []): array
{
    return array_replace([
        'lot_id' => 'root', 'scope_id' => 'account-a', 'base_currency' => 'XRP', 'quote_currency' => 'USD',
        'acquired_at' => '2026-01-01T00:00:00.000000Z', 'lifo_key' => 'root', 'basis_id' => 'root',
        'acquisition_quantity' => '99', 'acquisition_cost' => '33', 'remaining_quantity' => '99', 'remaining_cost' => '33',
    ], $changes);
}

function inventory(array $lots): array
{
    return ['lots' => $lots, 'scope_id' => 'account-a', 'base_currency' => 'XRP', 'quote_currency' => 'USD'];
}

function capacityRequest(array $changes = []): array
{
    return array_replace(inventory([lot()]) + [
        'price' => '1', 'fee_rate' => '0', 'fee_mode' => 'quote', 'minimum_profit' => '0',
        'reserved_base' => '0', 'competing_spend' => false,
    ], $changes);
}

function runVector(Calculator $calculator, array $case): array
{
    $input = $case['input'];
    if ($case['operation'] === 'sale_sequence') {
        $lots = [$input['lot']];
        $costs = [];
        $profits = [];
        $total = '0';
        foreach ($input['steps'] as $step) {
            $result = $calculator->sale(inventory($lots) + $step);
            $costs[] = $result['total_basis'];
            $profits[] = $result['realized_profit'];
            $total = plus($total, $result['realized_profit']);
            $lots = $result['remaining_lots'];
        }

        return [
            'algorithm' => Algorithm::ID, 'allocated_costs' => $costs, 'realized_profits' => $profits,
            'total_realized_profit' => $total, 'remaining_quantity' => $lots[0]['remaining_quantity'] ?? '0',
            'remaining_cost' => $lots[0]['remaining_cost'] ?? '0',
        ];
    }
    $result = $calculator->{$case['operation']}($input);
    same(Algorithm::ID, $result['algorithm'], $case['id'].' algorithm');
    if ($case['operation'] === 'consume') {
        // P1 uses compact remaining-lot expectations. The runtime returns whole
        // normalized lots, ready for a subsequent calculation without lost lineage.
        $result['remaining'] = array_map(static fn (array $l): array => [
            'lot_id' => $l['lot_id'], 'quantity' => $l['remaining_quantity'], 'cost' => $l['remaining_cost'],
        ], $result['remaining_lots']);
    }

    return array_intersect_key($result, $case['expected']);
}

$vectors = json_decode(file_get_contents(dirname(__DIR__).'/spec/vectors.json'), true, 512, JSON_THROW_ON_ERROR);
$overrides = json_decode(file_get_contents(dirname(__DIR__).'/spec/vectors-v2-overrides.json'), true, 512, JSON_THROW_ON_ERROR);
same('strict-lifo-v2', Algorithm::ID, 'current algorithm');
same(2, Algorithm::CONTRACT_VERSION, 'current contract version');
same(Algorithm::ID, $overrides['algorithm'], 'override algorithm');
same($vectors['algorithm'], $overrides['inherited_algorithm'], 'frozen vector algorithm');
same(['bytewise-order-for-numeric-looking-keys'], array_keys($overrides['cases']), 'only approved numerical change');
same(1, count(array_filter($vectors['cases'], static fn (array $case): bool => isset($overrides['cases'][$case['id']]))), 'override exists exactly once');
foreach ($vectors['cases'] as &$case) {
    // Preserve v1 evidence on disk; v2 changes only identity and the explicit case above.
    $case['expected']['algorithm'] = Algorithm::ID;
    $case['expected'] = $overrides['cases'][$case['id']] ?? $case['expected'];
}
unset($case);
$originalScale = bcscale();
try {
    // Deliberately vary host state. Production code must never use or alter it.
    foreach ([0, 7, 24, 100] as $scale) {
        bcscale($scale);
        foreach ($vectors['cases'] as $case) {
            $before = serialize($case['input']);
            same($case['expected'], runVector($calculator, $case), $case['id']." at scale $scale");
            same($before, serialize($case['input']), $case['id'].' input immutability');
        }
        foreach ($vectors['rejections'] as $case) {
            rejects(fn () => $calculator->{$case['operation']}($case['input']), $case['expected_error'], $case['id']);
        }
        same($scale, bcscale(), 'global BCMath scale unchanged');
    }
} finally {
    bcscale($originalScale);
}

// Canonical provenance and input order are stable, including decimal formatting.
$request = capacityRequest(['price' => '1.000']);
$result = $calculator->capacity($request);
same($revision->toArray(), $result['package'], 'package provenance');
same('capacity', $result['operation'], 'operation provenance');
same('1', $result['inputs']['price'], 'normalized decimal input');
same('quote', $result['inputs']['fee_mode'], 'normalized SELL mode');
$lots = [lot(['lot_id' => '9', 'lifo_key' => '9']), lot(['lot_id' => '10', 'lifo_key' => '10'])];
same($calculator->capacity(capacityRequest(['lots' => $lots])), $calculator->capacity(capacityRequest(['lots' => array_reverse($lots)])), 'permutation including envelope');
same('10', $calculator->consume(inventory($lots) + ['base_debit' => '1'])['matches'][0]['lot_id'], 'numeric keys sorted with automatic padding');

// A profitable difference at the 48th fractional place must not become equality.
$nearOne = '1.000000000000000000000001';
$nearCost = '1.000000000000000000000002';
same($nearOne, $calculator->capacity(capacityRequest([
    'price' => $nearOne,
    'lots' => [lot(['acquisition_quantity' => $nearOne, 'remaining_quantity' => $nearOne,
        'acquisition_cost' => $nearCost, 'remaining_cost' => $nearCost])],
]))['sell_quantity'], 'cross-product retains sub-24-place difference');
$large = '999999999999999999999999999999999999999999999999';
same($large, $calculator->capacity(capacityRequest([
    'lots' => [lot(['acquisition_quantity' => $large, 'remaining_quantity' => $large,
        'acquisition_cost' => '1', 'remaining_cost' => '1'])],
]))['sell_quantity'], 'quantities exceed native integer and float precision');

// Reject malformed data even when a competing spend or missing fee valuation
// would otherwise short-circuit the calculation.
foreach ([1, 1.0, true, null, '01', '.1', '1.', '-0', '+1', '1e0', ' 1', "1\n", '0.0000000000000000000000001'] as $bad) {
    rejects(fn () => $calculator->capacity(capacityRequest(['price' => $bad, 'competing_spend' => true])), 'invalid_input', 'invalid price');
}
foreach (['', 'bad id', "x\n", 'é'] as $bad) {
    rejects(fn () => $calculator->consume(array_replace(inventory([]), ['scope_id' => $bad, 'base_debit' => '0'])), 'invalid_input', 'invalid scope');
}
foreach (['2026-02-29T00:00:00.000000Z', '2026-01-01T24:00:00.000000Z', '2026-01-01T00:60:00.000000Z', '2026-01-01T00:00:60.000000Z', '2026-01-01T00:00:00.0Z', '0000-01-01T00:00:00.000000Z'] as $bad) {
    rejects(fn () => $calculator->capacity(capacityRequest(['lots' => [lot(['acquired_at' => $bad])]])), 'invalid_input', 'invalid timestamp');
}
$calculator->capacity(capacityRequest(['lots' => [lot(['acquired_at' => '2024-02-29T23:59:59.999999Z'])]]));
foreach ([
    ['remaining_quantity' => '100'], ['remaining_cost' => '34'], ['remaining_cost' => '32'],
    ['acquisition_quantity' => '0'], ['remaining_quantity' => '0'], ['base_currency' => 'BTC'],
    ['acquisition_cost' => null], ['remaining_cost' => null],
] as $bad) {
    rejects(fn () => $calculator->capacity(capacityRequest(['lots' => [lot($bad)], 'competing_spend' => true])), 'invalid_input', 'invalid lot');
}
rejects(fn () => $calculator->capacity(null), 'invalid_input', 'non-array request');
$missing = capacityRequest();
unset($missing['minimum_profit']);
rejects(fn () => $calculator->capacity($missing), 'invalid_input', 'missing field');
rejects(fn () => $calculator->capacity(capacityRequest() + ['typo' => '0']), 'invalid_input', 'unexpected field');
rejects(fn () => $calculator->capacity(capacityRequest(['competing_spend' => 1])), 'invalid_input', 'boolean coercion');
rejects(fn () => $calculator->capacity(capacityRequest(['lots' => ['key' => lot()]])), 'invalid_input', 'non-list inventory');
rejects(fn () => $calculator->acquisition(['gross_base' => '1', 'base_fee' => '2', 'gross_quote_cost' => '1', 'quote_fee' => '0', 'other_fee_quote_cost' => null]), 'invalid_input', 'negative net acquisition');
rejects(fn () => $calculator->realization(['matched_basis' => '-1', 'gross_quote_proceeds' => '1', 'quote_fee' => '0', 'other_fee_quote_cost' => null]), 'invalid_input', 'validate before unknown fee');
rejects(fn () => new PackageRevision('dev-main', 'short-sha'), 'invalid_input', 'revision requires full commit');
rejects(fn () => new PackageRevision('', str_repeat('a', 40)), 'invalid_input', 'revision requires version');

// Transfers preserve the original ratio, including repeated 1/3 allocations.
$source = lot();
$destinations = [];
foreach (['1', '1', '7', '23', '67'] as $i => $quantity) {
    $split = $calculator->split(['lot' => $source, 'quantity' => $quantity, 'destination_lot_id' => 'destination-'.$i, 'destination_scope_id' => 'account-b']);
    same($source['remaining_cost'], plus($split['source']['remaining_cost'], $split['destination']['remaining_cost']), 'split cost conservation');
    same($source['remaining_quantity'], plus($split['source']['remaining_quantity'], $split['destination']['remaining_quantity']), 'split quantity conservation');
    $source = $split['source'];
    $destination = $split['destination'];
    $destinations[] = $destination;
    same('0', $calculator->capacity(capacityRequest(['lots' => [$destination], 'scope_id' => 'account-b', 'price' => '0.34', 'fee_rate' => '0.02', 'fee_mode' => 'base']))['sell_quantity'], 'transfer exact break-even remains blocked');
    foreach (['basis_id', 'lifo_key', 'acquired_at', 'acquisition_quantity', 'acquisition_cost'] as $key) {
        same(lot()[$key], $destination[$key], 'transfer preserves '.$key);
    }
}
same('0', $source['remaining_quantity'], 'fully transferred source empty');
same('33', array_reduce($destinations, static fn (string $sum, array $l): string => plus($sum, $l['remaining_cost']), '0'), 'all transferred basis conserved');
$closed = $calculator->consume(array_replace(inventory($destinations), ['scope_id' => 'account-b', 'base_debit' => '99']));
same('33', $closed['total_basis'], 'closing transferred fragments allocates full basis');
same([], $closed['remaining_lots'], 'closed inventory empty');

// Fee aliases and reservation ceiling include fractions below the amount grid.
foreach (['buy' => ['get' => 'base', 'give' => 'quote'], 'sell' => ['get' => 'quote', 'give' => 'base']] as $side => $aliases) {
    foreach ($aliases as $alias => $expected) {
        same($expected, $calculator->feeMode(['side' => $side, 'fee_mode' => $alias])['fee_mode'], 'side fee alias');
    }
}
rejects(fn () => $calculator->feeMode(['side' => 'buy', 'fee_mode' => 'either']), 'invalid_input', 'either is SELL-only');
same('1.000000000000000000000003', $calculator->reservation(['sold_base' => '1.000000000000000000000001', 'fee_rate' => '0.000000000000000000000001', 'fee_mode' => 'base'])['base_debit'], 'ceil exact 48-place product');
same('1.000000000000000000000001', $calculator->reservation(['sold_base' => '1.000000000000000000000001', 'fee_rate' => '0.1', 'fee_mode' => 'quote'])['base_debit'], 'quote fee does not add base reservation');

// Signed net proceeds and null evidence are distinct from a zero gain.
$sale = inventory([lot(['acquisition_quantity' => '3', 'remaining_quantity' => '3', 'acquisition_cost' => '3', 'remaining_cost' => '3'])]) + [
    'sold_base' => '2', 'base_fee' => '1', 'gross_quote_proceeds' => '1', 'quote_fee' => '2', 'other_fee_quote_cost' => '1',
];
$loss = $calculator->sale($sale);
same('-2', $loss['net_quote_proceeds'], 'negative net proceeds');
same('-5', $loss['realized_profit'], 'signed loss with base cost once');
same([], $loss['remaining_lots'], 'base fee inventory consumed');
same(null, $calculator->sale(array_replace($sale, ['other_fee_quote_cost' => null]))['realized_profit'], 'unknown fee blocks profit only');
same('unknown_basis', $calculator->sale(array_replace($sale, ['quote_currency' => 'CAD']))['unavailable_reason'], 'currency mismatch gives null profit');
$before = serialize($sale);
rejects(fn () => $calculator->sale(array_replace($sale, ['sold_base' => '3'])), 'insufficient_inventory', 'fees included in inventory debit');
same($before, serialize($sale), 'failed sale does not mutate caller state');

// Synthetic amounts are truncated before the final strict monetary check.
$synthetic = inventory([lot(['acquisition_quantity' => '2', 'remaining_quantity' => '2', 'acquisition_cost' => '2', 'remaining_cost' => '2'])]) + [
    'sold_base' => '1', 'price' => '2', 'fee_mode' => 'quote', 'fee_rate' => '0.01', 'minimum_profit' => '0',
];
$fill = $calculator->syntheticSale($synthetic);
same(true, $fill['filled'], 'profitable synthetic fill');
same('0.98', $fill['sale']['realized_profit'], 'synthetic quote fee profit');
same('0.02', $fill['sale']['quote_fee'], 'synthetic quote fee amount');
$baseFill = $calculator->syntheticSale(array_replace($synthetic, ['fee_mode' => 'base']));
same('1.01', $baseFill['sale']['base_debit'], 'synthetic base fee debit');
same('0.99', $baseFill['sale']['realized_profit'], 'synthetic base fee profit');
$blocked = $calculator->syntheticSale(array_replace($synthetic, ['price' => '1']));
same(false, $blocked['filled'], 'synthetic equality blocks');
same($synthetic['lots'], $blocked['remaining_lots'], 'blocked fill preserves inventory');
rejects(fn () => $calculator->syntheticSale(array_replace($synthetic, ['fee_mode' => 'either'])), 'invalid_input', 'synthetic needs a resolved fee');
$tiny = '0.000000000000000000000001';
$quantized = $calculator->syntheticSale(array_replace($synthetic, [
    'lots' => [lot(['acquisition_quantity' => '3', 'remaining_quantity' => '1', 'acquisition_cost' => $tiny, 'remaining_cost' => $tiny])],
    'price' => $tiny, 'fee_rate' => '0',
]));
same(false, $quantized['filled'], 'final remainder can remove apparent gain');
same('quantized_margin_not_met', $quantized['stop_reason'], 'quantization reason');
same(null, $quantized['sale'], 'no committed sale on failed final margin');
same($tiny, $quantized['remaining_lots'][0]['remaining_cost'], 'failed quantized fill retains cost');
$dust = $calculator->syntheticSale(array_replace($synthetic, [
    'lots' => [lot(['acquisition_quantity' => $tiny, 'remaining_quantity' => $tiny, 'acquisition_cost' => '0', 'remaining_cost' => '0'])],
    'sold_base' => $tiny, 'price' => '0.1', 'fee_rate' => '0',
]));
same(false, $dust['filled'], 'positive economic price can truncate gross proceeds to zero');

echo 'PASS: '.count($vectors['cases']).' inherited numerical vectors with the explicit v2 ordering correction and '.count($vectors['rejections'])." rejection vectors at four BCMath scales.\n";
echo "PASS: $assertions assertions, including API validation, provenance, transfers, reservations and synthetic fills.\n";
