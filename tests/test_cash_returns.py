"""Hand-calculated cash day, returns, weighted cost, COGS, user attribution."""
import json, re, datetime
from harness import *
R = Results(); PORT = 8083
d, base = start(PORT, today=True)
a = admin(base)
cash = App(base); cash.login('cashier1', 'Cashier123!')
inv = App(base); inv.login('store1', 'Store1234!')
today = datetime.datetime.now(datetime.timezone(datetime.timedelta(hours=6))).date().isoformat()
def ok(r, what):
    m = re.search(r'alert error">([^<]*)', r.text); R.check(not m, what, m.group(1) if m else ''); return r
def sale(cl, cart, paid, method, name='', phone='', discount=0):
    r = ok(cl.post({'action': 'checkout', 'cart_json': json.dumps(cart), 'discount': discount, 'paid': paid, 'payment_method': method, 'customer_name': name, 'customer_phone': phone, 'sale_note': ''}, page='?page=sales'), 'sale')
    R.check('page=invoice' in r.url, 'checkout lands on invoice (Phase 7 bug fixed)', r.url)
    return int(re.search(r'id=(\d+)', r.url).group(1))
def item(sale_id, product_id):
    return db(d).execute('select id from sale_items where sale_id=? and product_id=?', (sale_id, product_id)).fetchone()[0]
# walk-in credit sale refused
r = cash.post({'action': 'checkout', 'cart_json': json.dumps([{'id': 4, 'qty': 1}]), 'discount': 0, 'paid': 0, 'payment_method': 'cash'}, page='?page=sales')
R.check('Enter the customer name' in r.text, 'walk-in due sale refused')
A = sale(cash, [{'id': 4, 'qty': 2}], 130, 'cash')                                  # turmeric 2 x 65
B = sale(cash, [{'id': 2, 'qty': 1}], 100, 'cash', 'Rina Akter', '01700000001')     # oil 180, due 80
C = sale(cash, [{'id': 3, 'qty': 1.5}], 180, 'bkash')                              # lentil 1.5 x 120
D = sale(cash, [{'id': 5, 'qty': 2}], 0, 'cash', 'Rina Akter', '01700000001')       # milk 190, all due
E = sale(cash, [{'id': 1, 'qty': 2}, {'id': 4, 'qty': 2}], 245, 'cash', discount=25)  # 140+130-25=245
ok(cash.post({'action': 'record_customer_payment', 'customer_key': 'Rina Akter|01700000001', 'amount': 50, 'payment_method': 'cash', 'note': ''}, page='?page=customers'), 'collect cash')
ok(cash.post({'action': 'record_customer_payment', 'customer_key': 'Rina Akter|01700000001', 'amount': 30, 'payment_method': 'bkash', 'note': ''}, page='?page=customers'), 'collect bkash')
ok(cash.post({'action': 'save_expense', 'category': 'Transport', 'description': 'Rickshaw', 'amount': 120, 'payment_method': 'cash', 'expense_date': today, 'note': ''}, page='?page=expenses'), 'expense cash')
ok(cash.post({'action': 'save_expense', 'category': 'Internet & Phone', 'description': 'Recharge', 'amount': 80, 'payment_method': 'nagad', 'expense_date': today, 'note': ''}, page='?page=expenses'), 'expense nagad')
ok(inv.post({'action': 'save_purchase', 'supplier_id': 1, 'purchase_json': json.dumps([{'id': 1, 'qty': 10, 'cost': 64}]), 'paid': 400, 'payment_method': 'cash', 'note': ''}, page='?page=purchases'), 'purchase 2')
ok(a.post({'action': 'supplier_payment', 'supplier_id': 1, 'amount': 100, 'payment_method': 'cash', 'note': ''}, page='?page=purchases'), 'supplier payment')
ok(inv.post({'action': 'save_purchase', 'supplier_id': 1, 'purchase_json': json.dumps([{'id': 4, 'qty': 5, 'cost': 50}]), 'paid': 250, 'payment_method': 'cash', 'note': ''}, page='?page=purchases'), 'purchase 3 paid')
c = db(d)
p2 = c.execute("select id from purchases order by id desc limit 1 offset 1").fetchone()[0]
p3 = c.execute("select id from purchases order by id desc limit 1").fetchone()[0]
r = ok(cash.post({'action': 'sales_return', 'sale_id': A, 'sale_item_id': item(A, 4), 'quantity': 1, 'refund_method': 'cash', 'note': 'broken'}, page='?page=returns'), 'return A')
R.check('Give the customer ৳65.00' in r.text, 'return A refund message', re.findall(r'alert success">([^<]*)', r.text))
ok(cash.post({'action': 'sales_return', 'sale_id': B, 'sale_item_id': item(B, 2), 'quantity': 0.5, 'refund_method': 'bkash', 'note': ''}, page='?page=returns'), 'return B bkash')
r = ok(cash.post({'action': 'sales_return', 'sale_id': D, 'sale_item_id': item(D, 5), 'quantity': 1, 'refund_method': 'cash', 'note': ''}, page='?page=returns'), 'return D credit')
R.check('removed from the customer' in r.text and 'Give the customer' not in r.text, 'return on unpaid invoice reduces due, no refund')
r = ok(cash.post({'action': 'sales_return', 'sale_id': E, 'sale_item_id': item(E, 1), 'quantity': 1, 'refund_method': 'cash', 'note': ''}, page='?page=returns'), 'return E discounted')
R.check('৳63.52' in r.text, 'discount shared: 70 x (1 - 25/270) = 63.52', re.findall(r'alert success">([^<]*)', r.text))
pi2 = c.execute('select id from purchase_items where purchase_id=?', (p2,)).fetchone()[0]
pi3 = c.execute('select id from purchase_items where purchase_id=?', (p3,)).fetchone()[0]
r = ok(inv.post({'action': 'purchase_return', 'purchase_id': p2, 'purchase_item_id': pi2, 'quantity': 2, 'refund_method': 'cash', 'note': ''}, page='?page=returns'), 'purchase return on unpaid bill')
R.check('taken off the unpaid supplier bill' in r.text and 'received back' not in r.text, 'purchase return reduces bill first')
r = ok(inv.post({'action': 'purchase_return', 'purchase_id': p3, 'purchase_item_id': pi3, 'quantity': 2, 'refund_method': 'cash', 'note': 'expired'}, page='?page=returns'), 'purchase return paid bill')
R.check('৳100.00 received back by Cash' in r.text, 'supplier cash refund recorded')
r = cash.post({'action': 'sales_return', 'sale_id': A, 'sale_item_id': item(A, 4), 'quantity': 1.5, 'refund_method': 'cash'}, page='?page=returns')
R.check('exceeds the unreturned' in r.text, 'cannot over-return')
# The Phase 7 copy already closed today: Phase 8 must flag it and only let an administrator change it.
r = cash.get('?page=cashbook'); R.check('recorded after this day was closed' in r.text, 'upgrade: Phase 7 closing flagged as out of date')
r = cash.post({'action': 'save_cash_movement', 'movement_date': today, 'movement_type': 'owner_drawing', 'amount': 200, 'reason': 'x'}, page='?page=cashbook')
R.check('already closed' in r.text, 'cashier cannot add cash entry to a closed day')
ok(a.post({'action': 'save_cash_movement', 'movement_date': today, 'movement_type': 'owner_drawing', 'amount': 200, 'reason': 'Family expense'}, page='?page=cashbook'), 'owner drawing')
ok(a.post({'action': 'save_cash_movement', 'movement_date': today, 'movement_type': 'float_in', 'amount': 50, 'reason': 'Coins'}, page='?page=cashbook'), 'float in')
# ---- hand calculation (Phase 7 seed + Phase 8 transactions above) ----
cash_sales = 465 + 130 + 100 + 0 + 245        # Phase 7 checkout cash 265+200+0; A, B, D, E
collections = 150 + 50                         # Phase 7 + Rina cash
supplier_refunds = 100
other_in = 50
expenses = 300 + 120
supplier_paid = 2000 + 400 + 100 + 250
refunds = 35 + 65 + 63.52                      # Phase 7 legacy return, A, E  (B by bKash, D no refund)
other_out = 200
opening = 5000
expected = round(opening + cash_sales + collections + supplier_refunds + other_in - expenses - supplier_paid - refunds - other_out, 2)
r = a.get(f'?page=cashbook&date={today}'); R.check(f"{expected - opening + 1000:,.2f}" in r.text, 'cashbook page shows hand-calculated expected (opening 1000 saved by Phase 7)', expected - opening + 1000)
ok(a.post({'action': 'save_cash_close', 'closing_date': today, 'opening_cash': opening, 'counted_cash': expected - 5, 'note': 'short 5'}, page='?page=cashbook'), 'close day')
row = dict(db(d).execute('select * from cash_closings where closing_date=?', (today,)).fetchone())
for k, v in [('cash_sales', cash_sales), ('due_collections', collections), ('supplier_refunds', supplier_refunds), ('other_cash_in', other_in), ('expenses', expenses),
             ('supplier_payments', supplier_paid), ('sales_refunds', refunds), ('other_cash_out', other_out), ('expected_cash', expected), ('variance', -5)]:
    R.check(abs(row[k] - v) < 0.005, f'cash closing {k}', f'{row[k]} vs {v}')
R.check(row['closed_by'] == db(d).execute("select id from users where username='admin'").fetchone()[0], 'closing records who closed it')
r = cash.post({'action': 'save_cash_close', 'closing_date': today, 'opening_cash': opening, 'counted_cash': expected}, page='?page=cashbook')
R.check('Only an administrator can re-close' in r.text, 'cashier cannot re-close')
sale(cash, [{'id': 4, 'qty': 1}], 65, 'cash')
r = a.get('?page=cashbook'); R.check('recorded after this day was closed' in r.text, 'warning when sales happen after closing')
ok(a.post({'action': 'save_cash_close', 'closing_date': today, 'opening_cash': opening, 'counted_cash': expected + 65}, page='?page=cashbook'), 'admin re-close')
R.check(abs(db(d).execute('select variance from cash_closings where closing_date=?', (today,)).fetchone()[0]) < 0.005, 're-close includes late sale')
# ---- invoices and ledgers ----
c = db(d)
g = lambda sid: dict(c.execute('select total,paid,due from sales where id=?', (sid,)).fetchone())
R.check(g(A) == {'total': 65.0, 'paid': 65.0, 'due': 0.0}, 'invoice A after return', g(A))
R.check(g(B) == {'total': 90.0, 'paid': 90.0, 'due': 0.0}, 'invoice B after collections and return', g(B))
R.check(g(D) == {'total': 95.0, 'paid': 0.0, 'due': 95.0}, 'invoice D due reduced by return', g(D))
R.check(g(E) == {'total': 181.48, 'paid': 181.48, 'due': 0.0}, 'invoice E after discounted return', g(E))
R.check(c.execute("select sum(due) from sales where customer_name='Rina Akter'").fetchone()[0] == 95, 'customer ledger due 95')
# stock + weighted cost: turmeric 12 -2 +1 -2 +5 -2 -1 = 11 ; avg after purchase (11*55... ) computed below
t = dict(c.execute('select stock_qty,purchase_price from products where id=4').fetchone())
# stock path: 12 -2(A) -2(E) +1(retA) +5(P3) -2(P3 return) -1(late sale) = 11
R.check(abs(t['stock_qty'] - 11) < 1e-9, 'turmeric stock', t)
avg = round((8 * 55 + 5 * 50) / 13, 4); avg = (14 * avg - 2 * 50) / 12   # 8 in stock at purchase; 14 at the supplier return
R.check(abs(t['purchase_price'] - round(avg, 4)) < 0.0002, 'weighted cost adjusted for supplier return', (t, avg))
# COGS net of returns for A: 1 unit * 55
R.check(abs(c.execute('select sum(net_qty*unit_cost) from v_sale_lines where sale_id=?', (A,)).fetchone()[0] - 55) < 1e-6, 'COGS excludes returned unit')
# supplier bill: purchase 2 = 640, paid 400 -> due 240, return 2x64=128 credit -> 112
R.check(c.execute('select due from purchases where id=?', (p2,)).fetchone()[0] == 112, 'purchase due after return')
# every Phase 8 row has a user
import sqlite3 as _s; _b = _s.connect(ROOT + '/tests/baseline_phase7.sqlite')
legacy = {t: _b.execute(f'select count(*) from {t}').fetchone()[0] for t in ['sales', 'customer_receipts', 'expenses', 'purchases', 'supplier_payments', 'stock_movements', 'sales_returns', 'purchase_returns']}
legacy['cash_movements'] = 0
for t_, n_legacy in legacy.items():
    nulls = c.execute(f'select count(*) from {t_} where user_id is null').fetchone()[0]
    R.check(nulls == n_legacy, f'{t_}: only pre-Phase-8 rows lack a user', f'{nulls} null vs {n_legacy} legacy')
# invoice numbers unique and sequential
nos = [r[0] for r in c.execute("select invoice_no from sales where invoice_no like ? order by id", (f"RG-{today.replace('-', '')}-%",))]
R.check(len(nos) == len(set(nos)) and nos[-1].endswith(f'{len(nos):04d}'), 'invoice numbers sequential', nos[-3:])
# reports page = hand calc for revenue
revenue = c.execute("select sum(total) from sales").fetchone()[0]
r = a.get(f'?page=reports&from={today}&to={today}'); R.check(f'{revenue:,.2f}' in r.text, 'report revenue')
csv = a.get(f'?action=export_report&type=summary&from={today}&to={today}')
R.check(csv.content.startswith(b'\xef\xbb\xbf') and b'\\xEF' not in csv.content, 'CSV has real UTF-8 BOM (Phase 7 wrote the text \\xEF\\xBB\\xBF)')
# health page lists the Phase 7 corrupted return invoice
r = a.get('?page=health'); R.check('RG-' in r.text and 'Correct' in r.text, 'health lists Phase 7 return-damaged invoice')
bad = c.execute("select id,total,invoice_no from sales where abs(paid+due-total)>0.01").fetchall()
R.check(len(bad) == 1 and bad[0][2].endswith('0001'), 'exactly one damaged invoice (the Phase 7 return)', bad)
r = a.post({'action': 'fix_sale_balance', 'sale_id': bad[0][0], 'paid': 100, 'due': 100, 'reason': 'x'}, page='?page=health')
R.check('must equal the invoice total' in r.text, 'correction must balance')
ok(a.post({'action': 'fix_sale_balance', 'sale_id': bad[0][0], 'paid': 230, 'due': 0, 'reason': 'Paid in full; checked receipt'}, page='?page=health'), 'correct damaged invoice')
R.check('Every invoice balances' in a.get('?page=health').text, 'health clean after correction')
# WhatsApp link uses +880
r = cash.get('?action=send_due_whatsapp&name=Rina%20Akter&phone=01700000001', allow_redirects=False)
R.check(r.headers.get('Location', '').startswith('https://wa.me/8801700000001?text='), 'WhatsApp uses 880 country code', r.headers.get('Location', '')[:40])
# activity log names people
names = {r[0] for r in c.execute("select distinct username from activity_log where username<>''")}
R.check({'admin', 'cashier1', 'store1'} <= names, 'activity log names each person', names)
R.check(not php_errors(PORT), 'no PHP warnings', php_errors(PORT)[:3])
stop(PORT)
raise SystemExit(0 if R.summary('Cash day, returns & accounting') else 1)
