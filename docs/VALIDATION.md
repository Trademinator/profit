# P1 validation record

16 December 2026. Checks ran in an isolated workspace with synthetic data only.

| Check | Result |
| --- | --- |
| Composer 2.11.4 `validate --strict` | Passed |
| Composer install, no plugins or scripts | Passed; autoload generated |
| PHP 8.4.28 CLI with BCMath: syntax check | Passed |
| PSR-4 autoload of `Trademinator\Profit\Algorithm` | Returned `strict-lifo-v1` |
| Composer JSON against official schema | Passed |
| Acceptance-example JSON Schema, dates and unique case IDs | Passed |
| Independent exact-rational arithmetic checker | 50 numerical examples passed |
| Malformed-input and insufficient-inventory examples | 14 rejection cases passed |
| Repeated partial transfers | Preserved total cost 33, quantity 99 and exact break-even blocking |
| Internal documentation links | Passed |

The arithmetic checker uses Python's `fractions.Fraction`, independently of PHP
BCMath. Run `python3 tools/verify-examples.py` to reproduce its checks. It compares
static expected values, checks conservation and confirms input objects are not
mutated. This development tool is not an application dependency or a production
calculator.

Composer's version inference defaults to 1.0.0 when run from an untagged archive;
that diagnostic is not a published release. There is deliberately no hardcoded
package version in `composer.json`. A local lock file and vendor autoloader created
during validation are excluded from the delivered library source archive.

These checks establish the consistency of P1's package and specification. They do
not establish PHP algorithm correctness or Client/Server integration parity:
those implementations and the P3 regression suite are future milestones. The P0
252-case cross-application suite was not rerun because neither application was
modified. No production ledger, exchange account, wallet, order, tournament or
historical result was accessed or changed.
