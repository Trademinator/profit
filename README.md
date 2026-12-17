# trademinator/profit

Pure PHP calculations for Trademinator inventory, acquisition cost and realized
profit. **M3 strict LIFO is the canonical rule**, identified as `strict-lifo-v1`.

Prospective SELL capacity scans newest inventory first and stops at the first
unknown cost, incompatible quote or insufficient profit. Observed sales consume
inventory even at a loss. Transfers preserve original acquisition ratios; final
consumption takes the remaining cost so partial sales cannot lose cost basis.

## Status

Version **1.0.0** is the first stable release (P7). P0 through P6 are complete;
Client and Server use the shared `strict-lifo-v1` implementation. The public API
and production arithmetic are unchanged from the validated P3/P6 sources.

The PHP tests cover 50 numerical examples, 14 rejection examples, API acceptance,
252 frozen historical comparisons and 15 P0 probes (11,799 assertions). Separate
exact-rational checkers verify the approved numerical corrections. Integration
parity covers 1,024 Client/Server scenarios and 2,628 exact receipt replays.
See the [release notes and upgrade procedure](CHANGELOG.md).

Installing this package does not change an application's ledger or replay paths.
The package has no Laravel, SQLite, CCXT, network, clock, environment configuration
or order-submission dependency. All monetary inputs are decimal strings.

## Usage

Requires PHP 8.3 or later in the PHP 8 series, BCMath and Composer 2.

```bash
composer require "trademinator/profit:^1.0"
```

The version comes from the immutable Git tag `v1.0.0`; `composer.json` deliberately
does not hardcode a package version. If the package is not available through your
registry, configure this repository explicitly before requiring it:

```bash
composer config repositories.trademinator-profit vcs https://github.com/Trademinator/profit.git
```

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
python3 tools/verify-historical.py
```

`php tests/run.php` and `php tests/historical.php` also work from a source checkout
without Composer. The Python checkers use exact rational arithmetic independently
of PHP BCMath. The historical suite runs offline; optional source replay needs
Git, PDO SQLite and pristine checkouts of the pinned Client/Server revisions.
See [P3 validation and reproduction](docs/VALIDATION-P3.md) for commands, expected
differences and limits. No check accesses production data or exchanges.

For P6, install the locked dependencies in Client (P5 + P6) and Server (P4 + P6),
then run `composer test:integrations -- /path/to/client /path/to/server` from this
checkout. The two applications run in separate PHP processes with their own
autoloaders. Package identity and installed PHP source hashes must match. The
manual **Client and Server profit parity** workflow accepts the application refs.
See [P6 validation](docs/VALIDATION-P6.md) for coverage and historical boundaries.

## Contract and compatibility

- [Mathematical specification](docs/SPECIFICATION.md)
- [Compatibility and milestones](docs/COMPATIBILITY.md)
- [Algorithm manifest](spec/strict-lifo-v1.json)
- [P1 acceptance examples](spec/vectors.json) and [schema](spec/vectors.schema.json)
- [Original P1 validation record](docs/VALIDATION.md)

`strict-lifo-v1` is provenance, not a configurable algorithm switch. Existing M4
results and old Server manifests retain their original interpretation.

The documented public API and `strict-lifo-v1` numerical contract form the 1.x
compatibility promise. Intentional changes to that financial contract require a
new algorithm identity and an explicit migration; `Internal` classes are private.
Semver compatibility does not make two package revisions interchangeable in saved
receipts or frozen application policies. Keep the exact Composer version and
commit with each capture, and never move or replace a published release tag.
