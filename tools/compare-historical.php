<?php

declare(strict_types=1);

/** Read-only verification of P0 evidence. --capture prints evidence; it never updates fixtures. */
const CLIENT_REF = 'd14c93888c3d4ccb30e6e69b4b5da3232c8d3f0d';
const SERVER_REF = 'cad5737da76bb7dda71630224aa7c04d9ca64cc4';
const AUDIT_SHA256 = 'b936a2b870b5f469536d03caeac457057d5f2c8268d7f60d939ca12418e5fe0c';

function gitRead(string $directory, array $arguments): string
{
    $process = proc_open(['git', '-C', $directory, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot run git.');
    }
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) {
        throw new RuntimeException('Git verification failed: '.$error);
    }

    return trim($output);
}

function trustedCheckout(string $path, string $reference): string
{
    $path = realpath($path) ?: throw new RuntimeException('Missing historical checkout.');
    if (gitRead($path, ['rev-parse', '--show-toplevel']) !== $path
        || gitRead($path, ['rev-parse', 'HEAD']) !== $reference) {
        throw new RuntimeException('Historical checkout must be at '.$reference);
    }
    // Reject ignored and untracked files as well: the legacy bootstrap autoloads PHP files.
    if (gitRead($path, ['status', '--porcelain', '--untracked-files=all', '--ignored']) !== '') {
        throw new RuntimeException('Historical checkout must be pristine, including ignored files.');
    }

    return $path;
}

function captureHistory(string $client, string $server): array
{
    // Keep the original P0 script byte-for-byte, including its own assertions.
    $argv = [__DIR__.'/../tests/historical/p0-audit.php', $client, $server];
    $argc = 3;
    ob_start();
    try {
        require $argv[0];
        $output = ob_get_contents();
    } finally {
        ob_end_clean();
    }
    $probes = [];
    foreach (explode("\n", trim($output)) as $line) {
        if (preg_match('/^([A-O]) .+?  (\[.*)$/u', $line, $match)) {
            $probes[$match[1]] = json_decode($match[2], true, 512, JSON_THROW_ON_ERROR);
        }
    }
    if (count($probes) !== 15) {
        throw new RuntimeException('P0 did not emit all 15 probes.');
    }
    $grid = [];
    foreach (['base', 'quote', 'get', 'give'] as $mode) {
        $buyMode = Trademinator\Client\M5\Rules::feeAsset(['fee_asset' => $mode], 'buy');
        $sellMode = Trademinator\Client\M5\Rules::feeAsset(['fee_asset' => $mode], 'sell');
        foreach (['0', '0.01', '0.025'] as $rate) {
            foreach ([['10'], ['12', '10'], ['14', '11', '9']] as $prices) {
                $book = inventory();
                $bars = $purchases = [];
                foreach ($prices as $index => $price) {
                    $size = (string) ($index + 3);
                    fillLedger($book, $index, 'BUY', $price, $size, $rate, $buyMode);
                    $bars[] = ['B', $price, $size];
                    $purchases[] = ['price' => $price, 'quantity' => $size];
                }
                $rules = ['fee_side' => $mode, 'fee' => $rate, 'amount_step' => '0.01'];
                $before = replay($bars, $rules);
                foreach (range(9, 15) as $exit) {
                    $price = (string) $exit;
                    $after = replay([...$bars, ['S', $price]], $rules);
                    $grid[] = [
                        'id' => $mode.'/'.$rate.'/'.implode('-', $prices).'/'.$price,
                        'input' => ['fee_mode' => $mode, 'fee_rate' => $rate, 'purchases' => $purchases, 'sell_price' => $price, 'amount_step' => '0.01'],
                        'client_capacity' => capacity($book, $price, $rate, $sellMode),
                        'server_before' => array_intersect_key($before, array_flip(['base', 'quote', 'buys'])),
                        'server_after' => array_intersect_key($after, array_flip(['base', 'quote', 'sells', 'realized_profit'])),
                    ];
                }
            }
        }
    }
    $sources = [];
    foreach (get_included_files() as $file) {
        foreach (['client' => $client, 'server' => $server] as $role => $root) {
            if (str_starts_with($file, $root.'/')) {
                $sources[$role.'/'.substr($file, strlen($root) + 1)] = hash_file('sha256', $file);
            }
        }
    }
    ksort($sources);

    return [
        'schema_version' => 1,
        'kind' => 'synthetic-historical-baseline',
        'sources' => ['client' => CLIENT_REF, 'server' => SERVER_REF, 'audit_sha256' => AUDIT_SHA256, 'loaded_files' => $sources],
        'interpretations' => ['client_m3' => 'P0 original M3', 'client_m4' => 'm4-paper-v1', 'server' => 'P0 original replay; no strict-lifo-v1 label'],
        'grid' => $grid, 'probes' => $probes,
    ];
}

try {
    $capture = ($argv[1] ?? '') === '--capture';
    $arguments = array_slice($argv, $capture ? 2 : 1);
    if (PHP_SAPI !== 'cli' || count($arguments) !== 2 || !extension_loaded('bcmath') || !extension_loaded('pdo_sqlite')) {
        throw new RuntimeException('Usage: php tools/compare-historical.php [--capture] CLIENT SERVER; requires BCMath, PDO SQLite and Git.');
    }
    if (hash_file('sha256', __DIR__.'/../tests/historical/p0-audit.php') !== AUDIT_SHA256) {
        throw new RuntimeException('Original P0 audit checksum mismatch.');
    }
    $client = trustedCheckout($arguments[0], CLIENT_REF);
    $server = trustedCheckout($arguments[1], SERVER_REF);
    $evidence = captureHistory($client, $server);
    if ($capture) {
        echo json_encode($evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    } else {
        $expected = json_decode(file_get_contents(__DIR__.'/../tests/historical/p0-baseline.json'), true, 512, JSON_THROW_ON_ERROR);
        if ($evidence !== $expected) {
            throw new RuntimeException('Historical evidence differs from the frozen fixture. Review the discrepancy; do not overwrite the baseline.');
        }
        echo "PASS: pinned Client/Server reproduce all 252 historical cases and 15 P0 probes, including source checksums.\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    exit(1);
}
