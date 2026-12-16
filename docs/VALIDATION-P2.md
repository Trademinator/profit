# P2 validation record

16 December 2026. The shared PHP algorithms implement the existing
`strict-lifo-v1` contract. Checks used synthetic data in an isolated checkout.

| Check | Result |
| --- | --- |
| PHP 8.4.28 CLI with BCMath | 10 PHP source/test files passed syntax checks |
| Composer 2.11.4 `validate --strict` | Passed |
| Composer install without plugins or scripts | Passed; PSR-4 autoload generated |
| `composer test` | 763 assertions passed |
| Original P1 acceptance data | All 50 numerical and 14 rejection cases passed at BCMath scales 0, 7, 24 and 100 |
| Independent Python rational-arithmetic checker | All 50 numerical and 14 rejection examples passed; repeated-transfer invariants passed |
| Git whitespace and documentation links | Passed |

The PHP runner executes the real public API. It adapts only the P1 compact
remaining-lot representation and multi-sale scenarios to full runtime results.
It does not replace expected fixture numbers or use the Python implementation
as the PHP calculator. The P1 fixtures and their independent checker are unchanged.

Additional checks cover malformed-input rejection before blocking shortcuts,
UTC calendar validation, deterministic bytewise ordering, normalized input and
package provenance, input immutability, unknown costs and fees, signed proceeds,
base fees counted once, and atomic failure on insufficient inventory. Repeated
transfers conserve total quantity and cost and preserve exact break-even blocking.
Reservation checks cover rounding up beyond the 24-place amount grid. Synthetic
fills verify strict capacity, resolved fee currency and the final monetary margin,
including a rounded zero-proceeds trade and a retained final cost remainder that
removes an apparent gain. Large values and a profitable difference at the 48th
fractional place are also checked.

P0 candidate A and candidate B both realize exactly `1.459455` after closing the
same original cost. The transfer examples retain original cost 33 and quantity
99 and remain blocked at the exact profitability threshold.

## Reproduction

```bash
composer validate --strict
composer install --no-interaction --no-plugins --no-scripts
composer test
python3 tools/verify-examples.py
```

For a source checkout, `php tests/run.php` also works without Composer. Tests
explicitly vary global BCMath scale and restore it afterwards; the production
calculator never reads or changes it. Test provenance is synthetic and must never
be used to label production results.

## Limits

PHP 8.4 was executed locally; PHP 8.3 and 8.5 were not executed in this validation.
This is package-level acceptance, not the full P3 historical comparison suite.
Server/Client integration parity, real exchange behavior and live deployment are
outside P2. No production ledger, wallet, order, tournament, historical result,
application dependency, database or queue was accessed or changed. No release tag
was created by this implementation.
