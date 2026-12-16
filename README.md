# trademinator/profit

Pure PHP calculations for Trademinator inventory, acquisition cost and realized
profit. **M3 strict LIFO is the canonical rule**, identified as `strict-lifo-v1`.

Prospective SELL capacity scans newest inventory first and stops at the first
unknown cost, incompatible quote or insufficient profit. Observed sales consume
inventory even at a loss. Transfers preserve original acquisition ratios; final
consumption takes the remaining cost so partial sales cannot lose cost basis.

## Status

P2 implements the shared calculation engine. All 50 P1 numerical examples and 14
rejection examples are exercised by the PHP tests, together with API checks for
validation, provenance, transfers, reservations and simulated fills. P3 adds the
full historical regression comparisons; P4 and P5 integrate Server and Client.

Installing this package does not change an application's ledger or replay paths.
The package has no Laravel, SQLite, CCXT, network, clock, environment configuration
or order-submission dependency. All monetary inputs are decimal strings.

## Usage

Requires PHP 8.3 or later in the PHP 8 series, BCMath and Composer 2.

```php
use Composer\InstalledVersions;
use Trademinator\Profit\Calculator;
use Trademinator\Profit\PackageRevision;

// Resolve provenance in your adapter, once, outside the mathematical core.
$profit = new Calculator(new PackageRevision(
    InstalledVersions::getPrettyVersion('trademinator/profit'),
    InstalledVersions::getReference('trademinator/profit'),
));

$receipt = $profit->acquisition([
    'gross_base' => '100', 'gross_quote_cost' => '33',
    'base_fee' => '1', 'quote_fee' => '0', 'other_fee_quote_cost' => '0',
]);
// acquisition_quantity = "99", acquisition_cost = "33", creates_lot = true
```

Every operation returns the algorithm ID, package version and full commit,
normalized inputs, and its result. The adapter must supply truthful provenance;
missing or abbreviated references are rejected. Never label modified working-tree
code with an unchanged release reference.

See the [PHP API](docs/API.md) for all request fields, complete inventory examples,
fee normalization, returned lots and errors. Capacity is a mathematical result,
not an order authorization. Exchange limits, execution sequencing, reconciled
evidence and fee selection remain with the application.

## Checks

```bash
composer validate --strict
composer install --no-interaction --no-plugins --no-scripts
composer test
python3 tools/verify-examples.py
```

`php tests/run.php` also works from a source checkout without Composer. The Python
checker uses exact rational arithmetic independently of PHP BCMath. Neither check
accesses production data or exchanges. See [validation](docs/VALIDATION-P2.md) for
the tested scope and limitations.

## Contract and compatibility

- [Mathematical specification](docs/SPECIFICATION.md)
- [Compatibility and milestones](docs/COMPATIBILITY.md)
- [Algorithm manifest](spec/strict-lifo-v1.json)
- [P1 acceptance examples](spec/vectors.json) and [schema](spec/vectors.schema.json)
- [Original P1 validation record](docs/VALIDATION.md)

`strict-lifo-v1` is provenance, not a configurable algorithm switch. Existing M4
results and old Server manifests retain their original interpretation.
