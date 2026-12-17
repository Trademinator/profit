# P6 active implementation cleanup and integration parity

16 December 2026. P6 is delivered as three repository patches. Apply the Client
patch after P5, the Server patch after P4, and the package patch after P3.
The shared `strict-lifo-v1` algorithm and public API are unchanged. P7 release
publication remains separate.

## Active calculation ownership

| Calculation | Authoritative implementation | Application responsibility retained |
| --- | --- | --- |
| Acquisition quantity and total basis | Package `acquisition()` | Normalize original fill and fee evidence; preserve unknown valuations |
| Profitable LIFO prefix | Package `capacity()` | Client account scope, competing spend, reconciliation; Server frozen policy |
| Matched and remaining basis | Package `consume()` / `sale()` | Chronological funding gate and durable Client allocations |
| Transfer fragments | Package `split()` | Trace original fills, preserve lineage and evidenced historical FX |
| SELL reservation | Package `reservation()` | Client funding, venue limits and Main/Backup scheduling |
| Fee aliases | Package `feeMode()` | Select evidenced rate; Kraken `either` remains a conservative caller policy |
| Simulated SELL fees and profit | Package `syntheticSale()` | Server candle fills, price/quantity increments and execution limits |

P4/P5 already removed the active local LIFO eligibility and basis-allocation
implementations. P6 removes the remaining Client fee-alias implementation and
SELL-unit reservation formula. The Planner no longer calculates a second SELL
reservation before replacing it with the package result. Quote-leg acquisition
quantity now comes from the package result instead of a second local subtraction.
The Server calculates local modeled fees only for BUY; SELL fees come directly
from the package's accepted synthetic sale.

The Client's displayed evidenced fill unit price remains separate from the exact
acquisition basis. An unvalued third-currency fee still makes total basis unknown.
Event funding, inventory chronology, venue minimums, risk limits, BUY budgeting,
authorization, and wallet aggregation are application policy, not replacement
profit engines.

## Reproducible cross-repository test

Install each application's dependencies from its committed lockfile, then run:

```bash
cd /path/to/profit
composer test:integrations -- /path/to/client /path/to/server
```

Alternatively, `php tools/compare-integrations.php CLIENT SERVER` works without
installing this package's development checkout. Use trusted local checkouts with
their normal dependencies. The runner needs PHP with BCMath, PDO SQLite and
process execution; application dependencies retain their normal requirements.

Each application runs in a separate process with its own Composer autoloader.
The runner requires matching installed algorithm/package identities and compares
all installed package PHP source hashes with this checkout. It refuses differing
revisions or changed calculator sources. It never boots Laravel, reads an
application configuration file, connects to an exchange, or opens a real ledger.
The Client uses a fresh in-memory SQLite database for each scenario.

- 252 P0 input combinations exercise four fee aliases, three fee rates, three
  acquisition sequences and seven exit prices. The actual Client Planner sizes
  orders and M3 rebuilds accounting from synthetic fills. The actual Server
  replay executes matching frozen candles. Each scale produces 192 sales and
  60 blocked proposals.
- Four additional cases cover both P0 false-winner sequences, an incomplete
  sale with exact remaining basis, and Main/Backup consumption of one lot.
- All 256 cases run at BCMath scales 0, 7, 24 and 100. Comparisons cover base and
  quote wallets, realized profit, BUY/SELL/Backup counts, and each surviving
  lot's original and remaining quantity/cost. Results must also be independent
  of ambient scale. Application-local lot IDs are excluded from cross-application
  comparison; normalized Client receipts retain and verify those IDs exactly.
- Frozen P0 wallet outcomes remain independent expected values. The approved
  correction is asserted separately: both completed sale sequences realize
  exactly `1.459455`; a partial sale retains
  `0.757575757575757575757576` of basis.
- 2,628 Client capacity, reservation, sale and consumption receipts replay
  exactly through the package source, including blocked capacity proposals.

The manually dispatched `integration-parity.yml` workflow accepts Client and
Server refs and runs this test on PHP 8.4 and 8.5. Those refs must already contain
P4/P5 and P6. It records resolved Git revisions and installs the committed locks.
The existing automatic package/historical workflow remains independent of
whether application patches have been published.

This verifies the common normalized execution domain. It does not claim that
live exchange fills, Client evidence collection or authorization are equivalent
to Server candle simulation. Transfer and archive upgrades are covered by the
Client profit/M3 suites; frozen historical engines have separate tests.

## Local validation

Sources: Profit `9ab396a`, Client `d14c938` plus delivered P5, Server `8396d63`
(including COM2) plus delivered P4, followed by these P6 changes. Runtime:
PHP 8.4.28, BCMath and PDO SQLite. The PHP 8.5 CI job is configured but was not run
locally. No application dependencies or lockfiles changed in P6.

| Check | Result |
| --- | --- |
| Cross-application parity | 1,024 scenarios; 2,628 exact package receipt replays |
| Verifier negative checks | Rejects differing installed revisions and modified package sources |
| Package acceptance and historical tests | 763 + 11,036 assertions |
| Independent rational oracles | 50 numerical / 14 rejection examples and 252 historical cases |
| Client profit integration | 107 checks |
| Client M3 | Full configured `test:m3` suite, including 10,000-event replay |
| Client M5 execution | 199 checks |
| Client paper/live strategy parity | 104 checks |
| Frozen Client M4 | Existing suite passes |
| Server replay, comparison, shadow and distributed tests | 341 tests, 2,311 assertions |
| PHP syntax, Composer validation, Server Pint | Pass |

All tests use synthetic data. No production history was recalculated and no
exchange orders were submitted. The existing Client daemon can keep running
until its normal restart. Applying these patches requires no new database
migration. Use the normal source/data backup together for rollback.

## Preserved historical boundaries

Client `m4/Engine.php` remains frozen as `m4-paper-v1`. Server
`LegacyTournamentBalanceReplay.php` remains available only through the existing
historical policy dispatch; current policies use the shared engine. Existing
identity guards reject mixed or unknown contracts. The older Server paper API
and research/backtest metrics are distinct execution contracts and are retained.
Historical package fixtures and the original P0 audit are unchanged.
