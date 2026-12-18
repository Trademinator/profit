<?php

declare(strict_types=1);

require __DIR__.'/bootstrap.php';

use Trademinator\Profit\Algorithm;
use Trademinator\Profit\Calculator;
use Trademinator\Profit\Exception\InvalidInput;
use Trademinator\Profit\PackageRevision;

$calculator = new Calculator(new PackageRevision('audit-test', str_repeat('d', 40)));
$assertions = 0;
function same(mixed $expected, mixed $actual, string $label): void
{
    global $assertions;
    ++$assertions;
    if ($expected !== $actual) {
        throw new RuntimeException($label."\nExpected: ".json_encode($expected)."\nActual: ".json_encode($actual));
    }
}
function rejects(callable $call, string $label): void
{
    try { $call(); } catch (InvalidInput $e) {
        same('invalid_input', $e->reason, $label);
        return;
    }
    throw new RuntimeException($label.' must raise InvalidInput.');
}
function acquisition(): array
{
    return ['gross_base' => '1', 'gross_quote_cost' => '1', 'base_fee' => '0',
        'quote_fee' => '0', 'other_fee_quote_cost' => '0'];
}
function lot(array $changes = []): array
{
    return array_replace([
        'lot_id' => 'buy', 'scope_id' => 'wallet', 'base_currency' => 'XRP', 'quote_currency' => 'USD',
        'acquired_at' => '2026-01-01T00:00:00.000000Z', 'lifo_key' => '1', 'basis_id' => 'buy',
        'acquisition_quantity' => '3', 'acquisition_cost' => '3', 'remaining_quantity' => '3', 'remaining_cost' => '3',
    ], $changes);
}
function inventory(array $lots): array
{
    return ['lots' => $lots, 'scope_id' => 'wallet', 'base_currency' => 'XRP', 'quote_currency' => 'USD'];
}

same(64, Algorithm::MAX_INTEGER_DIGITS, 'documented integer input bound');
same(24, Algorithm::AMOUNT_SCALE, 'fractional input precision retained');
$maximum = str_repeat('9', 64);
$maximumFraction = $maximum.'.'.str_repeat('9', 24);
$overflow = '1'.str_repeat('0', 64);
$tiny = '0.000000000000000000000001';
$twoTiny = '0.000000000000000000000002';
$oversized = str_repeat('9', 2 * 1024 * 1024);
$originalScale = bcscale();
try {
    foreach ([0, 7, 24, 100] as $scale) {
        bcscale($scale);
        foreach (['0', '1', str_repeat('9', 48), $maximum, $maximumFraction, $tiny] as $accepted) {
            $result = $calculator->acquisition(array_replace(acquisition(), ['gross_base' => $accepted]));
            same($accepted, $result['acquisition_quantity'], 'boundary decimal accepted exactly');
        }
        foreach ([$overflow, $overflow.'.'.str_repeat('9', 23), $maximum.'.'.str_repeat('9', 25),
            '0.'.str_repeat('9', 25), $oversized] as $bad) {
            rejects(fn () => $calculator->acquisition(array_replace(acquisition(), ['gross_base' => $bad])), 'oversized or over-precision acquisition');
        }
        // All public decimal paths reject huge inputs, including nullable and lot values.
        foreach (array_keys(acquisition()) as $field) {
            rejects(fn () => $calculator->acquisition(array_replace(acquisition(), [$field => $oversized])), 'bounded acquisition '.$field);
        }
        foreach (['acquisition_quantity', 'acquisition_cost', 'remaining_quantity', 'remaining_cost'] as $field) {
            rejects(fn () => $calculator->consume(inventory([lot([$field => $oversized])]) + ['base_debit' => '0']), 'bounded lot '.$field);
        }
        $capacity = inventory([lot()]) + ['price' => '2', 'fee_rate' => '0', 'fee_mode' => 'quote',
            'minimum_profit' => '0', 'reserved_base' => '0', 'competing_spend' => true];
        foreach (['price', 'fee_rate', 'minimum_profit', 'reserved_base'] as $field) {
            rejects(fn () => $calculator->capacity(array_replace($capacity, [$field => $oversized])), 'bounded blocked capacity '.$field);
        }
        rejects(fn () => $calculator->consume(inventory([lot()]) + ['base_debit' => $oversized]), 'bounded debit');
        rejects(fn () => $calculator->split(['lot' => lot(), 'quantity' => $oversized,
            'destination_lot_id' => 'destination', 'destination_scope_id' => 'wallet']), 'bounded split');
        $sale = inventory([lot()]) + ['sold_base' => '1', 'base_fee' => '0',
            'gross_quote_proceeds' => '2', 'quote_fee' => '0', 'other_fee_quote_cost' => null];
        foreach (['sold_base', 'base_fee', 'gross_quote_proceeds', 'quote_fee', 'other_fee_quote_cost'] as $field) {
            rejects(fn () => $calculator->sale(array_replace($sale, [$field => $oversized])), 'bounded observed sale '.$field);
        }
        rejects(fn () => $calculator->realization(['matched_basis' => $oversized, 'gross_quote_proceeds' => '2',
            'quote_fee' => '0', 'other_fee_quote_cost' => null]), 'validate before unknown fee shortcut');
        rejects(fn () => $calculator->reservation(['sold_base' => $oversized, 'fee_rate' => '0', 'fee_mode' => 'quote']), 'bounded reservation');
        rejects(fn () => $calculator->syntheticSale(inventory([lot()]) + ['sold_base' => $oversized,
            'price' => '2', 'fee_rate' => '0', 'fee_mode' => 'quote', 'minimum_profit' => '0']), 'bounded simulation');

        // A cap on input size must not truncate arithmetic or saturate output values.
        $sum = $calculator->acquisition(array_replace(acquisition(), ['gross_quote_cost' => $maximum, 'quote_fee' => '1']));
        same($overflow, $sum['acquisition_cost'], 'derived 65-digit sum is exact');
        rejects(fn () => $calculator->consume(inventory([lot(['acquisition_cost' => $sum['acquisition_cost'],
            'remaining_cost' => $sum['acquisition_cost']])]) + ['base_debit' => '0']), 'derived values outside input range require caller handling');
        $largeLot = lot(['acquisition_quantity' => $maximum, 'remaining_quantity' => $maximum,
            'acquisition_cost' => '0', 'remaining_cost' => '0']);
        $largeSale = $calculator->syntheticSale(inventory([$largeLot]) + ['sold_base' => $maximum,
            'price' => $maximum, 'fee_rate' => '0', 'fee_mode' => 'quote', 'minimum_profit' => '0']);
        same(true, $largeSale['filled'], 'bounded inputs retain full product');
        same(str_repeat('9', 63).'8'.str_repeat('0', 63).'1', $largeSale['sale']['realized_profit'], '128-digit product is exact');

        // Construct rounding residue through real partial consumptions, not an impossible lot.
        $lots = [lot(['acquisition_cost' => $twoTiny, 'remaining_cost' => $twoTiny])];
        $terms = ['price' => $tiny, 'fee_rate' => '0', 'fee_mode' => 'quote', 'minimum_profit' => '0'];
        foreach ([1, 2] as $step) {
            $partial = $calculator->syntheticSale(inventory($lots) + $terms + ['sold_base' => '1']);
            same(true, $partial['filled'], 'partial simulation fills '.$step);
            same('0', $partial['sale']['total_basis'], 'fractional basis truncates '.$step);
            same($tiny, $partial['sale']['realized_profit'], 'partial gain '.$step);
            $lots = $partial['remaining_lots'];
        }
        same('1', $lots[0]['remaining_quantity'], 'one unit remains');
        same($twoTiny, $lots[0]['remaining_cost'], 'all rounding residue remains in basis');
        $capacity = $calculator->capacity(inventory($lots) + $terms + ['reserved_base' => '0', 'competing_spend' => false]);
        same('1', $capacity['sell_quantity'], 'original-ratio capacity remains positive');
        $before = serialize($lots);
        $final = $calculator->syntheticSale(inventory($lots) + $terms + ['sold_base' => '1']);
        same(false, $final['filled'], 'final rounded loss is rejected');
        same('quantized_margin_not_met', $final['stop_reason'], 'final loss rejection reason');
        same(null, $final['sale'], 'rejected proposal has no committed sale');
        same($lots, $final['remaining_lots'], 'rejected proposal retains all remaining basis');
        same($before, serialize($lots), 'simulation does not mutate caller state');
        $observed = $calculator->sale(inventory($lots) + ['sold_base' => '1', 'base_fee' => '0',
            'gross_quote_proceeds' => $tiny, 'quote_fee' => '0', 'other_fee_quote_cost' => '0']);
        same('-'.$tiny, $observed['realized_profit'], 'observed loss is recorded even when simulation rejects');
        same($twoTiny, $observed['total_basis'], 'final observed fill consumes all remaining basis');
        same([], $observed['remaining_lots'], 'observed fill empties inventory');
        same($scale, bcscale(), 'ambient scale preserved');
    }
} finally {
    bcscale($originalScale);
}

// Format-valid metadata is accepted, without claiming that this code has that Git hash.
foreach ([40, 64] as $length) {
    $claim = new PackageRevision('caller-declared', str_repeat('A', $length));
    same(str_repeat('a', $length), $claim->reference, 'full reference normalized');
    $receipt = (new Calculator($claim))->acquisition(acquisition());
    same($claim->toArray(), $receipt['package'], 'receipt repeats the caller claim without attestation');
}
foreach (['', 'short-sha', str_repeat('g', 40)] as $bad) {
    rejects(fn () => new PackageRevision('caller-declared', $bad), 'invalid reference format');
}
echo "PASS: $assertions audit assertions for input limits, provenance and final rounding.\n";
