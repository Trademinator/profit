<?php

declare(strict_types=1);

/** Synthetic inputs only. The frozen P0 outputs are not current expected results. */
function integrationCases(): array
{
    $baseline = json_decode(file_get_contents(__DIR__.'/../historical/p0-baseline.json'), true, 512, JSON_THROW_ON_ERROR);
    $cases = [];
    foreach ($baseline['grid'] as $case) {
        $input = $case['input'];
        $steps = [];
        foreach ($input['purchases'] as $buy) {
            $steps[] = ['action' => 'B', 'price' => $buy['price'], 'limit' => $buy['quantity']];
        }
        $steps[] = ['action' => 'S', 'price' => $input['sell_price']];
        $cases[$case['id']] = integrationCase($steps, $input['fee_mode'], $input['fee_rate']);
    }
    foreach (['a' => 'BSHHS', 'b' => 'BHSSH'] as $name => $actions) {
        $steps = [];
        foreach (['1', '1.35', '1.51', '1.53', '2.01'] as $i => $price) {
            $steps[] = ['action' => $actions[$i], 'price' => $price];
        }
        $cases['p0-final-cost-'.$name] = integrationCase($steps, 'get', '0.01', ['tick_size' => '0.01', 'max_cost' => '3']);
    }
    $cases['p0-partial-cost'] = integrationCase([
        ['action' => 'B', 'price' => '1'], ['action' => 'S', 'price' => '1.35'],
    ], 'get', '0.01', ['tick_size' => '0.01', 'max_cost' => '3']);
    $cases['main-and-backup'] = integrationCase([
        ['action' => 'B', 'price' => '1'], ['action' => 'S', 'price' => '1.35', 'delta' => '0.66', 'high' => '2.01'],
    ], 'get', '0.01', ['tick_size' => '0.01', 'max_cost' => '3']);

    return $cases;
}

function integrationCase(array $steps, string $mode, string $fee, array $rules = []): array
{
    $frames = [];
    foreach ($steps as $i => $step) {
        $frames[] = ['at' => 1700000000000 + 60000 * $i, 'open' => $step['price'], 'close' => $step['price'],
            'low' => $step['price'], 'high' => $step['high'] ?? $step['price'], 'volume' => '10000',
            'buy_limit' => $step['limit'] ?? '1000', 'delta' => $step['delta'] ?? '0'];
    }

    return ['frames' => $frames, 'actions' => implode('', array_column($steps, 'action')),
        'rules' => $rules + ['fee' => $fee, 'fee_side' => $mode, 'tick_size' => '1', 'amount_step' => '0.01',
            'min_amount' => '0.01', 'min_cost' => '0.01', 'min_price' => '0', 'risk_factor' => '0.25']];
}

function integrationDecimal(string $value): string
{
    return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
}

/** Compare economic fields; application-local IDs deliberately differ. */
function integrationLots(array $lots): array
{
    usort($lots, static fn (array $a, array $b): int => strcmp($b['acquired_at'], $a['acquired_at']));

    return array_map(static fn (array $lot): array => array_intersect_key($lot, array_flip([
        'acquired_at', 'acquisition_quantity', 'acquisition_cost', 'remaining_quantity', 'remaining_cost',
    ])), $lots);
}

function integrationSources(string $directory): array
{
    $hashes = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $hashes[substr($file->getPathname(), strlen($directory) + 1)] = hash_file('sha256', $file->getPathname());
        }
    }
    ksort($hashes);

    return $hashes;
}
