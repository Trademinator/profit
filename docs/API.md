# PHP API — 2.0

Version 2.0 uses `strict-lifo-v2`; see the
[ordering and migration amendment](SPECIFICATION-V2.md). This changes equal-time
numeric-key precedence from the published 1.x contract.

`Trademinator\Profit\Calculator` is an immutable service constructed with a
`PackageRevision`. Each operation takes one associative array and returns a new
associative array. It never mutates input or reads storage, time, environment,
locale or global BCMath scale. See the [specification](SPECIFICATION.md) for the
normative arithmetic.

## Provenance, normalization and errors

Construct `PackageRevision($version, $reference)` with the exact package version
and a full 40- or 64-character hexadecimal Git commit hash. Resolve these in the
application from Composer's [installed versions](https://getcomposer.org/doc/07-runtime.md#installed-versions)
or a verified build manifest. The core validates their format, not their truth.
The receipt repeats the caller's declaration; it is not cryptographic proof of
which code ran. A format-valid invented commit is accepted. Installed-code
verification belongs in the application/build process, outside the pure library.
Commit local changes before labelling durable results. Tests use explicitly
synthetic provenance.

Every financial receipt includes these fields alongside its operation-specific data:

| Field | Value |
| --- | --- |
| `algorithm` | `strict-lifo-v2` |
| `package` | `name`, `version`, `reference` |
| `operation` | Operation name in snake case |
| `inputs` | All validated request fields, normalized decimals and sorted lots |

Requests must match their documented shape exactly. Missing or extra fields,
floats, integer monetary values, signs, exponent notation, whitespace and more
than 24 decimal places or 64 integer digits are rejected. Decimal inputs are at
most 89 bytes including the decimal point; oversized values are rejected before
regex scanning and BCMath. Money uses decimal strings, including `"0"`.
Nullable costs must be explicitly null. Rates satisfy `0 <= r < 1`; minimum profit
is nonnegative and may exceed one. Outputs strip trailing fractional zeros and
normalize negative zero to `"0"`.
The 64-digit bound is for inputs only: exact arithmetic and output values may be
larger. A result outside that input domain is not accepted in a later request;
the caller must handle the range error. Identifier lengths are unaffected.

Identifiers are nonempty printable ASCII without whitespace. Currency codes are
case-sensitive. UTC timestamps require exactly six microsecond digits and a valid
calendar date. All inputs are validated before any blocking/unknown-cost shortcut.

Both exceptions extend `Trademinator\Profit\Exception\ProfitException`:

| Exception | Read-only `$exception->reason` | Meaning |
| --- | --- | --- |
| `InvalidInput` | `invalid_input` | Malformed request or inconsistent inventory |
| `InsufficientInventory` | `insufficient_inventory` | Observed debit or split exceeds available quantity |

Errors return no partial result. They are distinct from valid blocking results.
Unknown cost is valid incomplete evidence, never a zero basis.

## Inventory

Inventory operations require `lots` (a list), `scope_id`, `base_currency` and
`quote_currency`. Include the complete reconciled same-base inventory in that
scope, including lots acquired in a different quote. Each lot contains exactly:

```php
$lot = [
    'lot_id' => 'buy-1', 'scope_id' => 'account-a',
    'base_currency' => 'XRP', 'quote_currency' => 'USD',
    'acquired_at' => '2026-01-01T00:00:00.000000Z',
    'lifo_key' => '0000000001', 'basis_id' => 'buy-1',
    'acquisition_quantity' => '99', 'acquisition_cost' => '33',
    'remaining_quantity' => '99', 'remaining_cost' => '33',
];
$inventory = [
    'lots' => [$lot], 'scope_id' => 'account-a',
    'base_currency' => 'XRP', 'quote_currency' => 'USD',
];
```

Lots sort by descending `acquired_at`, then descending `lifo_key`, then bytewise
descending `lot_id`. Within each equal-timestamp group, digit-only `lifo_key`
values are compared using temporary left-zero-padding to the longest original
key length plus one. Thus `10` precedes `9`; equal numeric values such as `9` and
`009` tie by `lot_id`. Text-only groups retain bytewise ordering. Mixing numeric
and text keys at one timestamp is invalid, including for empty lots. Keys at
different timestamps may have different types. No stored or returned key is
rewritten; compound IDs are not parsed for numeric components. Normalized inputs
retain empty lots; `remaining_lots` omits them. Original quantity must be positive;
remaining quantity can be zero. Original and remaining cost must both be known or
both null; known costs must satisfy the specification's conservation constraints.
The adapter proves snapshot completeness, temporal availability and nonoverlapping
lineage, and ensures transfer destination IDs are unique when persisting.

## Ordering without a financial operation

`orderedLots($inventory)` accepts exactly the four inventory fields above and
returns the normalized newest-first list. It applies the same complete input
validation as consumption, including duplicate IDs, currency/scope consistency,
decimal limits and ambiguous mixed-key rejection. It retains empty lots and raw
ordering keys. It does not mutate inputs, consume inventory or return a receipt
or provenance envelope. Adapters may map the returned `lot_id` sequence onto
their own metadata without maintaining a second sorting implementation.

## Operations

All quantities, costs, prices, fees and rates below are decimal strings. Only
fields explicitly marked nullable accept null. Every listed field is required.

| Method | Request fields beyond inventory | Result data |
| --- | --- | --- |
| `capacity()` | Positive `price`, `fee_rate`, `fee_mode`, `minimum_profit`, `reserved_base`, Boolean `competing_spend` | `sell_quantity`, `eligible_base`, `stop_reason`, nullable `blocking_lot_id` |
| `consume()` | `base_debit` | Nullable `total_basis`, `matches`, full `remaining_lots` |
| `sale()` | `sold_base`, `base_fee`, `gross_quote_proceeds`, `quote_fee`, nullable `other_fee_quote_cost` | Consumption and realization data plus `quote_currency`, `base_debit` and the actual proceeds/fees |
| `syntheticSale()` | Positive `sold_base`, positive `price`, `fee_rate`, `fee_mode`, `minimum_profit` | `filled`, nullable `stop_reason`, `capacity`, nullable `sale`, full `remaining_lots` |

These operations do not take an inventory wrapper:

| Method | Complete request | Result data |
| --- | --- | --- |
| `acquisition()` | `gross_base`, `gross_quote_cost`, `base_fee`, `quote_fee`, nullable `other_fee_quote_cost` | `acquisition_quantity`, nullable `acquisition_cost`, Boolean `creates_lot` |
| `split()` | Full `lot`, positive `quantity`, `destination_lot_id`, `destination_scope_id` | Full `source` and `destination` lots |
| `realization()` | Nullable `matched_basis`, `gross_quote_proceeds`, `quote_fee`, nullable `other_fee_quote_cost` | Nullable `net_quote_proceeds`, nullable `realized_profit`, nullable `unavailable_reason` |
| `reservation()` | `sold_base`, `fee_rate`, `fee_mode` | Conservative `base_debit` rounded **up** to 24 places |
| `feeMode()` | `side` (`buy` or `sell`), `fee_mode` (`base`, `quote`, `get`, `give`, SELL-only `either`) | Normalized `fee_mode` |

### Acquisitions and fees

Acquisition subtracts base fees from quantity and adds quote/valued other fees to
actual gross quote cost. The adapter attaches identity and ordering metadata to
create a lot. Zero net quantity returns no lot and null cost; the caller retains
cash expense evidence. Missing other-fee valuation also returns null cost.

Use `feeMode()` to normalize venue aliases **before** calculations. `get` means
base on BUY and quote on SELL; `give` reverses these. `capacity()` and
`reservation()` accept only `base`, `quote` or `either`; `syntheticSale()` accepts
only `base` or `quote`. The P1 rejection vector explicitly rejects unnormalized
`get` at the capacity boundary. `either` is a conservative bound, not an actual
fee currency. Fee-rate evidence selection remains in the adapter.

### Capacity and reservations

```php
$capacity = $profit->capacity($inventory + [
    'price' => '0.34', 'fee_rate' => '0.02', 'fee_mode' => 'base',
    'minimum_profit' => '0', 'reserved_base' => '0', 'competing_spend' => false,
]);
// sell_quantity = "0"; stop_reason = "not_strictly_profitable"
```

Reasons are `inventory_exhausted`, `competing_spend`,
`reservation_exceeds_inventory`, `quote_mismatch`, `unknown_cost` or
`not_strictly_profitable`. The last three name a blocking lot; they may accompany
positive capacity from an eligible newer prefix. Original acquisition cost and
quantity determine eligibility, including after a transfer or partial sale.

Reservations skip the LIFO prefix without allocating cost. Pass the conservative
base debit, including possible base fees. After application sizing and rounding,
use `reservation()` to compute that debit. Once a fill is reflected in the
snapshot, remove its reservation to prevent double deduction. Capacity does not
authorize an order or apply venue limits.

Positive capacity does not guarantee that the rounded final fill is profitable.
It tests the original cost ratio; the last fragment also absorbs previous rounding
residue. Use `syntheticSale()` for a fully modeled fill with a resolved fee mode
and check `filled`, including a possible `quantized_margin_not_met` rejection.
Record actual exchange fills with `sale()` even when the result is a loss.

### Consumption, splits and observed sales

Consumption ignores profitability and does not accept reservations. Include
base fees in `base_debit`. Each match contains `lot_id`, `quantity`, nullable
`cost` and `quote_currency`. Final consumption takes all remaining cost. Total
basis is null if any matched cost is unknown or differently denominated. Zero
debit returns zero basis and no matches even if untouched lots are unknown.

Split is same-base, same-quote and fee-free. Destination ID must differ from the
source ID. Same-scope splits are allowed. An empty source is returned with zero
quantity and zero known cost (null cost stays null). Both fragments retain their
original acquisition ratio, identity and ordering metadata. Split does not
convert currency or realize profit.

```php
$sale = $profit->sale($inventory + [
    'sold_base' => '99', 'base_fee' => '0',
    'gross_quote_proceeds' => '40', 'quote_fee' => '0.4',
    'other_fee_quote_cost' => '0',
]);
// total_basis = "33"; realized_profit = "6.6"; remaining_lots = []
```

`sale()` composes consumption and realization, using actual reported amounts.
It records losses and unknown-valued sales. Null profit never undoes an observed
debit. Base fees consume inventory and their acquisition basis is included once;
their market value is not subtracted again. `realization()` alone assumes its
basis has already been valued in the sale quote. Negative proceeds and profit are
valid. Missing fee valuation takes precedence as `unknown_fee_valuation`;
otherwise missing basis gives `unknown_basis`. Known zero is `"0"`, not null.

### Synthetic sales

`syntheticSale()` models one full SELL on an unreserved wallet with no competing
spends. The execution adapter serializes fills and supplies the final quantity
and price after steps, ticks, slippage, limits and volume rules. For Main then
Backup, pass Main's resulting inventory to Backup.

The helper checks capacity, truncates gross proceeds and modeled percentage fees
to 24 places, allocates basis and checks strict margin using those rounded amounts.
`either` is rejected: a modeled actual fill needs a resolved fee currency.

| Result | `stop_reason` | `sale` and inventory |
| --- | --- | --- |
| Quantity exceeds capacity | `exceeds_profitable_capacity` | Null sale; original nonempty lots |
| Rounded amounts fail strict margin | `quantized_margin_not_met` | Null sale; original nonempty lots |
| Filled | Null | Full sale data and resulting lots |

Nested `capacity` and `sale` data share the enclosing result's algorithm, revision
and inputs. Observed exchange fills must use `sale()` and are never rejected by
prospective checks. Currency conversion, persistence, marking, authorization and
tournament ranking remain application concerns. P3 covers historical regressions.
