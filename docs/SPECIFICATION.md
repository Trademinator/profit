# Strict LIFO mathematical contract

This is the preserved v1 contract. The current implementation follows the
[v2 amendment](SPECIFICATION-V2.md), including automatic numeric-key padding.

**P1 · 16 December 2026 · `strict-lifo-v1` · contract version 1**

This document is normative for P2, implemented by the [PHP API](API.md).
The contract adopts M3's selection and profitability semantics, with explicit
corrections for the two rounding defects reproduced in P0.

## 1. Responsibility and purity

The shared package takes normalized values and returns new values and matched
lots. It does not mutate caller input or persist state. Identical inputs must
produce identical results regardless of input array order, host, locale, global
BCMath scale or framework. It neither reads the clock nor requests exchange data.

Callers supply a complete inventory snapshot for one account/scope and one base
currency, including holdings attributed to other markets with that same base.
Callers reconcile evidence, enforce temporal availability, and resolve ambiguous
ownership before using the snapshot. A transfer's original acquisition time does
not make it available before its actual arrival. Same-time historical debits
must be funded before their credits become available, as in M3.

The package distinguishes **prospective SELL eligibility** from **consumption of
an observed debit**. A real external sale is recorded even when the strategy would
have blocked it. Transfers, withdrawals and base fees consume inventory but are
not by themselves sales or realized trading profit.

## 2. Numbers and precision

All monetary amounts, quantities, prices and rates are decimal strings, never
binary floats. Inputs are nonnegative fixed decimals with at most 24 fractional
digits, without signs, exponent notation, separators or surrounding whitespace.
Integers are also strings. No silent rounding of over-precision input is allowed.
Adapters must provide any deliberate evidence normalization before the call.

The accepted input grammar is `^(0|[1-9][0-9]*)(\.[0-9]{1,24})?$`.
Outputs remove trailing fractional zeros and a trailing decimal point; zero is
`"0"`. Net proceeds and realized profit may be negative. Normalize negative zero
to `"0"`.

`T(x)` truncates a nonnegative value down to 24 places. `U(x)` rounds it up to 24
places. Ratios must be multiplied before dividing. Products of two 24-place
inputs retain 48 places; profitability cross-products retain 96 places. These
bounds preserve all fractional digits in the comparisons defined below. No epsilon,
display rounding, float conversion, or mutation of global `bcscale()` is permitted.

## 3. Normalized lot

| Field | Meaning |
| --- | --- |
| `lot_id` | Unique identity of this inventory fragment in the snapshot |
| `scope_id` | Account/wallet scope owning this fragment |
| `base_currency` | Currency held |
| `quote_currency` | Denomination of the acquisition cost |
| `acquired_at` | Original acquisition time, UTC `YYYY-MM-DDTHH:MM:SS.uuuuuuZ` |
| `lifo_key` | Immutable original acquisition ordering key; M3 source key at first normalization |
| `basis_id` | Original acquisition identity, retained across transfer/split lineage |
| `acquisition_quantity` (`A`) | Original net base quantity, strictly positive |
| `acquisition_cost` (`C`) | Original total quote cost, or `null` for unknown |
| `remaining_quantity` (`Q`) | Quantity this fragment still owns, between zero and `A` |
| `remaining_cost` (`K`) | Unallocated quote basis owned by this fragment, or `null` |

For a newly acquired, fully valued lot, `Q = A` and `K = C`. For a known-cost
fragment, `0 <= K <= C` and `K >= T(Q × C / A)`. An empty fragment has `K = 0`
when valued. A fragment may hold more than `T(Q × C / A)` because earlier matches
rounded down. That difference is retained until final consumption.

`C` and `K` are either both known or both null. A known zero cost is valid;
missing evidence is never converted to zero. `unit_cost` is not an authoritative
input. It may be derived for display but never reconstructed into a cost basis.

Duplicate `lot_id`s, mixed scopes, mixed base currencies, invalid dates, negative
quantities, impossible balances and inconsistent cost fields are input errors.
Identifiers and currency codes are nonempty printable ASCII strings without
whitespace. Codes are supplied in the caller's canonical, case-sensitive form;
the package performs no alias or case conversion.
Multiple disjoint fragments may share `basis_id` and `lifo_key`; proving that their
holdings do not overlap is the caller's reconciliation responsibility.

## 4. Ordering and reservations

Sort all available positive-quantity lots by:

1. `acquired_at`, descending;
2. `lifo_key`, descending bytewise string order;
3. `lot_id`, descending bytewise string order, for fragments of the same acquisition.

Do not use database insertion order, locale collation, or numeric-string coercion.
The adapter maps an existing M3 `source_key` to `lifo_key`. New transfer IDs must
not replace the original ordering key. The third key resolves a tie without
depending on incoming array order. Existing acquisitions with distinct M3 source
keys retain M3's newest-time/descending-key precedence.

Server adapters must supply stable ordering keys that preserve the recorded
execution sequence when acquisition times tie, for example fixed-width sequence
keys from the replay input. Unpadded numeric strings do not sort numerically.

The caller supplies `reserved_base`, the conservative base debit of prior accepted
orders (including possible base fees), not their sold quantity. Reserve that
amount from the sorted prefix before checking the remaining lots' profitability.
A fully reserved lot is skipped; a partly reserved lot keeps its original ratio
`C / A`. Reservation is a read-only view and allocates no cost.

An over-reservation produces zero capacity with `reservation_exceeds_inventory`.
A caller-supplied `competing_spend = true` produces zero with `competing_spend`:
the caller found an outstanding other-market order whose consumption order is
uncertain. Do not guess an allocation from free balance. Validate the snapshot
even when this flag is set.

When Main fills and a new snapshot already reflects its debit, pass only remaining
open reservations. Never subtract the same base once as consumed and again as
reserved. A reservation can justify skipping newer inventory only when the
execution layer preserves that allocation assumption or rebuilds the decision.

## 5. Acquisition and fees

For an observed BUY let `q` be gross base received, `g` the actual gross quote cost,
`f_b` base fees, `f_q` quote fees, and `f_o` other fees independently valued in quote:

```text
A = q - f_b
C = g + f_q + f_o
```

Use actual fill cost when available, not a rounded price multiplied back into
quantity. Fees are counted once. A fully fee-consumed receipt (`A = 0`) produces
no inventory lot; its cash expense remains caller evidence. Negative net quantity
is invalid. If a necessary third-asset valuation is missing, quantity can remain
known but cost is unknown; return null cost and block prospective eligibility.
Never invent an FX rate. Fee capitalization above is the shared trading-cost
policy, not a jurisdictional tax-accounting claim.

For projected fees, callers provide an evidenced conservative highest applicable
rate `r`, with `0 <= r < 1`. The core does not discover maker/taker rates or decide
which venue evidence is sufficient. `minimum_profit = m >= 0` is explicit; Server
replay supplies zero. A rate of `"0.01"` means one percent.

Normalize side-dependent fee aliases before SELL evaluation:

| Venue alias | BUY fee currency | SELL fee currency |
| --- | --- | --- |
| `base` | base | base |
| `quote` | quote | quote |
| `get` | base | quote |
| `give` | quote | base |

`either` is a conservative SELL bound: use maximum base debit **and** minimum
quote proceeds simultaneously. It does not assert that both fees were actually
charged. Observed realized profit always uses actual fees.

## 6. Strict profitable SELL capacity

Inputs are a valid inventory snapshot, requested quote currency, positive price
`p`, conservative rate `r`, normalized `fee_mode`, `m`, `reserved_base` and
`competing_spend`. Define:

```text
u = 1 + r        when fee_mode is base or either; otherwise 1
v = p × (1 - r)  when fee_mode is quote or either; otherwise p
```

After applying reservations, inspect each remaining lot in LIFO order. Stop at
the first of these conditions, in this order:

1. Quote differs: `quote_mismatch`.
2. Cost is unknown: `unknown_cost`.
3. `v × A <= C × u × (1 + m)`: `not_strictly_profitable`.

Only **strictly greater** passes. Exact break-even and exact minimum profit block.
The test uses original `A` and `C`, including on partially consumed or transferred
fragments. Remaining cost is for allocation, not for changing the eligibility
ratio. An ineligible older lot stops further scanning but does not erase the
profitable newer prefix already found.

Let `E` be the sum of unreserved quantities in that prefix:

```text
sell_quantity = T(E / u)
```

Return algorithm ID, sold-unit capacity, eligible base, and `stop_reason` plus
`blocking_lot_id` (null when no lot blocked). `inventory_exhausted` means the scan
reached the end; it can accompany positive capacity. A blocked older lot can also
accompany positive capacity. Capacity is not an order authorization.

Order steps, ticks, minimums, available funds, risk sizing, fills, slippage and
exchange readiness remain outside this scan. After sizing, planning must reserve
`U(sold_quantity × u)` base. A synthetic fill must recheck the required margin
using its actual rounded monetary amounts: `N > B × (1 + m)`, where `N` and `B`
are defined in section 9. At zero minimum this requires positive realized gain.
If the economic test passed but quantization fails that final check, do not fill
the proposed order. An observed fill must still be recorded, even with zero or
negative gain.

## 7. Consumption and basis conservation

An observed debit `D` consumes the current available LIFO prefix, without a
profitability filter and without skipping unknown or differently denominated
lots. `D` includes base fees on a SELL. It is not necessarily the sold quantity.
Reservations do not hide an observed debit.

For each lot take `d = min(D_left, Q)` and allocate:

```text
k = K                 if d == Q (final consumption of this fragment)
k = T(d × C / A)      otherwise, when cost is known
k = null             when cost is unknown
Q_after = Q - d
K_after = K - k       when known; otherwise null
```

Return matches in consumption order, matched quantities, cost and currency for
each match, and the updated lots. Omit empty lots from the remaining inventory.
For a requested valuation currency, total basis is the exact sum of matched costs
only if **every** matched cost is known and denominated in that currency. Otherwise
the total is null, while the individual matches remain available for audit.

Zero debit is a no-op with zero aggregate basis. Insufficient quantity is an error;
return no partially committed result. Caller state is never modified. After every
valued match, `allocated_cost + remaining_cost = prior_remaining_cost`. Fully
closing an unsplit acquisition allocates exactly `C`. Profit cannot increase merely
because one lot was sold in more pieces.

## 8. Transfers and splits

The pure splitting operation moves a positive quantity `d <= Q` to a new fragment.
It uses the allocation rule in section 7. The destination receives quantity `d`
and cost `k`; the source retains `Q - d` and `K - k`. Both retain original
`A`, `C`, `basis_id`, `lifo_key`, and `acquired_at`. Only the fragment identity and
owning scope change. The destination ID must differ from the source ID and be
unique in the destination snapshot. The caller enforces that destination-wide
uniqueness when persisting the result.

A whole remaining-lot transfer carries **all** remaining cost, not
`T(unit_cost × quantity)`. Partial transfers retain the original ratio as well
as allocated cost. Across source and destination, total quantity and unallocated
cost are conserved exactly. Repeated transfers introduce no new profit or loss.

This split is same-base, same-quote and fee-free. The Client identifies and links
the actual operations, allocates transfer fees as separate evidenced debits, and
retains arrival time and provenance. A transfer fee must not silently disappear
or be counted as a sale. Cross-quote conversion is an explicit adapter valuation
with historical FX evidence and separately auditable rounding; without that
evidence the destination cost is unknown. P1 does not freeze a new FX policy.

## 9. Realized profit

For an actual or explicitly modeled SELL:

```text
D = sold_base + actual_base_fee
N = gross_quote_proceeds - actual_quote_fee - valued_other_fee_cost
B = total matched acquisition basis for D in the SELL quote
realized_profit = N - B
```

When all inputs are known, allow signed profit, including zero. Base-fee inventory
cost is already included in `B`; do not subtract its market value a second time.
The market-value equivalent of fees may be reported separately, without affecting
profit twice. If a required cost, currency conversion or fee valuation is unknown,
return null total profit and a reason, never a misleading zero or partial total.

For synthetic fills only, compute `gross_quote_proceeds = T(price × sold_base)`
and percentage fees with `T(amount × rate)`, matching the Server baseline. The
execution model supplies its own fill quantities and prices. Actual history uses
the reported amounts even when they differ from that synthetic model.

Realized profit is denominated in its quote currency. Do not add USD to CAD or
identify realized profit with final wallet balance, marked equity or unrealized
gain. Market marking, consolidated FX and tournament ranking are caller concerns.

## 10. Errors, results and versioning

Malformed input is a distinct `invalid_input` error; insufficient inventory is
`insufficient_inventory`. Neither is a valid HOLD/zero-capacity calculation.
Valid but incomplete cost evidence or a competing spend is a normal blocking
result. Callers must retain the result reason and relevant lot identity.

All future result envelopes carry `algorithm = strict-lifo-v1`. The fixture schema
defines acceptance-data shapes; it is not yet a committed PHP class/API design.
P2 may use immutable value objects provided these behaviours and data remain
representable. New results must record the exact package version/commit alongside
the algorithm ID and normalized inputs. No environment-variable algorithm selector
is introduced.

A change to selection, ordering, precision, basis allocation or fee interpretation
requires a new algorithm identity and regression evidence. Keep frozen M4 and old
Server manifests interpreted by their existing paths. Do not retroactively label
old results with this ID. Mixed algorithms must not silently enter one shadow
comparison or tournament cohort. There is no historical recalculation in P1.
