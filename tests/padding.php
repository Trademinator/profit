<?php

declare(strict_types=1);

require __DIR__.'/bootstrap.php';

use Trademinator\Profit\Calculator;
use Trademinator\Profit\Exception\InvalidInput;
use Trademinator\Profit\PackageRevision;

$calculator = new Calculator(new PackageRevision('padding-test', str_repeat('c', 40)));
$assertions = 0;
function same(mixed $expected, mixed $actual, string $label): void
{
    global $assertions;
    ++$assertions;
    if ($expected !== $actual) {
        throw new RuntimeException($label."\nExpected: ".json_encode($expected)."\nActual: ".json_encode($actual));
    }
}
function rejects(callable $call): void
{
    try { $call(); } catch (InvalidInput $e) {
        same('invalid_input', $e->reason, 'ambiguous mixed ordering rejected');
        return;
    }
    throw new RuntimeException('Mixed numeric and text keys at one timestamp must fail.');
}
function lot(string $key, array $changes = []): array
{
    return array_replace([
        'lot_id' => 'lot-'.$key, 'scope_id' => 'wallet', 'base_currency' => 'BTC', 'quote_currency' => 'CAD',
        'acquired_at' => '2026-01-01T00:00:00.000000Z', 'lifo_key' => $key, 'basis_id' => 'basis-'.$key,
        'acquisition_quantity' => '1', 'acquisition_cost' => '1', 'remaining_quantity' => '1', 'remaining_cost' => '1',
    ], $changes);
}
function inventory(array $lots): array
{
    return ['lots' => $lots, 'scope_id' => 'wallet', 'base_currency' => 'BTC', 'quote_currency' => 'CAD'];
}
function terms(): array
{
    return ['price' => '950', 'fee_rate' => '0', 'fee_mode' => 'quote', 'minimum_profit' => '0'];
}
function permutations(array $values): iterable
{
    if ($values === []) { yield []; return; }
    foreach ($values as $i => $value) {
        $rest = $values;
        array_splice($rest, $i, 1);
        foreach (permutations($rest) as $tail) { yield [$value, ...$tail]; }
    }
}

$originalScale = bcscale();
try {
    foreach ([0, 7, 24, 100] as $scale) {
        bcscale($scale);
        // Adjacent large values defeat float conversion; 91 digits defeat native integers.
        $keys = ['0', '9', '10', '99', '100', '9007199254740992', '9007199254740993',
            str_repeat('9', 90), '1'.str_repeat('0', 90)];
        $lots = array_map(lot(...), $keys);
        $before = serialize($lots);
        $receipt = $calculator->consume(inventory($lots) + ['base_debit' => '0']);
        same(array_reverse($keys), array_column($receipt['inputs']['lots'], 'lifo_key'), 'arbitrary-length numeric order');
        same($receipt['inputs']['lots'], $calculator->orderedLots(inventory($lots)), 'public ordering matches financial consumption');
        same($before, serialize($lots), 'caller keys stay immutable');
        same($receipt, $calculator->consume($receipt['inputs']), 'receipt replay is idempotent without growing padding');
        $prefix = $calculator->consume(inventory($lots) + ['base_debit' => '2']);
        $rest = $calculator->consume(inventory($prefix['remaining_lots']) + ['base_debit' => '7']);
        same(array_column($receipt['inputs']['lots'], 'lot_id'),
            array_column([...$prefix['matches'], ...$rest['matches']], 'lot_id'), 'removing widest keys preserves the remaining sequence');

        foreach (permutations(['9', '10', '99', '100', '0']) as $permutation) {
            $result = $calculator->consume(inventory(array_map(lot(...), $permutation)) + ['base_debit' => '2']);
            same(['lot-100', 'lot-99'], array_column($result['matches'], 'lot_id'), 'permutation-independent consumption');
            same(['10', '9', '0'], array_column($result['remaining_lots'], 'lifo_key'), 'remaining keys are original values');
        }

        // Equal numeric values use the existing bytewise fragment-ID tie-breaker.
        $equivalent = [lot('9', ['lot_id' => 'z']), lot('0009', ['lot_id' => 'a']), lot('10', ['lot_id' => 'm'])];
        same(['m', 'z', 'a'], array_column($calculator->consume(inventory($equivalent) + ['base_debit' => '3'])['matches'], 'lot_id'), 'pre-padded numeric equivalence');
        same(['lot-00', 'lot-0'], array_column($calculator->consume(inventory([lot('0'), lot('00')]) + ['base_debit' => '2'])['matches'], 'lot_id'), 'zero-valued keys tie by fragment ID');

        $text = [lot('order:9'), lot('order:10')];
        same(['order:9', 'order:10'], array_column($calculator->consume(inventory($text) + ['base_debit' => '0'])['inputs']['lots'], 'lifo_key'), 'compound identifiers retain bytewise order');
        $timestamps = [lot('999'), lot('a', ['acquired_at' => '2026-01-01T00:00:00.000001Z'])];
        same('lot-a', $calculator->consume(inventory($timestamps) + ['base_debit' => '1'])['matches'][0]['lot_id'], 'timestamp takes precedence and permits distinct key types');

        // Concrete financial regression: the tenth purchase is the latest, cheaper one.
        $purchases = [lot('9', ['acquisition_cost' => '999', 'remaining_cost' => '999']),
            lot('10', ['acquisition_cost' => '888', 'remaining_cost' => '888'])];
        $request = inventory($purchases) + terms();
        $capacity = $calculator->capacity($request + ['reserved_base' => '0', 'competing_spend' => false]);
        same('1', $capacity['sell_quantity'], 'newer cheap purchase permits one BTC');
        same('lot-9', $capacity['blocking_lot_id'], 'older expensive purchase still blocks');
        same('0', $calculator->capacity($request + ['reserved_base' => '1', 'competing_spend' => false])['sell_quantity'], 'reservation skips numeric newest lot');
        $saleInput = inventory($purchases) + ['sold_base' => '1', 'base_fee' => '0',
            'gross_quote_proceeds' => '950', 'quote_fee' => '0', 'other_fee_quote_cost' => '0'];
        $sale = $calculator->sale($saleInput);
        same(['888', '62', 'lot-10'], [$sale['total_basis'], $sale['realized_profit'], $sale['matches'][0]['lot_id']], 'observed sale uses intended basis');
        $simulation = $calculator->syntheticSale($request + ['sold_base' => '1']);
        same(true, $simulation['filled'], 'numeric-order proposal fills');
        same('62', $simulation['sale']['realized_profit'], 'simulation and observed sale agree');

        $source = lot('10', ['lot_id' => 'z-source', 'acquisition_quantity' => '2',
            'remaining_quantity' => '2', 'acquisition_cost' => '2', 'remaining_cost' => '2']);
        $split = $calculator->split(['lot' => $source, 'quantity' => '1', 'destination_lot_id' => 'a-transfer', 'destination_scope_id' => 'wallet']);
        same('10', $split['source']['lifo_key'], 'source retains unpadded acquisition key');
        same('10', $split['destination']['lifo_key'], 'transfer retains unpadded acquisition key');
        $rejoined = $calculator->consume(inventory([lot('9'), $split['destination'], $split['source']]) + ['base_debit' => '3']);
        same(['z-source', 'a-transfer', 'lot-9'], array_column($rejoined['matches'], 'lot_id'), 'split fragments retain numeric acquisition precedence');
        same('3', $rejoined['total_basis'], 'cost survives split and final consumption');

        $ambiguous = inventory([lot('9'), lot('order:10')]);
        rejects(fn () => $calculator->consume($ambiguous + ['base_debit' => '0']));
        rejects(fn () => $calculator->orderedLots($ambiguous));
        rejects(fn () => $calculator->orderedLots(inventory([lot('9'), lot('9')])));
        rejects(fn () => $calculator->orderedLots(inventory([lot('9', ['scope_id' => 'foreign'])])));
        rejects(fn () => $calculator->orderedLots(inventory([lot('9', ['remaining_cost' => str_repeat('9', 65)])])));
        same([], $calculator->orderedLots(inventory([])), 'public ordering accepts empty inventory');
        rejects(fn () => $calculator->capacity($ambiguous + terms() + ['reserved_base' => '0', 'competing_spend' => true]));
        rejects(fn () => $calculator->sale(array_replace($saleInput, $ambiguous)));
        rejects(fn () => $calculator->syntheticSale($ambiguous + terms() + ['sold_base' => '1']));
        rejects(fn () => $calculator->consume(inventory([lot('9'), lot('05x')]) + ['base_debit' => '0']));
        $empty = lot('text-empty', ['remaining_quantity' => '0', 'remaining_cost' => '0']);
        rejects(fn () => $calculator->consume(inventory([lot('9'), $empty]) + ['base_debit' => '0']));
        same([], $calculator->consume(inventory([]) + ['base_debit' => '0'])['remaining_lots'], 'empty inventory');
        same($scale, bcscale(), 'ambient BCMath scale unchanged');
    }
} finally {
    bcscale($originalScale);
}
echo "PASS: $assertions numeric-padding assertions at four BCMath scales.\n";
