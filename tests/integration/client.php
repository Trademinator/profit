<?php

declare(strict_types=1);

require $argv[1].'/vendor/autoload.php';
require __DIR__.'/fixtures.php';

use Composer\InstalledVersions;
use Trademinator\Client\M1\Database;
use Trademinator\Client\M1\Ledger;
use Trademinator\Client\M3\Accounting;
use Trademinator\Client\M3\Numbers;
use Trademinator\Client\M3\Profit;
use Trademinator\Client\M5\Planner;
use Trademinator\Client\M5\ProfitAccountingPort;
use Trademinator\Client\M5\Rules;

/** Offline bridge to real M3 accounting. No reconciliation or exchange authorization is simulated. */
final class IntegrationAccounting implements ProfitAccountingPort
{
    public function __construct(private Accounting $accounting, private string $account, private string $market) {}
    public function withOwnership(array $market, callable $work): mixed { throw new LogicException('Offline sizing only.'); }
    public function reconcile(array $market, array $exchangeIds, int $afterMs): array { throw new LogicException('Offline sizing only.'); }
    public function invalidate(array $market): void { throw new LogicException('Offline sizing only.'); }
    public function assertCurrent(array $market): void { throw new LogicException('Offline sizing only.'); }
    public function sellCapacity(array $market, string $price, array $rules, string $minimumProfit, string $reservedBase): string
    {
        return $this->sellDecision($market, $price, $rules, $minimumProfit, $reservedBase)['sell_quantity'];
    }
    public function sellDecision(array $market, string $price, array $rules, string $minimumProfit, string $reservedBase): array
    {
        return $this->accounting->profitableSellDecision($this->account, $this->market, $price,
            Rules::sizingFee($rules), Rules::feeAsset($rules, 'sell'), $minimumProfit, $reservedBase);
    }
}

$outputs = $receipts = [];
foreach ([0, 7, 24, 100] as $scale) {
    bcscale($scale);
    foreach (integrationCases() as $id => $case) {
        $db = new Database(':memory:');
        $ledger = new Ledger($db);
        $account = $ledger->createAccount('fixture', 'P6 synthetic', null, ['USD' => '1000']);
        $market = $ledger->registerMarket($account, 'XRP/USD', 'XRP', 'USD');
        $math = new Accounting($db);
        $bridge = new IntegrationAccounting($math, $account, $market);
        $r = $case['rules'];
        $rules = ['fee_asset' => $r['fee_side'], 'highest_fee' => $r['fee'], 'tick_size' => $r['tick_size'],
            'amount_step' => $r['amount_step'], 'minimum_amount' => $r['min_amount'], 'minimum_cost' => $r['min_cost']];
        if (isset($r['max_cost'])) { $rules['maximum_cost'] = $r['max_cost']; }
        $buys = $sells = $backups = 0;
        foreach ($case['frames'] as $index => $bar) {
            $action = $case['actions'][$index];
            if ($action === 'H') { continue; }
            $side = $action === 'B' ? 'buy' : 'sell';
            // Fixtures choose improving campaigns; only candle execution is simulated here.
            $raw = bcmul($bar['open'], $side === 'buy' ? '1.0005' : '0.9995', 48);
            $candidates = ['main' => $raw];
            if ($bar['delta'] !== '0') { $candidates['backup'] = bcadd($raw, $bar['delta'], 48); }
            foreach ($candidates as $role => $rawPrice) {
                if ($side === 'sell') {
                    $receipts[] = $bridge->sellDecision([], Rules::price($rules, $side, integrationDecimal($rawPrice)), $rules, '0', '0');
                }
                $plan = Planner::make(['symbol' => 'XRP/USD'], $rules,
                    ['price' => integrationDecimal($rawPrice), 'risk_factor' => '0.25', 'quote_markets' => 1,
                        'liquidity_cap' => $bar['buy_limit'], 'minimum_profit' => '0'],
                    $side, $role, $bar['at'] + 60000, $ledger->expectedBalances($account), $bridge);
                if ($plan === null) { continue; }
                foreach (['profit_reservation'] as $field) {
                    if ($plan[$field] !== null) { $receipts[] = $plan[$field]; }
                }
                $quantity = $plan['quantity'];
                $price = $plan['price'];
                $cost = Numbers::decimal(bcmul($quantity, $price, 24));
                $feeAsset = Rules::feeAsset($rules, $side);
                $fees = [['currency' => $feeAsset === 'base' ? 'XRP' : 'USD',
                    'cost' => Numbers::decimal(bcmul($feeAsset === 'base' ? $quantity : $cost, $r['fee'], 24))]];
                $key = $index.'-'.$role;
                $ledger->recordOrder(['account_id' => $account, 'market_id' => $market, 'exchange_order_id' => $key,
                    'side' => strtoupper($side), 'order_type' => 'LIMIT', 'status' => 'filled',
                    'quantity' => $quantity, 'filled_quantity' => $quantity, 'price' => $price, 'cost_amount' => $cost,
                    'occurred_at' => Numbers::iso($bar['at']), 'metadata' => ['m3' => ['fees' => $fees, 'fills' => [[
                        'id' => $key, 'timestamp' => $bar['at'], 'amount' => $quantity, 'price' => $price,
                        'cost' => $cost, 'fees' => $fees,
                    ]]]]]);
                $math->rebuild($account);
                if ($side === 'buy') { $buys++; } else { $sells++; }
                if ($role === 'backup') { $backups++; }
            }
        }
        $profit = '0';
        foreach ($math->rows('SELECT metadata_json FROM orders WHERE account_id=?', [$account]) as $row) {
            foreach (Numbers::decode($row['metadata_json'])['m3']['profit_accounting'] ?? [] as $receipt) {
                $receipts[] = $receipt;
                if ($receipt['operation'] === 'sale') { $profit = Numbers::add($profit, $receipt['realized_profit']); }
            }
        }
        $wallet = $ledger->expectedBalances($account);
        $lots = Profit::inventory($ledger->marketLots($market), $account, 'XRP', 'USD')['lots'];
        $outputs[$scale.'/'.$id] = ['base' => $wallet['XRP'] ?? '0', 'quote' => $wallet['USD'],
            'profit' => $profit, 'buys' => $buys, 'sells' => $sells, 'backups' => $backups, 'lots' => integrationLots($lots)];
    }
}
echo json_encode(['identity' => Profit::identity(),
    'sources' => integrationSources(InstalledVersions::getInstallPath('trademinator/profit').'/src'),
    'cases' => $outputs, 'receipts' => $receipts], JSON_THROW_ON_ERROR);
