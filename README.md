# trademinator/profit

P1 establishes the Composer package and mathematical contract for shared
Trademinator profit calculations. **M3 strict LIFO is the canonical rule.**

The newest available lot is considered first. An unknown cost, a different quote
currency, or failure to earn strictly more than the required net profit stops
eligibility. An older profitable lot cannot bypass that blocker.

## Status

P1 is a package scaffold and specification. `src/Algorithm.php` exposes the contract
identity. There is no executable profit calculator yet. P2 implements the shared
PHP algorithms; P3 adds the full automated regression suite. The numerical
examples here are acceptance data, not evidence that a P2 implementation passes.

No Client or Server application dependency, ledger, replay manifest, or historical
result is changed by installing this scaffold. This archive is not a tagged
release or a Packagist publication.

## Read the contract

- [Mathematical specification](docs/SPECIFICATION.md): inputs, LIFO, fees,
  reservations, cost conservation, transfers, profit and error behaviour.
- [Compatibility and milestones](docs/COMPATIBILITY.md): precise P0 differences,
  historical preservation and the remaining milestones.
- [Contract manifest](spec/strict-lifo-v1.json): algorithm identity and policies.
- [Acceptance examples](spec/vectors.json): normalized, machine-readable inputs
  and expected results for P2 and P3.
- [Example schema](spec/vectors.schema.json): structure and decimal representation.
- [Validation record](docs/VALIDATION.md): checks run and their scope.

## Local package checks

Requires PHP 8.3 or later in the PHP 8 series, BCMath and Composer 2.
From this package directory:

```bash
composer validate --strict
composer install --no-interaction --no-plugins --no-scripts
php -l src/Algorithm.php
php -r 'require "vendor/autoload.php"; echo Trademinator\Profit\Algorithm::ID, PHP_EOL;'
```

These commands check packaging, syntax and autoloading. They do not exercise a
calculator. PHP types and callable calculation methods will be introduced in P2
against the data and behaviour specified here.

To reproduce the arithmetic check of the acceptance examples, using only Python
3's standard library:

```bash
python3 tools/verify-examples.py
```

This independent rational-arithmetic checker verifies the 50 examples, 14 rejection
cases, and repeated partial-transfer invariants. It is development tooling, not a
runtime PHP implementation or the P3 cross-application regression suite.

The package has no Laravel, SQLite, CCXT, wallet, network, clock, configuration or
order-submission dependency. Monetary calculations must use decimal strings with
explicit precision. Exchange evidence, FX evidence, order limits, trading
authorization and tournament ranking remain application responsibilities.

The algorithm ID is provenance, not a user-selectable algorithm switch. Future
application integrations record it alongside the exact package revision.
