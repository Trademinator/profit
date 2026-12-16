<?php

declare(strict_types=1);

/**
 * Trademinator Profit • P0 audit, 2026-12-16
 * php trademinator-profit-P0.php /path/to/client /path/to/server
 *
 * Client d14c93888c3d4ccb30e6e69b4b5da3232c8d3f0d, Server cad5737da76bb7dda71630224aa7c04d9ca64cc4.
 * Only load trusted checkouts. No .env, real wallets, network, Laravel boot or Composer install.
 * These checks record observed differences as well as agreement. They do not define a new policy.
 */

use App\Domain\Intelligence\TournamentBalanceReplay;
use Trademinator\Client\M1\{Database, Ledger};
use Trademinator\Client\M3\Accounting;
use Trademinator\Client\M4\{Decimal, Engine, Settings};
use Trademinator\Client\M5\Rules;

if (PHP_SAPI !== 'cli' || $argc !== 3 || !extension_loaded('bcmath') || !extension_loaded('pdo_sqlite')) {
    fwrite(STDERR, "Requires CLI PHP with bcmath and pdo_sqlite, then Client and Server directories.\n");
    exit(2);
}
require_once $argv[1].'/m1/bootstrap.php';
require_once $argv[2].'/app/Domain/Intelligence/TournamentBalanceComparison.php';
require_once $argv[2].'/app/Domain/Intelligence/TournamentBalanceReplay.php';

function checkResult(string $scenario, array $actual, array $expected, bool $print = true): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($scenario.' failed '.json_encode(compact('actual', 'expected'), JSON_THROW_ON_ERROR));
    }
    if ($print) {
        echo $scenario.'  '.json_encode($actual, JSON_THROW_ON_ERROR).PHP_EOL;
    }
}

function clean(string $amount): string
{
    return str_contains($amount, '.') ? rtrim(rtrim($amount, '0'), '.') : $amount;
}

/** Each bar carries [action, open, optional buy limit]. Limit prices include the normal replay slippage. */
function replay(array $bars, array $overrides = []): array
{
    $frames = [];
    $actions = '';
    foreach ($bars as $i => $bar) {
        [$action, $open] = $bar;
        $actions .= $action;
        $frames[] = ['at' => 100 + $i, 'open' => $open, 'low' => $open, 'high' => $open, 'close' => $open,
            'buy_limit' => $bar[2] ?? '1000', 'volume' => '10000', 'delta' => '0'];
    }
    $rules = $overrides + ['fee' => '0', 'fee_side' => 'quote', 'tick_size' => '1', 'amount_step' => '1',
        'min_amount' => '0.01', 'min_cost' => '0.01', 'min_price' => '0', 'risk_factor' => '0.25'];
    $result = TournamentBalanceReplay::run(['status' => 'ready', 'rules' => $rules, 'windows' => ['audit' => $frames]],
        [['split_sha256' => 'audit', 'status' => 'evaluated', 'balance_actions' => $actions]]);
    if ($result['status'] !== 'evaluated') {
        throw new RuntimeException('Unexpected unavailable replay');
    }
    return $result;
}

function inventory(array $seeds = []): array
{
    $db = new Database(':memory:');
    $ledger = new Ledger($db);
    $opening = '0';
    foreach ($seeds as $seed) {
        $opening = bcadd($opening, $seed['quantity'], 24);
    }
    $balances = ['USD' => '1000'] + ($seeds ? ['XRP' => $opening] : []);
    $account = $ledger->createAccount('bitso', 'P0 synthetic', null, $balances);
    $market = $ledger->registerMarket($account, 'XRP/USD', 'XRP', 'USD', options: ['opening_lots' => $seeds]);
    $math = new Accounting($db);
    return compact('ledger', 'account', 'market', 'math');
}

function capacity(array $book, string $price, string $rate = '0', string $asset = 'quote',
    string $profit = '0', string $reserved = '0'): string
{
    return $book['math']->profitableSellCapacity($book['account'], $book['market'], $price, $rate, $asset, $profit, $reserved);
}

/** Feed the Client ledger amounts from one synthetic fill, including explicit fee evidence. */
function fillLedger(array $book, int $index, string $side, string $price, string $size, string $fee, string $asset): void
{
    $cost = bcmul($size, $price, 24);
    $currency = $asset === 'base' ? 'XRP' : 'USD';
    $charge = bcmul($asset === 'base' ? $size : $cost, $fee, 24);
    $fees = [['currency' => $currency, 'cost' => $charge]];
    $book['ledger']->recordOrder(['account_id' => $book['account'], 'market_id' => $book['market'],
        'exchange_order_id' => 'order-'.$index, 'price' => $price, 'side' => $side, 'quantity' => $size,
        'filled_quantity' => $size, 'cost_amount' => $cost, 'fee_amount' => $charge, 'fee_currency' => $currency,
        'occurred_at' => gmdate('c', 1600000000 + $index), 'metadata' => ['m3' => ['fees' => $fees, 'fills' => [[
            'id' => 'fill-'.$index, 'timestamp' => (1600000000 + $index) * 1000, 'amount' => $size,
            'cost' => $cost, 'price' => $price, 'fees' => $fees,
        ]]]]]);
}

/**
 * Whole tick prices keep simulated limits equal to the requested prices.
 * Compare actual Server wallet changes against the Client's step-rounded SELL preview.
 * Bound the data so risk, price improvement, depth, minima and maxima never restrict the preview.
 */
function commonDomain(): void
{
    $count = $accepted = 0;
    foreach (['base', 'quote', 'get', 'give'] as $mode) {
        $buyAsset = Rules::feeAsset(['fee_asset' => $mode], 'buy');
        $sellAsset = Rules::feeAsset(['fee_asset' => $mode], 'sell');
        foreach (['0', '0.01', '0.025'] as $rate) {
            $rules = ['fee_side' => $mode, 'fee' => $rate, 'amount_step' => '0.01'];
            foreach ([['10'], ['12','10'], ['14','11','9']] as $prices) {
                $book = inventory();
                $orders = [];
                foreach ($prices as $index => $price) {
                    $size = (string) ($index + 3);
                    $orders[] = ['B', $price, $size];
                    fillLedger($book, $index, 'BUY', $price, $size, $rate, $buyAsset);
                }
                $book['math']->rebuild($book['account']);
                $before = replay($orders, $rules);
                $available = '0';
                foreach ($book['ledger']->marketLots($book['market']) as $lot) {
                    $available = bcadd($available, $lot['quantity'], 24);
                }
                checkResult('BUY inventory', [$before['buys'], $before['base']], [count($prices), $available], false);
                foreach (range(9, 15) as $exit) {
                    $price = (string) $exit;
                    $sell = Decimal::step(capacity($book, $price, $rate, $sellAsset), '0.01');
                    $after = replay([...$orders, ['S', $price]], $rules);
                    $gross = bcmul($price, $sell, 24);
                    $debit = $sellAsset === 'base' ? bcadd($sell, bcmul($sell, $rate, 24), 24) : $sell;
                    $credit = $sellAsset === 'quote' ? bcsub($gross, bcmul($gross, $rate, 24), 24) : $gross;
                    $trade = bccomp($sell, '0', 24) > 0 ? 1 : 0;
                    checkResult("Grid $mode f=$rate buys=".implode(',', $prices)." sell=$price",
                        [$after['sells'], clean($after['base']), clean($after['quote'])],
                        [$trade, clean(bcsub($available, $debit, 24)), clean(bcadd($before['quote'], $credit, 24))], false);
                    ++$count;
                    $accepted += $trade;
                }
            }
        }
    }
    echo "Matched SELL outcomes: $count total, $accepted sold, ".($count - $accepted)." blocked.\n";
}

function paper(array $market, array $lots = []): Engine
{
    $balances = ['USD' => '1000', 'XRP' => '0'];
    foreach ($lots as &$lot) {
        $lot['symbol'] = 'XRP/USD';
        $balances['XRP'] = bcadd($balances['XRP'], $lot['quantity'], 24);
    }
    unset($lot);
    return new Engine(Settings::validate(['account' => 'audit', 'source_exchange' => 'bitso',
        'execution_exchange' => 'bitso', 'reporting_currency' => 'USD', 'balances' => $balances,
        'markets' => ['XRP/USD' => $market + ['tick_size' => '1', 'amount_step' => '1', 'minimum_amount' => '1',
            'minimum_cost' => '0', 'taker_fee' => '0', 'maker_fee' => '0']],
        'policy' => 'main_only', 'opening_lots' => $lots, 'submission_delay_ms' => 0, 'cancellation_delay_ms' => 0]));
}

function paperTrade(Engine $engine, string $side, string $price, string $size): ?array
{
    $time = $engine->state['time_ms'] + 1;
    $count = count($engine->state['fills']);
    $tick = $engine->config['markets']['XRP/USD']['tick_size'];
    $base = ['symbol' => 'XRP/USD', 'time_ms' => $time];
    $engine->apply($base + ['type' => 'book',
        'bids' => [[$side === 'buy' ? bcsub($price, $tick, 24) : $price, $size]],
        'asks' => [[$side === 'sell' ? bcadd($price, $tick, 24) : $price, $size]]]);
    $engine->apply($base + ['type' => 'evaluate', 'action' => $side, 'q3bar' => $size]);
    return $engine->state['fills'][$count] ?? null;
}

commonDomain();

$old = ['id' => 'old', 'acquired_at' => '2020-01-01T00:00:00Z', 'quantity' => '5', 'unit_cost' => '1'];
$new = ['id' => 'new', 'acquired_at' => '2021-01-01T00:00:00Z', 'quantity' => '3', 'unit_cost' => '3'];
$book = inventory([$old, $new]);
$prefix = [['B','1','6'], ['S','6'], ['B','3','3']];
$cap = ['max_cost' => '9'];
$start = replay($prefix, $cap);
checkResult('Setup after first SELL', [clean($start['base']), clean($start['realized_profit']), $start['sells']], ['8','5',1]);
$blocked = replay([...$prefix, ['S','2']], $cap);
$m4 = paperTrade(paper([], [$old, $new]), 'sell', '2', '8');
checkResult('A • Newest blocks older (M3 capacity, additional Server sales, M4 sold)',
    [capacity($book, '2'), $blocked['sells'] - $start['sells'], clean($m4['quantity'])], ['0',0,'5']);

$limited = replay([...$prefix, ['S','4']], $cap);
$m4 = paperTrade(paper(['maximum_cost' => '9'], [$old, $new]), 'sell', '4', '8');
fillLedger($book, 40000000, 'SELL', '4', '2', '0', 'quote');
$book['math']->rebuild($book['account']);
$matches = $book['math']->rows('SELECT buy_lot_key,quantity FROM buys_vs_sells');
checkResult('B • Partial sale (M3 match, amount, Server gain, M4 gain)',
    [$matches[0]['buy_lot_key'], $matches[0]['quantity'], clean(bcsub($limited['realized_profit'], $start['realized_profit'], 24)),
        clean($m4['realized_profit'])], ['baseline:new','2','2','6']);

$book = inventory([$old, $new]);
checkResult('C • M3 reservations (0, 3, 9)', array_map(fn ($r) => capacity($book,'4','0.02','quote','0',$r), ['0','3','9']), ['8','5','0']);
checkResult('D • M3 fee bounds (quote, base, either)', array_map(fn ($side) => capacity($book,'3.08','0.02',$side),
    ['quote','base','either']), ['8','7.843137254901960784313725','0']);
checkResult('E • Unknown newer basis', [capacity(inventory([$old, array_replace($new, ['unit_cost' => null])]), '4')], ['0']);
$book['ledger']->registerMarket($book['account'], 'XRP/CAD', 'XRP', 'CAD',
    options: ['opening_lots' => [array_replace($new, ['id' => 'cad', 'acquired_at' => '2022-01-01T00:00:00Z'])]]);
checkResult('F • Newer lot in another quote', [capacity($book, '4')], ['0']);
$book = inventory([$old]);
$other = $book['ledger']->registerMarket($book['account'], 'XRP/CAD', 'XRP', 'CAD');
$before = capacity($book, '4');
$book['ledger']->recordOrder(['account_id' => $book['account'], 'market_id' => $other, 'exchange_order_id' => 'pending',
    'side' => 'SELL', 'price' => '4', 'quantity' => '1']);
checkResult('G • Other-market spend (before, after)', [$before, capacity($book, '4')], ['5','0']);

$book = inventory();
fillLedger($book, 0, 'BUY', '99', '1', '0.01', 'quote');
$even = replay([['B','99','1'], ['S','101']], ['fee' => '0.01']);
checkResult('H • Exact break-even after quote fees', [capacity($book,'101','0.01'), $even['sells']], ['0',0]);
$book = inventory();
fillLedger($book, 0, 'BUY', '100', '1', '0', 'quote');
$small = replay([['B','100','1'], ['S','101']]);
checkResult('I • SELL at 101 after 100 (M3 zero, M3 1%, Server sales)',
    [capacity($book,'101'), capacity($book,'101','0','quote','0.01'), $small['sells']], ['1','0',1]);

$fee = ['fee_side' => 'get', 'fee' => '0.01'];
$partial = replay([['B','10','25'], ['S','11']], $fee);
$engine = paper(['taker_fee' => '0.01', 'fee_asset' => 'get']);
paperTrade($engine, 'buy', '10', '25');
$m4 = paperTrade($engine, 'sell', '11', '24');
checkResult('J • GET fee (Server remainder, M4 remainder, Server gain, M4 gain)',
    [clean($partial['base']), clean($engine->state['balances']['XRP']), $partial['realized_profit'], $m4['realized_profit']],
    ['0.75','0.75','18.935757575757575757575758','18.935757575757575757575760']);

$book = inventory();
fillLedger($book, 0, 'BUY', '0.33', '100', '0.01', 'base');
$engine = paper(['tick_size' => '0.0001', 'taker_fee' => '0.01', 'fee_asset' => 'base', 'minimum_profit' => '0.02']);
paperTrade($engine, 'buy', '0.33', '100');
$m4 = paperTrade($engine, 'sell', '0.3434', '1');
checkResult('K • Exact 2% boundary (M3 capacity, M4 filled)',
    [capacity($book,'0.3434','0.01','base','0.02'), clean($m4['quantity'])], ['0','1']);

$closed = replay([['B','1','3'], ['S','2'], ['S','2.1'], ['S','3']],
    $fee + ['tick_size' => '0.01', 'amount_step' => '0.01', 'max_cost' => '3']);
checkResult('L • Fully sold (sales, base, Server realized minus cash change)',
    [$closed['sells'], clean($closed['base']), bcsub($closed['realized_profit'], $closed['cash_change'], 24)],
    [3,'0','0.000000000000000000000001']);

// Two eligible candidates trade the same bars and pay the same fees. Only the exit timing differs.
require_once $argv[2].'/app/Domain/Intelligence/FairTournamentRanking.php';
$limits = $fee + ['tick_size' => '0.01', 'amount_step' => '0.01', 'max_cost' => '3'];
$traces = [];
foreach (['split' => 'BSHHS', 'exact' => 'BHSSH'] as $key => $codes) {
    $bars = [];
    foreach (['1', '1.35', '1.51', '1.53', '2.01'] as $i => $open) {
        $bars[] = [$codes[$i], $open, '3'];
    }
    $traces[$key] = replay($bars, $limits);
}
$candidates = array_map(static fn (array $result) => [
    'validation' => ['validation_eligible' => true], 'holdout' => ['balance' => $result],
], $traces);
$ranking = App\Domain\Intelligence\FairTournamentRanking::dailyProfit($candidates, true);
foreach ($traces as $result) {
    checkResult('M • Wallet', [$result['buys'], $result['sells'], clean($result['base']), clean($result['cash_change'])],
        [1, 2, '0', '1.459455'], false);
}
checkResult('M • Same cash and zero base (gains, leader, tied candidates)',
    [$traces['split']['realized_profit'], $traces['exact']['realized_profit'], $ranking['profit_leader'], $ranking['balance_tie']],
    ['1.459455000000000000000001', '1.459455000000000000000000', 'split', []]);

// No FX and no transfer fee. Repeat the exact K boundary on the same quantity in a second synthetic account.
$ledger = $book['ledger'];
$src = $ledger->marketLots($book['market'])[0];
$beforeTransfer = capacity($book, '0.34', '0.02', 'base');
$dest = $ledger->createAccount('bitso', 'P0 destination');
$destMarket = $ledger->registerMarket($dest, 'XRP/USD', 'XRP', 'USD');
$operation = ['amount' => '99', 'currency' => 'XRP', 'metadata' => ['m3' => ['fees' => []]]];
$withdraw = $ledger->recordOperation($operation + [
    'market_id' => $book['market'], 'account_id' => $book['account'], 'kind' => 'withdrawal',
    'exchange_operation_id' => 'out', 'occurred_at' => '2021-01-01T00:00:00Z',
]);
$deposit = $ledger->recordOperation($operation + [
    'market_id' => $destMarket, 'account_id' => $dest, 'kind' => 'deposit',
    'exchange_operation_id' => 'in', 'occurred_at' => '2021-01-02T00:00:00Z',
]);
(new Trademinator\Client\M3\Transfers($ledger->database(), []))->link($withdraw, $deposit, true);
$dst = $ledger->marketLots($destMarket)[0];
$destCapacity = $book['math']->profitableSellCapacity($dest, $destMarket, '0.3434', '0.01', 'base', '0.02');
checkResult('N • Same-quote transfer (original basis, transferred basis, new M3 capacity)',
    [$src['acquisition_cost'], $dst['acquisition_cost'], $destCapacity],
    ['33','32.999999999999999999999967','98.019801980198019801980198']);

// Zero minimum profit. At a conservative 2% base fee, 0.34 * 99 equals 33 * 1.02 exactly.
$afterTransfer = $book['math']->profitableSellCapacity($dest, $destMarket, '0.34', '0.02', 'base', '0');
checkResult('O • Exact break-even at zero minimum (M3 capacity before and after transfer)',
    [$beforeTransfer, $afterTransfer], ['0','97.058823529411764705882352']);
