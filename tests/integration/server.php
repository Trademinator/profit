<?php

declare(strict_types=1);

require $argv[1].'/vendor/autoload.php';
require __DIR__.'/fixtures.php';

use App\Domain\Intelligence\TournamentBalanceComparison;
use App\Domain\Intelligence\TournamentBalanceReplay;
use App\Domain\Intelligence\TournamentProfit;
use Composer\InstalledVersions;

$outputs = [];
foreach ([0, 7, 24, 100] as $scale) {
    bcscale($scale);
    foreach (integrationCases() as $id => $case) {
        $policy = ['status' => 'ready', 'version' => TournamentBalanceComparison::VERSION,
            'profit' => TournamentProfit::identity(), 'base_asset' => 'XRP', 'quote_asset' => 'USD',
            'initial_quote' => '1000', 'minimum_profit' => '0', 'policy' => 'two_order', 'slippage_bps' => '5',
            'rules' => $case['rules'], 'windows' => ['p6' => $case['frames']]];
        $result = TournamentBalanceReplay::run($policy, [[
            'status' => 'evaluated', 'split_sha256' => 'p6', 'balance_actions' => $case['actions'],
        ]]);
        if ($result['status'] !== 'evaluated') {
            throw new RuntimeException('Unavailable Server result: '.$id);
        }
        $outputs[$scale.'/'.$id] = [
            'base' => integrationDecimal($result['base']), 'quote' => integrationDecimal($result['quote']),
            'profit' => integrationDecimal($result['realized_profit']), 'buys' => $result['buys'], 'sells' => $result['sells'],
            'backups' => $result['backup_fills'], 'lots' => integrationLots($result['remaining_lots']),
        ];
    }
}
echo json_encode(['identity' => TournamentProfit::identity(),
    'sources' => integrationSources(InstalledVersions::getInstallPath('trademinator/profit').'/src'),
    'cases' => $outputs], JSON_THROW_ON_ERROR);
