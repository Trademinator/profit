# Strict LIFO v2: ordering and bounded decimal inputs

**18 December 2026 · `strict-lifo-v2` · contract version 2 · package 2.0.0**

This contract inherits the arithmetic, validation and operations in
[v1](SPECIFICATION.md), with the ordering, decimal input limits and identity changes below. It is a
breaking financial-contract change intended for a new major package release.
It must not be published under the 1.x compatibility promise or an existing tag.

## Numeric padding

Acquisition time remains the first descending sort key. For each group of lots
with exactly the same `acquired_at`:

1. Classify `lifo_key` values consisting entirely of ASCII digits (`[0-9]+`) as
   numeric sequence keys. Leading zeros are accepted.
2. If every key is numeric, let **n** be the longest original key's length,
   including any existing leading zeros. Use the shared width **n + 1**.
3. Left-pad a temporary copy of every key with zeros to that width and compare
   those copies bytewise, descending. No integer, float or BCMath conversion is
   used. Already-padded and unpadded representations of the same number compare
   equally; descending bytewise `lot_id` resolves the tie.
4. If every key is text, retain v1's descending bytewise `lifo_key` comparison.
   Compound IDs such as `order:9` remain text; numeric substrings are not parsed.
5. A timestamp group mixing numeric and text keys raises `InvalidInput`, even
   when it contains an empty lot, the requested debit is zero or a competing
   spend would block a proposal. Different timestamps may use different types.

| Original key | Length | Temporary key when n = 3 |
| --- | ---: | --- |
| `9` | 1 | `0009` |
| `10` | 2 | `0010` |
| `100` | 3 | `0100` |

The resulting order is `100`, `10`, `9`. Width is recalculated on each request;
the extra digit is not a permanent capacity limit. A later 1,000 gets width 5
when grouped with these keys. Removing the longest key can reduce the temporary
width without changing the relative numeric order of the remaining keys.

Padding never rewrites `lifo_key`, `lot_id`, `basis_id` or timestamps in caller
data, normalized receipt inputs, remaining lots or transfer fragments. Replaying
a receipt cannot accumulate zeros. Splits retain the original acquisition key.
The final fragment-ID tie-breaker remains bytewise, including numeric-looking IDs.

Mixing comparison rules pair by pair is deliberately avoided: numeric comparison
for `9`/`10`, combined with text comparison against `05x` or `2a`, can create an
inconsistent sort or make order depend on unrelated keys and padding width. The
caller must resolve a mixed group's acquisition sequence before calculating.

## Financial and compatibility consequences

At equal timestamps, numeric key `10` now precedes `9`. A purchase with key `9`
costing CAD 999 and a purchase with key `10` costing CAD 888, one BTC each, permit
one BTC to be sold at CAD 950 with zero fees and zero minimum profit. The older
expensive purchase blocks the next BTC. The sale's basis is CAD 888 and profit
is CAD 62. Under v1's ordering this capacity was zero, and an observed one-BTC
sale matched CAD 999 instead.

Every current receipt carries `strict-lifo-v2`. Keep archived v1 receipts,
historical fixtures and installed dependencies with their original identity.
Do not relabel old results, silently recompute historical ledgers, or combine
v1 and v2 results in one comparison cohort.

Before an application adopts v2, inspect same-time keys (including leading-zero
aliases and mixed types), update any independent lot ordering, use matching
dependency locks in Client/Server/workers, run application parity and start new
captures/cohorts. Text ordering does not establish chronological order inside
compound exchange IDs. Server's existing fixed-width numeric sequences retain
their order. Package tests alone do not certify an application migration.

## Decimal input size

Every non-null decimal input has at most **64 integer digits** and **24 fractional
digits**, for at most **89 ASCII bytes** including a decimal point. The grammar is
`^(0|[1-9][0-9]{0,63})(\.[0-9]{1,24})?$`. Other v1 number restrictions remain.
The implementation rejects excessive total length before scanning, normalization
or BCMath, then checks integer length and decimal syntax. Oversized values raise
`InvalidInput`, including when unknown evidence or a competing spend would block
the calculation. It never truncates, clamps or converts these inputs to floats.

The 64-digit bound preserves the existing 48-digit acceptance case while preventing
multi-megabyte decimal operands from reaching BCMath. This restricts decimal
amounts and rates, not identifier lengths or numeric `lifo_key` values.

The limit applies to inputs, not intermediate arithmetic or outputs. For example,
adding one to a 64-digit all-nines cost returns the exact 65-digit result, and two
64-digit factors retain their full product. A derived value beyond the input
domain cannot be submitted as a subsequent decimal input; the caller must handle
that range error. This does not add a limit on total lot count or request size.

## Provenance and final profitability

`PackageRevision` validates only the format of caller-declared version/reference
metadata. Receipts do not attest which installed code ran. Applications must
obtain truthful provenance from Composer or a verified build; the pure calculator
does not read Git, files or the network to verify it.

Capacity continues to use the original acquisition ratio, preserving its behavior
through partial consumption and transfers. Rounding residue is allocated on final
consumption, so positive capacity alone does not guarantee positive final profit.
`syntheticSale()` checks the modeled rounded proceeds against the actual matched
basis and rejects a zero/negative or insufficient-margin result without changing
inventory. `sale()` always records a real observed fill, including its loss.
These two behaviors are retained and tested, not algorithm defects changed by v2.

## Validation

`spec/vectors.json` remains the frozen v1 evidence. The current test suite reuses
its 50 numerical cases with new receipt identity and the one explicit numerical
override in `spec/vectors-v2-overrides.json`; its 14 rejection cases are retained.
`tests/padding.php` exercises consumption, capacity, observed/synthetic sale,
reservations, split lineage, empty inventory, mixed-key rejection, leading zeros,
91-digit keys, input immutability, receipt replay, shrinking widths, 120 input
permutations and four ambient BCMath scales.
`tests/audit.php` covers 64/65-digit and fractional boundaries, 2 MiB rejection,
full-width arithmetic products, caller-declared provenance, and rounding residue
constructed by a sequence of partial sales.

```bash
php tests/run.php
php tests/padding.php
php tests/audit.php
php tests/historical.php
python3 tools/verify-examples.py
python3 tools/verify-examples.py --v2
python3 tools/verify-historical.py
```

The v2 Python oracle uses arbitrary-precision integers for numeric ordering,
independently of the PHP padding implementation. The default invocation continues
to check frozen v1 expectations. P0 historical files and the v1 manifest are kept.
