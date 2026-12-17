# Changelog

## 1.0.0 — 2026-12-16

First stable release of `trademinator/profit`, completing P7. This release
packages the validated P0–P6 implementation without changing its public API,
algorithm ID (`strict-lifo-v1`) or production PHP arithmetic.

### Stable contract

- Pure PHP decimal-string calculations for acquisitions, strict LIFO capacity,
  observed consumption and sales, transfer splits, reservations, fee aliases and
  synthetic sales. Requires PHP 8.3–8.x and BCMath; no runtime package dependency.
- Newest inventory first, stopping at unknown cost, incompatible quote or an
  insufficiently profitable lot. Exact break-even blocks a proposed sale;
  observed sales still record losses.
- Original acquisition ratios survive transfers. Final consumption takes the
  remaining cost, preventing partial sales from losing basis or creating a false
  tournament winner.
- Every receipt includes normalized inputs, results, algorithm identity and the
  Composer package version/full Git revision supplied by the adapter.
- Client and Server adapters share the package. Frozen Client M4 and legacy
  Server replay contracts retain their historical behavior.

### Validation

The package suite contains 11,799 assertions, 252 historical comparisons and 15
P0 probes. Independent Python rational oracles cover numerical and historical
fixtures. The integration verifier covers 1,024 Client/Server scenarios at four
ambient BCMath scales and 2,628 exact package receipt replays. See
[P3](docs/VALIDATION-P3.md) and [P6](docs/VALIDATION-P6.md) for coverage and limits.

These tests use synthetic data; they do not establish live exchange execution
parity. The release does not authorize trading or recalculate production data.

### Upgrade from dev-main

Use the same stable version and commit in both applications and every Server
worker. In a development checkout of each application, update only this package:

```bash
composer require "trademinator/profit:^1.0" --no-update
composer update trademinator/profit --minimal-changes --no-interaction --no-scripts
composer validate --strict
composer show trademinator/profit
```

The manifest allows compatible stable 1.x releases; the lockfile pins the exact
version and commit. Always deploy matching locks, including after a later 1.x
update. This avoids Composer strict-validation warnings for exact 1.x constraints.

Commit both `composer.json` and `composer.lock` after running the application
tests and `php tools/compare-integrations.php /path/to/client /path/to/server`
from this package checkout. Deployment uses `composer install` from those locks,
not an unrestricted dependency update.

Although the arithmetic is unchanged, the stable Composer version and release
commit are new provenance. Existing identity guards deliberately reject captures
or frozen shared-engine policies made with another package identity. Finish old
comparisons with their matching installation, or start fresh comparisons after
all workers have been upgraded. Keep archived captures and their original locks;
do not relabel them as 1.0.0 or weaken the guards to make them load.

There is no database migration in P7. Restart Server workers through the normal
deployment process. An existing Client process can continue until its planned
restart; avoid running old and new processes against the same live data directory.
Rollback uses the matching source/dependency locks and data backup together.

### Release identity

`v1.0.0` is the immutable Git release tag. Composer derives its package version
from the tag, and the existing adapters read the exact installed reference.
The release tag must never be force-updated. A later fix receives a new version.
