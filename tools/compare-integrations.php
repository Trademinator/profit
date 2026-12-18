<?php

declare(strict_types=1);

require __DIR__.'/../tests/bootstrap.php';
require __DIR__.'/../tests/integration/fixtures.php';

use Trademinator\Profit\Calculator;
use Trademinator\Profit\Algorithm;
use Trademinator\Profit\PackageRevision;

/** Separate processes preserve each application's own Composer installation and provenance. */
function integrationWorker(string $role, string $checkout): array
{
    $checkout = realpath($checkout) ?: throw new RuntimeException('Missing '.$role.' checkout.');
    if (!is_file($checkout.'/vendor/autoload.php')) {
        throw new RuntimeException('Install locked Composer dependencies in '.$checkout);
    }
    $command = [PHP_BINARY];
    if (php_ini_loaded_file() !== false) { array_push($command, '-c', php_ini_loaded_file()); }
    array_push($command, '-d', 'display_errors=stderr', __DIR__.'/../tests/integration/'.$role.'.php', $checkout);
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) { throw new RuntimeException('Cannot start '.$role.' worker.'); }
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) { throw new RuntimeException($role.' parity worker failed: '.$error); }

    return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
}

function integrationEqual(mixed $expected, mixed $actual, string $label): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($label."\nExpected: ".json_encode($expected)."\nActual: ".json_encode($actual));
    }
}

try {
    if (PHP_SAPI !== 'cli' || $argc !== 3 || !extension_loaded('bcmath') || !extension_loaded('pdo_sqlite')) {
        throw new RuntimeException('Usage: php tools/compare-integrations.php CLIENT SERVER; requires BCMath and PDO SQLite.');
    }
    $client = integrationWorker('client', $argv[1]);
    $server = integrationWorker('server', $argv[2]);
    integrationEqual($client['identity'], $server['identity'], 'Client/Server package identity mismatch');
    integrationEqual(Algorithm::ID, $client['identity']['algorithm'], 'Unexpected algorithm');
    $sources = integrationSources(dirname(__DIR__).'/src');
    foreach (['client' => $client, 'server' => $server] as $role => $output) {
        integrationEqual($sources, $output['sources'], $role.' installed calculator differs from this package source');
    }
    $keys = [];
    foreach ([0, 7, 24, 100] as $scale) {
        foreach (array_keys(integrationCases()) as $id) { $keys[] = $scale.'/'.$id; }
    }
    integrationEqual($keys, array_keys($client['cases']), 'Missing Client cases');
    integrationEqual($keys, array_keys($server['cases']), 'Missing Server cases');
    foreach ($keys as $id) {
        integrationEqual($server['cases'][$id], $client['cases'][$id], 'Application parity: '.$id);
    }
    $baseline = json_decode(file_get_contents(__DIR__.'/../tests/historical/p0-baseline.json'), true, 512, JSON_THROW_ON_ERROR);
    foreach ([0, 7, 24, 100] as $scale) {
        foreach (array_keys(integrationCases()) as $id) {
            integrationEqual($client['cases']['0/'.$id], $client['cases'][$scale.'/'.$id], 'Ambient scale independence: '.$id);
        }
        foreach ($baseline['grid'] as $case) {
            foreach (['base', 'quote', 'sells'] as $field) {
                $value = $case['server_after'][$field];
                integrationEqual(is_string($value) ? integrationDecimal($value) : $value,
                    $client['cases'][$scale.'/'.$case['id']][$field], 'Frozen wallet outcome: '.$case['id'].' '.$field);
            }
        }
        $sold = 0;
        foreach ($client['cases'] as $id => $result) {
            if (str_starts_with($id, $scale.'/') && !str_contains($id, 'p0-') && !str_contains($id, 'main-and-backup')) {
                $sold += $result['sells'];
            }
        }
        integrationEqual(192, $sold, 'Grid must include 192 SELLs and 60 blocked proposals');
        foreach (['p0-final-cost-a', 'p0-final-cost-b', 'main-and-backup'] as $id) {
            $result = $client['cases'][$scale.'/'.$id];
            integrationEqual('1.459455', $result['profit'], 'P0 final basis conservation: '.$id);
            integrationEqual([], $result['lots'], 'Closed position: '.$id);
        }
        integrationEqual('0.757575757575757575757576',
            $client['cases'][$scale.'/p0-partial-cost']['lots'][0]['remaining_cost'], 'Partial basis remainder');
    }
    $revision = $client['identity']['package'];
    $calculator = new Calculator(new PackageRevision($revision['version'], $revision['reference']));
    $methods = ['capacity' => 'capacity', 'reservation' => 'reservation', 'sale' => 'sale', 'consume' => 'consume'];
    foreach ($client['receipts'] as $index => $receipt) {
        $method = $methods[$receipt['operation']] ?? throw new RuntimeException('Unknown receipt operation.');
        integrationEqual($receipt, $calculator->$method($receipt['inputs']), 'Package replay of Client receipt '.$index);
    }
    echo 'PASS: '.count($keys).' Client/Server scenarios ('.count(integrationCases()).' at four BCMath scales); '.count($client['receipts'])." package receipt replays.\n";
    echo 'Package: '.$revision['version'].' '.$revision['reference']."; installed PHP sources match.\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage()."\n");
    exit(1);
}
