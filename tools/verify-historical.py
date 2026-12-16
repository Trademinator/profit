#!/usr/bin/env python3
"""Independent exact-rational check of the frozen P0 grid and P1-approved corrections.

No package PHP implementation, external checkout, third-party module or network.
All expectations are read-only; this checker never regenerates evidence.
"""
import hashlib
import itertools
import json
from fractions import Fraction as F
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
SCALE = 10**24


def trunc(value):
    assert value >= 0
    return F(value.numerator * SCALE // value.denominator, SCALE)


def same(expected, actual, label):
    if expected != actual:
        raise AssertionError(f"{label}: expected {expected}, got {actual}")


def fee_mode(mode, side):
    return {'get': 'base' if side == 'buy' else 'quote',
            'give': 'quote' if side == 'buy' else 'base'}.get(mode, mode)


def closed_profit(steps):
    remaining_quantity, remaining_cost = F('2.97'), F(3)
    profit = basis = F(0)
    for quantity, price in steps:
        quantity, price = F(quantity), F(price)
        cost = remaining_cost if quantity == remaining_quantity else trunc(quantity * 3 / F('2.97'))
        gross = trunc(quantity * price)
        profit += gross - trunc(gross / 100) - cost
        basis += cost
        remaining_cost -= cost
        remaining_quantity -= quantity
    same((F(0), F(0), F(3)), (remaining_quantity, remaining_cost, basis), 'closed basis')
    return profit


def main():
    fixture = json.loads((ROOT / 'tests/historical/p0-baseline.json').read_text())
    probes = json.loads((ROOT / 'tests/historical/probe-expectations.json').read_text())
    same(fixture['sources']['audit_sha256'], hashlib.sha256((ROOT / 'tests/historical/p0-audit.php').read_bytes()).hexdigest(), 'P0 source checksum')
    expected_inputs = [dict(fee_mode=mode, fee_rate=rate,
                            purchases=[dict(price=p, quantity=str(i + 3)) for i, p in enumerate(prices)],
                            sell_price=str(exit_price), amount_step='0.01')
                       for mode, rate, prices, exit_price in itertools.product(
                           ['base', 'quote', 'get', 'give'], ['0', '0.01', '0.025'],
                           [['10'], ['12', '10'], ['14', '11', '9']], range(9, 16))]
    same(expected_inputs, [case['input'] for case in fixture['grid']], 'complete Cartesian grid')
    sells = blocks = 0
    for case in fixture['grid']:
        inp, label = case['input'], case['id']
        rate, price = F(inp['fee_rate']), F(inp['sell_price'])
        buy_mode, sell_mode = fee_mode(inp['fee_mode'], 'buy'), fee_mode(inp['fee_mode'], 'sell')
        lots, cash = [], F(1000)
        for purchase in inp['purchases']:
            quantity, gross = F(purchase['quantity']), trunc(F(purchase['quantity']) * F(purchase['price']))
            amount = quantity - (trunc(quantity * rate) if buy_mode == 'base' else 0)
            cost = gross + (trunc(gross * rate) if buy_mode == 'quote' else 0)
            lots.append((amount, cost))
            cash -= cost
        initial = sum(q for q, _ in lots)
        same(initial, F(case['server_before']['base']), label + ' initial base')
        same(cash, F(case['server_before']['quote']), label + ' initial cash')
        same(len(lots), case['server_before']['buys'], label + ' buys')
        eligible = F(0)
        multiplier = 1 + rate if sell_mode == 'base' else 1
        net_price = price * (1 - rate) if sell_mode == 'quote' else price
        for quantity, cost in reversed(lots):
            if net_price * quantity <= cost * multiplier:
                break
            eligible += quantity
        capacity = trunc(eligible / multiplier)
        same(capacity, F(case['client_capacity']), label + ' capacity')
        step = F(inp['amount_step'])
        sold = (capacity // step) * step
        base_fee = trunc(sold * rate) if sell_mode == 'base' else F(0)
        gross = trunc(sold * price)
        quote_fee = trunc(gross * rate) if sell_mode == 'quote' else F(0)
        debit, basis = sold + base_fee, F(0)
        left = debit
        for quantity, cost in reversed(lots):
            used = min(quantity, left)
            basis += cost if used == quantity else trunc(used * cost / quantity)
            left -= used
        same(F(0), left, label + ' fully matched')
        net = gross - quote_fee
        same(initial - debit, F(case['server_after']['base']), label + ' ending base')
        same(cash + net, F(case['server_after']['quote']), label + ' ending quote')
        same(net - basis, F(case['server_after']['realized_profit']), label + ' realized profit')
        same(int(sold > 0), case['server_after']['sells'], label + ' sells')
        sells += sold > 0
        blocks += sold == 0
    same((192, 60), (sells, blocks), 'outcomes')
    same(closed_profit([('1.5', '2'), ('1.42', '2.1'), ('0.05', '3')]), F(probes['L']['strict'][0]), 'L corrected total')
    for steps, expected in zip([[('2.22', '1.35'), ('0.75', '2.01')], [('1.98', '1.51'), ('0.99', '1.53')]], probes['M']['strict'][:2]):
        same(closed_profit(steps), F(expected), 'M corrected total')
    # Exact rational equality survives a transfer; truncated unit cost does not.
    for price, fee, minimum in [('0.3434', '0.01', '0.02'), ('0.34', '0.02', '0')]:
        same(F(price) * 99, F(33) * (1 + F(fee)) * (1 + F(minimum)), 'transfer exact boundary')
        assert F(price) * 99 > trunc(F(33) / 99) * 99 * (1 + F(fee)) * (1 + F(minimum))
    same(['33', '33', '0'], probes['N']['strict'], 'N preserved basis')
    same(['0', '0'], probes['O']['strict'], 'O equality blocked')
    print('PASS: independent rational oracle verifies 252 historical cases and the approved basis/transfer corrections.')


if __name__ == '__main__':
    main()
