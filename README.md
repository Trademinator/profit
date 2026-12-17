# trademinator/profit

Pure PHP calculations for Trademinator inventory, acquisition cost and realized
profit. **M3 strict LIFO is the canonical rule**, identified as `strict-lifo-v1`.

Prospective SELL capacity scans newest inventory first and stops at the first
unknown cost, incompatible quote or insufficient profit. Observed sales consume
inventory even at a loss. Transfers preserve original acquisition ratios; final
consumption takes the remaining cost so partial sales cannot lose cost basis.

[Run the BTC/CAD example](#run-the-example) · [Understand the input arrays](#what-each-input-means) · [Follow the calculation](#the-calculation-step-by-step)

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

Composer reads the version from the installed Git tag.
`composer.json` deliberately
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

## How strict LIFO works in 1.0.1

A **lot** is a record of one purchase and how much of it you still hold.
**Last in, first out (LIFO)** means starting with the most recent purchase.
**Strict** means you stop at the first available lot that fails the test.
You cannot skip it to reach a cheaper purchase behind it.

There are three different questions you can ask.

| Question | Method | What you get |
| --- | --- | --- |
| How much could I sell at this price? | `capacity()` | A quantity and the reason the scan ended. Your inventory stays intact. |
| What if I sold a specific quantity? | `syntheticSale()` | A simulated fill or rejection, with the resulting inventory. |
| What happened when the exchange filled my order? | `sale()` | The actual cost of the units sold, proceeds, profit or loss, and updated lots. |

### BTC/CAD at CAD 950

BTC is the **base** currency, the units you own. CAD is the **quote** currency,
the money you use to price them. Assume no fees, no reserved BTC, no competing
spend and a minimum profit rate of zero. Even then, breaking even fails the test.

| Purchase | BTC | CAD per BTC | Total cost (CAD) | Value at 950 (CAD) | Gain or loss (CAD) |
| --- | ---: | ---: | ---: | ---: | ---: |
| First, `buy-1` | 10 | 999 | 9,990 | 9,500 | −490 |
| Second, `buy-2` | 11 | 888 | 9,768 | 10,450 | +682 |
| Entire holding | 21 | | 19,758 | 19,950 | +192 |

1. Start with `buy-2`. Each BTC would earn CAD 62. All 11 BTC qualify.
2. Check `buy-1`. Each BTC would lose CAD 49. Stop here.
3. Return **11 BTC**. Although selling all 21 would produce a combined gain of
   CAD 192, the calculation never uses one purchase's gain to cover another's loss.

A price change alone realizes no profit. Selling the eligible 11 BTC at 950
would realize **CAD 682** (10,450 − 9,768). The remaining 10 BTC would still
carry CAD 9,990 of cost and an unrealized loss of CAD 490 at that price.

### Run the example

Save this block as `example.php` at the root of a source checkout and run
`php example.php`. The checkout's test loader works without Composer. The
revision below is a placeholder for this exercise only. In an application,
use the Composer setup under [Usage](#usage) for real receipt metadata.

```php
<?php
declare(strict_types=1);

use Trademinator\Profit\Calculator;
use Trademinator\Profit\PackageRevision;

require __DIR__.'/tests/bootstrap.php';

$profit = new Calculator(new PackageRevision('demo', str_repeat('a', 40)));

$wallet = [
    'scope_id' => 'wallet-1',
    'base_currency' => 'BTC',
    'quote_currency' => 'CAD',
];

$inventory = $wallet + [
    'lots' => [
        $wallet + [
            'lot_id' => 'buy-1',
            'basis_id' => 'buy-1',
            'acquired_at' => '2026-01-01T12:00:00.000000Z',
            'lifo_key' => '0001',
            'acquisition_quantity' => '10',
            'acquisition_cost' => '9990', // 10 × 999 CAD
            'remaining_quantity' => '10',
            'remaining_cost' => '9990',
        ],
        $wallet + [
            'lot_id' => 'buy-2',
            'basis_id' => 'buy-2',
            'acquired_at' => '2026-01-02T12:00:00.000000Z',
            'lifo_key' => '0002',
            'acquisition_quantity' => '11',
            'acquisition_cost' => '9768', // 11 × 888 CAD
            'remaining_quantity' => '11',
            'remaining_cost' => '9768',
        ],
    ],
];

$terms = [
    'price' => '950',
    'fee_rate' => '0',
    'fee_mode' => 'quote',
    'minimum_profit' => '0',
];

$capacity = $profit->capacity($inventory + $terms + [
    'reserved_base' => '0',
    'competing_spend' => false,
]);

// Print the four decision fields. The full receipt also includes metadata.
var_export(array_diff_key($capacity, array_flip([
    'algorithm', 'package', 'operation', 'inputs',
])));
echo PHP_EOL;

if ($capacity['sell_quantity'] !== '0') {
    $simulation = $profit->syntheticSale($inventory + $terms + [
        'sold_base' => $capacity['sell_quantity'],
    ]);

    if ($simulation['filled']) {
        $sale = $simulation['sale'];
        $left = $simulation['remaining_lots'][0]; // One lot survives in this example.
        echo "Proceeds: {$sale['net_quote_proceeds']} CAD\n";
        echo "Cost: {$sale['total_basis']} CAD\n";
        echo "Simulated profit: {$sale['realized_profit']} CAD\n";
        echo "Remaining: {$left['remaining_quantity']} BTC in {$left['lot_id']}\n";
    } else {
        echo "Simulation stopped: {$simulation['stop_reason']}\n";
    }
}
```

### Output and how to read it

```text
array (
  'sell_quantity' => '11',
  'eligible_base' => '11',
  'stop_reason' => 'not_strictly_profitable',
  'blocking_lot_id' => 'buy-1',
)
Proceeds: 10450 CAD
Cost: 9768 CAD
Simulated profit: 682 CAD
Remaining: 10 BTC in buy-1
```

| Key in `$capacity` | Meaning |
| --- | --- |
| `sell_quantity` | BTC you could put on the sell order before applying exchange limits. |
| `eligible_base` | BTC that passed the test, including any BTC needed to pay a base fee. With zero fees both quantities are equal. |
| `stop_reason` | Why the scan ended. Here the *next* purchase failed. The 11 BTC already counted still qualify. |
| `blocking_lot_id` | The purchase that stopped the scan, or `null` when no specific purchase blocked it. |

The full receipt also includes `algorithm` (the rule used), `package` (name,
version and commit), `operation` (the calculation requested) and `inputs`
(the validated request with normalized numbers and sorted lots).

In the simulation, `filled` tells you whether the requested sale succeeded.
On success, `sale['net_quote_proceeds']` is the cash after fees,
`sale['total_basis']` is the purchase cost assigned to the BTC spent, and
`sale['realized_profit']` is their difference. The simulated sale's
`matches` list shows which lots supplied those units. `remaining_lots`
contains only nonempty lots. It can be empty if you sell everything.

### What each input means

In PHP, `'price' => '950'` gives the key named `price` the value `'950'`.
The `+` operator here combines arrays. The left side keeps its value if a
key appears twice. We reuse `$wallet` so each purchase carries its own wallet
and currency information. All listed fields are required for their respective
calls. Use decimal strings like `'10'` and `'0.0025'`, with at most 24 decimal
places. Omit currency symbols, thousands separators and percent signs.

| Inventory key | Plain meaning |
| --- | --- |
| `scope_id` | Which inventory you are checking, such as one wallet. Each lot must belong to this scope. |
| `base_currency` | What you are selling, here BTC. All lots must have this base. |
| `quote_currency` | For the request, the currency you expect to receive. For each lot, the currency its cost is recorded in. |
| `lots` | The complete list of purchases in this scope for this base, including any with unknown costs or a different quote currency. |

In the example, `$inventory['lots'][0]['acquisition_cost']` means “open the
purchase list, take its first entry, and read its total original cost”.
That gives `'9990'`. PHP counts from zero, so index `[1]` is the second entry.
The calculator sorts its own copy. In `$capacity['inputs']['lots'][0]` you
will find `buy-2`, the newest purchase. Use `lot_id` to follow a purchase
across results because its list position can change.

| Key inside each lot | Plain meaning |
| --- | --- |
| `lot_id` | Unique name for this piece of inventory. |
| `basis_id` | Identifies the original purchase that established the cost. Pieces of a split lot keep this ID. |
| `acquired_at` | When you acquired it, in UTC with six fractional digits and a final `Z`. |
| `lifo_key` | Tie-breaker for purchases at exactly the same time. Use padded strings such as `'0002'` for sequence numbers. |
| `acquisition_quantity` | Original BTC received after BTC fees. This stays fixed. |
| `acquisition_cost` | Total original CAD paid, including CAD fees and other fees valued in CAD. For the second purchase enter `'9768'`, not the unit price `'888'`. |
| `remaining_quantity` | BTC still held in this lot. It starts at the original amount for a fresh purchase. |
| `remaining_cost` | Cost still assigned to those BTC. After selling 3 BTC from the second lot, 8 BTC and CAD 7,104 of cost would remain. |

If cost is unknown, set both cost fields to PHP `null`. A known cost of
`'0'` means you actually paid zero. For purchases with fees, use
`acquisition()` to compute the original quantity and cost before adding IDs
and dates. If `creates_lot` is false, there are no net units to store.

| Calculation key | Plain meaning |
| --- | --- |
| `price` | Proposed positive CAD price for **one** BTC. |
| `fee_rate` | Fraction charged on the sale. For example, `'0.0025'` means 0.25%. Use a value from zero up to, but excluding, one. |
| `fee_mode` | `quote` deducts CAD from proceeds. `base` spends extra BTC. Capacity also accepts `either` for a conservative estimate when the fee currency is uncertain. |
| `minimum_profit` | Nonnegative return you must **exceed** after fees. Use `'0.05'` for 5%. |
| `reserved_base` | BTC already committed elsewhere, including possible BTC fees. Only passed to `capacity()` here. |
| `competing_spend` | PHP Boolean. Set to `true` if a competing spend blocks this sale. Capacity then returns zero. |
| `sold_base` | BTC to simulate selling, excluding extra BTC fees. Must be positive for `syntheticSale()`. |

### The calculation step by step

1. **Validate and sort.** Validate the entire request before checking any lot.
   Sort newest first by `acquired_at`, then descending `lifo_key`, then
   descending `lot_id`. Both tie-breakers compare strings byte by byte.
   Invalid input raises an exception.
2. **Account for commitments.** A competing spend or a reservation larger
   than the inventory returns zero with `competing_spend` or
   `reservation_exceeds_inventory`. Otherwise skip reserved units from the
   newest lots first. Reserving units leaves their cost untouched.
3. **Check each available lot.** Stop on a different currency
   (`quote_mismatch`) or missing cost (`unknown_cost`). For a known cost,
   calculate the net cash per BTC sold and the BTC spent per BTC sold.

   | Fee mode | Net cash per BTC sold | BTC spent per BTC sold |
   | --- | --- | --- |
   | `quote` | price × (1 − fee rate) | 1 |
   | `base` | price | 1 + fee rate |
   | `either` | price × (1 − fee rate) | 1 + fee rate |

   The lot passes only when the following comparison is true.

   ```text
   net cash per BTC sold × original quantity
       > original cost × BTC spent per BTC sold × (1 + minimum profit)
   ```

   Multiplying both sides avoids rounding a unit cost before comparing it.
   For `buy-2`, 950 × 11 > 9,768 passes. For `buy-1`, 950 × 10 > 9,990
   fails. At exactly 888 the newest lot would break even, so capacity would
   be zero. At exactly 999 only the newer 11 BTC would qualify.
4. **Size the sale.** Add the unreserved quantity of every passing lot until
   the first failure. A failed comparison gives `not_strictly_profitable`.
   Reaching the end gives `inventory_exhausted`. Divide `eligible_base` by
   BTC spent per BTC sold and truncate to 24 decimal places. The application
   applies exchange increments and minimums. Use `reservation()` on the final
   order size to round the required BTC debit **up** to 24 places.
5. **Simulate or account for a fill.** A simulation assumes an unreserved
   wallet, no competing spend and a known fee currency. It rejects the whole
   request if it exceeds capacity. Asking for 21 BTC here returns
   `filled = false`, `stop_reason = exceeds_profitable_capacity` and
   `sale = null`, leaving both lots intact. It also rechecks the margin
   after truncating modeled proceeds and fees to 24 places. A failure there
   gives `quantized_margin_not_met`.

For an actual fill, pass the exchange amounts to `sale()` even if the trade
lost money. It consumes the BTC sold plus any BTC fee, newest first. A partial
match gets `quantity consumed × original cost / original quantity`, truncated
to 24 places. The final match takes all remaining cost, including any rounding
residue. A transfer via `split()` preserves the original ratio and purchase
history so later calculations use the same basis.

Subtract CAD fees and any other fees valued in CAD from gross proceeds, then
subtract the matched cost to obtain realized profit. BTC fees already consumed
inventory, so their value is counted once. Unknown fee value or an unknown or
incompatible matched cost makes profit `null`. The debit still appears in the
returned inventory. A debit larger than the available inventory raises
`InsufficientInventory`. The caller saves the resulting lots after a real fill.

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
