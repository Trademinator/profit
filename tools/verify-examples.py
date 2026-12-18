"""Independent exact-rational checks of P1 acceptance data; not a PHP calculator."""
import json,re,sys
from copy import deepcopy
from datetime import datetime
from fractions import Fraction as F
from pathlib import Path

ROOT=Path(__file__).resolve().parents[1]
V=json.loads((ROOT/'spec/vectors.json').read_text())
SCALE=10**24
ALG='strict-lifo-v1'
if sys.argv[1:] == ['--v2']:
    changes=json.loads((ROOT/'spec/vectors-v2-overrides.json').read_text())
    assert changes['inherited_algorithm']==V['algorithm']=='strict-lifo-v1'
    assert changes['algorithm']=='strict-lifo-v2'
    assert set(changes['cases'])=={'bytewise-order-for-numeric-looking-keys'}
    assert sum(c['id'] in changes['cases'] for c in V['cases'])==1
    ALG=changes['algorithm']
    for case in V['cases']:
        case['expected']['algorithm']=ALG
        case['expected']=changes['cases'].get(case['id'],case['expected'])
elif sys.argv[1:]:
    raise SystemExit('Usage: python3 tools/verify-examples.py [--v2]')
class Invalid(ValueError): pass
class Insufficient(ValueError): pass

def amount(x):
    if ALG=='strict-lifo-v2' and isinstance(x,str) and (len(x)>89 or len(x.partition('.')[0])>64): raise Invalid('decimal size')
    if not isinstance(x,str) or not re.fullmatch(r'(0|[1-9][0-9]*)(\.[0-9]{1,24})?',x): raise Invalid('decimal')
    return F(x)
def trunc(x): return F(x.numerator*SCALE//x.denominator,SCALE)
def fmt(x):
    if x is None: return None
    x=F(x)
    sign='-' if x<0 else ''
    y=abs(x)*SCALE
    assert y.denominator==1, ('output-not-on-grid',x)
    whole,rem=divmod(y.numerator,SCALE)
    s=str(whole)+(('.'+str(rem).zfill(24)).rstrip('0') if rem else '')
    return sign+s if x else '0'
def validate_lot(lot):
    A,Q=amount(lot['acquisition_quantity']),amount(lot['remaining_quantity'])
    if A<=0 or Q>A: raise Invalid('quantity')
    c,k=lot['acquisition_cost'],lot['remaining_cost']
    if (c is None)!=(k is None): raise Invalid('null basis')
    if c is not None:
        C,K=amount(c),amount(k)
        if K>C or K<trunc(Q*C/A) or (Q==0 and K!=0): raise Invalid('cost')
    try: datetime.strptime(lot['acquired_at'],'%Y-%m-%dT%H:%M:%S.%fZ')
    except ValueError as e: raise Invalid('date') from e
    for field in ('lot_id','scope_id','base_currency','quote_currency','lifo_key','basis_id'):
        if not isinstance(lot[field],str) or not re.fullmatch(r'[!-~]+',lot[field]): raise Invalid(field)

def inventory(request):
    lots=deepcopy(request['lots'])
    seen=set()
    for lot in lots:
        validate_lot(lot)
        if lot['lot_id'] in seen: raise Invalid('duplicate')
        seen.add(lot['lot_id'])
        if lot['scope_id']!=request['scope_id'] or lot['base_currency']!=request['base_currency']: raise Invalid('scope')
    if ALG=='strict-lifo-v2':
        groups={}
        for lot in lots:
            numeric=re.fullmatch(r'[0-9]+',lot['lifo_key']) is not None
            at=lot['acquired_at']
            if at in groups and groups[at]!=numeric: raise Invalid('mixed ordering keys')
            groups[at]=numeric
        # Python arbitrary-precision integers provide an oracle independent of PHP padding.
        return sorted(lots,key=lambda l:(l['acquired_at'],
            int(l['lifo_key']) if groups[l['acquired_at']] else l['lifo_key'],l['lot_id']),reverse=True)
    return sorted(lots,key=lambda l:(l['acquired_at'],l['lifo_key'],l['lot_id']),reverse=True)

def capacity(r):
    lots=inventory(r)
    p,fee,minimum,reserved=map(amount,(r['price'],r['fee_rate'],r['minimum_profit'],r['reserved_base']))
    if p<=0 or fee>=1 or r['fee_mode'] not in ('base','quote','either'): raise Invalid('SELL context')
    def result(qty,base,reason,lot=None):
        return dict(algorithm=ALG,sell_quantity=fmt(qty),eligible_base=fmt(base),stop_reason=reason,blocking_lot_id=lot)
    if r['competing_spend']: return result(0,0,'competing_spend')
    if reserved>sum((F(l['remaining_quantity']) for l in lots),F(0)): return result(0,0,'reservation_exceeds_inventory')
    u=1+fee if r['fee_mode'] in ('base','either') else F(1)
    v=p*(1-fee) if r['fee_mode'] in ('quote','either') else p
    eligible=F(0)
    reason='inventory_exhausted'; blocker=None
    for l in lots:
        q=F(l['remaining_quantity']); used=min(q,reserved); reserved-=used; q-=used
        if not q: continue
        if l['quote_currency']!=r['quote_currency']: reason='quote_mismatch'
        elif l['acquisition_cost'] is None: reason='unknown_cost'
        # Rational inequality is independent of the PHP cross-product implementation.
        elif v/u<=F(l['acquisition_cost'])/F(l['acquisition_quantity'])*(1+minimum): reason='not_strictly_profitable'
        else:
            eligible+=q
            continue
        blocker=l['lot_id']; break
    return result(trunc(eligible/u),eligible,reason,blocker)

def match_cost(l,q):
    if l['acquisition_cost'] is None: return None
    return F(l['remaining_cost']) if q==F(l['remaining_quantity']) else trunc(q*F(l['acquisition_cost'])/F(l['acquisition_quantity']))
def consumption(r):
    lots=inventory(r); debit=amount(r['base_debit'])
    if debit>sum((F(l['remaining_quantity']) for l in lots),F(0)): raise Insufficient()
    matches=[]; basis=F(0); remaining=[]
    for l in lots:
        Q=F(l['remaining_quantity']); take=min(Q,debit)
        if take:
            cost=match_cost(l,take); debit-=take
            matches.append(dict(lot_id=l['lot_id'],quantity=fmt(take),cost=fmt(cost),quote_currency=l['quote_currency']))
            if cost is None or l['quote_currency']!=r['quote_currency']: basis=None
            elif basis is not None: basis+=cost
            before=F(l['remaining_cost']) if cost is not None else None
            l['remaining_quantity']=fmt(Q-take)
            l['remaining_cost']=fmt(before-cost) if cost is not None else None
            if cost is not None: assert F(l['remaining_cost'])+cost==before
        if F(l['remaining_quantity']): remaining.append(dict(lot_id=l['lot_id'],quantity=l['remaining_quantity'],cost=l['remaining_cost']))
    return dict(algorithm=ALG,total_basis=fmt(basis),matches=matches,remaining=remaining)

def split(r):
    l=deepcopy(r['lot']); validate_lot(l); q=amount(r['quantity']); Q=F(l['remaining_quantity'])
    if q==0 or r['destination_lot_id']==l['lot_id']: raise Invalid('split identity/quantity')
    if q>Q: raise Insufficient()
    cost=match_cost(l,q)
    src=l|dict(remaining_quantity=fmt(Q-q),remaining_cost=fmt(F(l['remaining_cost'])-cost) if cost is not None else None)
    dst=l|dict(lot_id=r['destination_lot_id'],scope_id=r['destination_scope_id'],remaining_quantity=fmt(q),remaining_cost=fmt(cost))
    validate_lot(src); validate_lot(dst)
    assert F(src['remaining_quantity'])+F(dst['remaining_quantity'])==Q
    if cost is not None: assert F(src['remaining_cost'])+F(dst['remaining_cost'])==F(l['remaining_cost'])
    return dict(algorithm=ALG,source=src,destination=dst)

def sequence(r):
    l=deepcopy(r['lot']); validate_lot(l); costs=[]; profits=[]
    for step in r['steps']:
        debit=amount(step['sold_base'])+amount(step['base_fee'])
        if debit>F(l['remaining_quantity']): raise Insufficient()
        cost=match_cost(l,debit)
        net=amount(step['gross_quote_proceeds'])-amount(step['quote_fee'])-amount(step['other_fee_quote_cost'])
        costs.append(fmt(cost)); profits.append(fmt(net-cost))
        l['remaining_quantity']=fmt(F(l['remaining_quantity'])-debit)
        l['remaining_cost']=fmt(F(l['remaining_cost'])-cost)
        validate_lot(l)
    assert sum(map(F,costs),F(0))+F(l['remaining_cost'])==F(r['lot']['remaining_cost'])
    return dict(algorithm=ALG,allocated_costs=costs,realized_profits=profits,total_realized_profit=fmt(sum(map(F,profits),F(0))),remaining_quantity=l['remaining_quantity'],remaining_cost=l['remaining_cost'])

def acquisition(r):
    q=amount(r['gross_base'])-amount(r['base_fee'])
    if q<0: raise Invalid('negative acquisition')
    c=None if q==0 or r['other_fee_quote_cost'] is None else amount(r['gross_quote_cost'])+amount(r['quote_fee'])+amount(r['other_fee_quote_cost'])
    return dict(algorithm=ALG,acquisition_quantity=fmt(q),acquisition_cost=fmt(c),creates_lot=q>0)

def realization(r):
    if r['other_fee_quote_cost'] is None:
        n=p=None; reason='unknown_fee_valuation'
    else:
        n=amount(r['gross_quote_proceeds'])-amount(r['quote_fee'])-amount(r['other_fee_quote_cost'])
        p=None if r['matched_basis'] is None else n-amount(r['matched_basis'])
        reason='unknown_basis' if p is None else None
    return dict(algorithm=ALG,net_quote_proceeds=fmt(n),realized_profit=fmt(p),unavailable_reason=reason)

operations=dict(capacity=capacity,consume=consumption,split=split,sale_sequence=sequence,acquisition=acquisition,realization=realization)
for case in V['cases']:
    before=deepcopy(case['input'])
    actual=operations[case['operation']](case['input'])
    assert actual==case['expected'], (case['id'],actual,case['expected'])
    assert before==case['input'], case['id']
for case in V['rejections']:
    try:
        operations[case['operation']](case['input'])
    except (Invalid,Insufficient) as e:
        actual='invalid_input' if isinstance(e,Invalid) else 'insufficient_inventory'
        assert actual==case['expected_error'],case['id']
    else: raise AssertionError(case['id'])
print(f"PASS: {ALG}: {len(V['cases'])} exact-rational numerical examples, {len(V['rejections'])} rejection examples, immutable inputs and cost conservation.")
# Transfer metamorphic checks: transport does not move the profit threshold.
root=next(c for c in V['cases'] if c['id']=='whole-transfer-preserves-cost')['input']['lot']
source=root; destinations=[]
for i,q in enumerate(('1','1','7','23','67')):
    result=split(dict(lot=source,quantity=q,destination_lot_id='destination-'+str(i),destination_scope_id='account-b'))
    source=result['source']; destinations.append(result['destination'])
assert sum(F(l['remaining_cost']) for l in destinations)==F('33')
for l in destinations:
    out=capacity(dict(lots=[l],scope_id='account-b',base_currency='XRP',quote_currency='USD',price='0.34',fee_rate='0.02',fee_mode='base',minimum_profit='0',reserved_base='0',competing_spend=False))
    assert out['sell_quantity']=='0'
print('PASS: repeated partial transfers conserve 33 cost / 99 quantity and preserve exact break-even blocking.')
if ALG=='strict-lifo-v2':
    maximum='9'*64+'.'+'9'*24
    assert amount(maximum)==F(maximum)
    for oversized in ('1'+'0'*64, '1'+'0'*64+'.'+'9'*23, '9'*(2*1024*1024)):
        try: amount(oversized)
        except Invalid: pass
        else: raise AssertionError('integer input limit')
    tiny='0.000000000000000000000001'; two_tiny='0.000000000000000000000002'
    rounding_lot=deepcopy(root)|dict(acquisition_quantity='3',remaining_quantity='3',acquisition_cost=two_tiny,remaining_cost=two_tiny)
    step=dict(sold_base='1',base_fee='0',gross_quote_proceeds=tiny,quote_fee='0',other_fee_quote_cost='0')
    result=sequence(dict(lot=rounding_lot,steps=[step,step,step]))
    assert result['allocated_costs']==['0','0',two_tiny]
    assert result['realized_profits']==[tiny,tiny,'-'+tiny]
    assert result['total_realized_profit']==tiny
    print('PASS: bounded decimal inputs and the final-fragment rounding loss independently verified.')
