# Compatibility and milestone boundary

## Current unreleased v2 change

Numeric `lifo_key` values at identical timestamps now sort using temporary
zero-padding to **maximum original key length + 1**. The active algorithm is
`strict-lifo-v2`; this requires a new major package release and an explicit
application migration. See [the v2 contract](SPECIFICATION-V2.md). Text keys retain
their bytewise ordering; mixed numeric/text groups at one timestamp are rejected.
Decimal inputs are additionally limited to 64 integer and 24 fractional digits.
The P0–P7 records below describe v1 and remain historical evidence.

P1 adopts M3's strict LIFO contract and creates the Composer package scaffold.
P2 implements the shared PHP algorithms and checks them against the P1 acceptance
vectors. P3 adds automated historical comparisons and pinned-source verification;
application integrations are P4 and P5. The acceptance vectors deliberately
describe the intended corrected results, not every legacy result. See the
[P3 validation record](VALIDATION-P3.md) for reproduced evidence and scope.

## Sources

The source of the behavioral baseline is the P0 audit dated 16 December 2026:

- Client `d14c93888c3d4ccb30e6e69b4b5da3232c8d3f0d`:
  [M3 capacity and ordering](https://github.com/Trademinator/client/blob/d14c93888c3d4ccb30e6e69b4b5da3232c8d3f0d/m3/Accounting.php#L329-L387),
  [lot acquisition](https://github.com/Trademinator/client/blob/d14c93888c3d4ccb30e6e69b4b5da3232c8d3f0d/m3/Lots.php#L45-L76),
  [transfers](https://github.com/Trademinator/client/blob/d14c93888c3d4ccb30e6e69b4b5da3232c8d3f0d/m3/Transfers.php#L166-L214).
- Server `cad5737da76bb7dda71630224aa7c04d9ca64cc4`:
  [replay SELL and consumption](https://github.com/Trademinator/server/blob/cad5737da76bb7dda71630224aa7c04d9ca64cc4/app/Domain/Intelligence/TournamentBalanceReplay.php#L185-L274).
- P0 audit remains historical evidence; the unchanged reproducible script is
  retained in `tests/historical/p0-audit.php` alongside captured legacy outputs.

Packaging follows the [Composer schema](https://getcomposer.org/doc/04-schema.md).
Decimal arithmetic follows the [PHP BCMath string model](https://www.php.net/manual/en/book.bc.php).
The financial contract here is project-defined, not supplied by those manuals.

## Numerical changes

| Case | Existing behaviour established by P0 | `strict-lifo-v1` requirement |
| --- | --- | --- |
| Newest 3 units at 3; older 5 at 1; SELL at 2 | M3/Server block; historical M4 sells 5 older units | Block; never skip the newer lot |
| Same lots; sell 2 at 4, no fees | M3/Server match newer cost 6 and gain 2; M4 gain 6 | Cost 6, gain 2 |
| Transfer all 99 base with cost 33; SELL at 0.34 and 2% base fee | M3 blocks before transfer but admits capacity after reconstructing a truncated unit cost | Preserve `A=99`, `C=33`, `K=33`; block before and after |
| Same ratio; SELL at 0.3434, 1% base fee, 2% minimum | M3 exact threshold blocks; rounding can admit a transferred lot | Equality blocks in every fragment |
| Cost 3, net base 2.97; exits 2.22 and 0.75 | Server allocates one 24-place unit too little total cost | Final match takes remaining cost; total allocated is exactly 3 |
| Equal proceeds 4.5045 with 1% quote fees in P0 probe M | Realized totals differ by `0.000000000000000000000001` | Both total `1.459455`; no false winner from cost loss |
| Equal-time acquisitions | M3 uses descending source key, which can change on transfer rekeying | Preserve the original ordering key; deterministic fragment tie key |
| Observed sale at a loss | Real history must still be represented | Consume LIFO and return a signed loss; eligibility does not veto history |

Retaining `A` and `C` after a partial transfer is essential: carrying only an
allocated 24-place cost and dividing by the fragment quantity can again move an
exact threshold. `K` is solely the unallocated money owned by that fragment.

## Integration obligations for later milestones

- Client normalization must retain exact fill cost, original quantity and transfer
  lineage; preserve null for missing valuation. A displayed unit price alone is
  not sufficient to recover evidence. Old records may need reconstruction from
  fills before being used with this contract.
- Server must retain `remaining_cost` per lot, preserve the modeled actual fee
  inputs, stamp new replay inputs/results and reject incompatible comparisons.
- Order planners must retain conservative reservation semantics, exchange limits,
  account reconciliation and execution authorization.
- Historical M4 replay remains `m4-paper-v1`. Existing Server manifests and saved
  results remain historical evidence. P3 reruns synthetic P0 fixtures only; it does
  not edit or recalculate saved application results.

## Milestones

| Milestone | Scope | State after this delivery |
| --- | --- | --- |
| P0 | Audit existing implementations and discrepancies | Completed previously |
| P1 | Composer package scaffold and mathematical specification | Complete |
| P2 | Implement the shared PHP algorithms | Complete |
| P3 | Automated tests and historical regression comparisons | Complete |
| P4 | Server integration | Delivered as application patch |
| P5 | Client integration | Delivered as application patch |
| P6 | Remove redundant active implementations and verify parity | Complete; application patches required |
| P7 | Release 1.0.0 | Planned |

P6 adds cross-application parity checks; see [validation](VALIDATION-P6.md).
P6 changes no package production arithmetic or application dependency locks and
requires no new database migration. Deploy the three patches through each
repository's normal process. The tests do not establish live exchange execution
parity or recalculate saved production results.
