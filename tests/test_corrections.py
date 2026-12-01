"""Phase 8.2: every administrator delete must restore the exact prior state, be archived, and be admin-only."""
import json, re, datetime
from harness import *
R = Results(); PORT = 8088
d, base = start(PORT, today=True)
a = admin(base)
cash = App(base); cash.login('cashier1', 'Cashier123!')
inv = App(base); inv.login('store1', 'Store1234!')
c = db(d)
today = (datetime.datetime.utcnow() + datetime.timedelta(hours=6)).date().isoformat()
def msg(r): return ' | '.join(re.findall(r'alert (?:error|success|warning[^"]*)">([^<]*)', r.text))
def ok(r, what): R.check('alert error' not in r.text, what, msg(r)); return r
def bad(r, what, text): R.check(text in r.text, what, msg(r)); return r
def state():
    """Everything a correction could disturb."""
    return {
        'products': [tuple(x) for x in c.execute('select id, round(stock_qty,6), round(purchase_price,4) from products order by id')],
        'sales': [tuple(x) for x in c.execute('select id, round(total,2), round(paid,2), round(due,2) from sales order by id')],
        'purchases': [tuple(x) for x in c.execute('select id, round(paid,2), round(due,2) from purchases order by id')],
        'receipts': c.execute('select count(*), round(coalesce(sum(amount),0),2) from customer_receipts').fetchone()[:],
        'supplier_payments': c.execute('select count(*), round(coalesce(sum(amount),0),2) from supplier_payments').fetchone()[:],
        'batches': c.execute('select round(coalesce(sum(quantity_remaining),0),6) from product_batches').fetchone()[0],
    }
def sale(cl, cart, paid, method='cash', name='', phone='', discount=0):
    r = cl.post({'action': 'checkout', 'cart_json': json.dumps(cart), 'discount': discount, 'paid': paid, 'payment_method': method, 'customer_name': name, 'customer_phone': phone, 'sale_note': ''}, page='?page=sales')
    return int(re.search(r'id=(\d+)', r.url).group(1))
def archived(t): return c.execute('select count(*) from deleted_records where record_type=?', (t,)).fetchone()[0]
P = '?page=dashboard'

# ---- permissions: cashier/inventory cannot use any correction action
for act in ['delete_sale', 'edit_sale', 'delete_customer_receipt', 'rename_customer', 'delete_purchase', 'edit_purchase', 'delete_supplier_payment', 'update_supplier', 'delete_supplier',
            'delete_sales_return', 'delete_purchase_return', 'delete_stock_adjustment', 'update_cash_movement', 'delete_cash_movement', 'delete_cash_closing', 'update_category', 'delete_category', 'restore_product']:
    for who, cl in [('cashier', cash), ('inventory', inv)]:
        r = cl.post({'action': act, 'sale_id': 1, 'reason': 'x'}, allow_redirects=False)
        R.check(r.status_code == 403, f'{who} refused {act}')
R.check(all('class="js-reason' not in cash.get('?page=' + pg).text for pg in ['sales', 'customers', 'returns', 'cashbook', 'products']), 'cashier sees no delete buttons')
R.check(a.get('?page=sales').text.count('class="js-reason') >= 1, 'admin sees delete buttons')

# ---- sale: create + delete restores everything
s0 = state()
sid = sale(cash, [{'id': 1, 'qty': 2.5}, {'id': 4, 'qty': 1}], 240)
R.check(state() != s0, 'sale changed state')
bad(a.post({'action': 'delete_sale', 'sale_id': sid, 'reason': ''}, page=P), 'delete needs reason', 'Give a reason')
ok(a.post({'action': 'delete_sale', 'sale_id': sid, 'reason': 'Test sale'}, page=P), 'delete sale')
s1 = state(); s0b = dict(s0); 
R.check(s1['products'] == s0['products'] and s1['sales'] == s0['sales'] and s1['batches'] == s0['batches'], 'deleting a sale restores stock, batches and sales exactly', (s0['batches'], s1['batches']))
R.check(c.execute('select count(*) from products p where (select coalesce(sum(quantity_remaining),0) from product_batches b where b.product_id=p.id) > p.stock_qty + 0.0001').fetchone()[0] == 0, 'batches never exceed stock')
R.check(archived('Sale') == 1, 'sale archived')
# ---- sale with due + collection
s0 = state()
sid = sale(cash, [{'id': 2, 'qty': 1}], 80, 'cash', 'Rina Akter', '01700000001')     # 180, due 100
ok(cash.post({'action': 'record_customer_payment', 'customer_key': 'Rina Akter|01700000001', 'amount': 60, 'payment_method': 'cash', 'note': ''}, page='?page=customers'), 'collect 60')
R.check(c.execute('select sale_id from customer_receipts order by id desc limit 1').fetchone()[0] == sid, 'collection remembers its invoice')
bad(a.post({'action': 'delete_sale', 'sale_id': sid, 'reason': 'x'}, page=P), 'sale with collection cannot be deleted first', 'Delete those collections first')
rid = c.execute('select id from customer_receipts order by id desc limit 1').fetchone()[0]
ok(a.post({'action': 'delete_customer_receipt', 'receipt_id': rid, 'reason': 'Wrong customer'}, page=P), 'delete collection')
R.check(tuple(c.execute('select paid,due from sales where id=?', (sid,)).fetchone()) == (80.0, 100.0), 'collection delete restores invoice due exactly')
ok(a.post({'action': 'delete_sale', 'sale_id': sid, 'reason': 'Cancelled'}, page=P), 'then delete sale')
s1 = state()
R.check(s1['products'] == s0['products'] and s1['sales'] == s0['sales'] and s1['receipts'] == s0['receipts'], 'sale + collection fully undone')
# ---- legacy (Phase 7) collection without invoice link
salma = c.execute("select id,paid,due from sales where customer_name='Salma Begum' order by id").fetchall()
legacy = c.execute("select id,amount from customer_receipts where sale_id is null").fetchone()
ok(a.post({'action': 'delete_customer_receipt', 'receipt_id': legacy[0], 'reason': 'Test legacy'}, page=P), 'delete pre-8.2 collection')
salma2 = c.execute("select id,paid,due from sales where customer_name='Salma Begum' order by id").fetchall()
R.check(round(sum(x[2] for x in salma2) - sum(x[2] for x in salma), 2) == legacy[1], 'legacy collection returned to customer due', (salma, salma2))
# ---- edit sale details
sid = sale(cash, [{'id': 5, 'qty': 1}], 95)
ok(a.post({'action': 'edit_sale', 'sale_id': sid, 'customer_name': 'Karim', 'customer_phone': '01811111111', 'payment_method': 'bkash', 'note': 'fixed'}, page=P), 'edit sale details')
R.check(tuple(c.execute('select customer_name,payment_method,note from sales where id=?', (sid,)).fetchone()) == ('Karim', 'bkash', 'fixed'), 'sale details saved')
# ---- purchases
s0 = state()
ok(inv.post({'action': 'save_purchase', 'supplier_id': 1, 'purchase_json': json.dumps([{'id': 1, 'qty': 10, 'cost': 64}, {'id': 3, 'qty': 2.5, 'cost': 110}]), 'paid': 300, 'payment_method': 'cash', 'note': ''}, page='?page=purchases'), 'purchase')
pid = c.execute('select max(id) from purchases').fetchone()[0]
ok(a.post({'action': 'supplier_payment', 'supplier_id': 1, 'amount': 50, 'payment_method': 'cash', 'note': ''}, page='?page=purchases'), 'supplier balance payment (goes to oldest bill)')
s_mid = state()
pay = c.execute('select id from supplier_payments order by id desc limit 1').fetchone()[0]
ok(a.post({'action': 'delete_supplier_payment', 'payment_id': pay, 'reason': 'Duplicate'}, page=P), 'delete supplier payment')
st = state(); R.check(st['purchases'] != s_mid['purchases'] and st['supplier_payments'][1] == round(s_mid['supplier_payments'][1] - 50, 2), 'supplier payment delete makes bill unpaid again')
ok(a.post({'action': 'delete_purchase', 'purchase_id': pid, 'reason': 'Entered twice'}, page=P), 'delete purchase')
s1 = state()
R.check(s1['products'] == s0['products'], 'purchase delete restores stock and weighted cost', (s0['products'][:3], s1['products'][:3]))
R.check(s1['purchases'] == s0['purchases'] and s1['supplier_payments'] == s0['supplier_payments'], 'purchase delete removes its payments; supplier balances restored')
# purchase whose goods were sold cannot be deleted
r = a.post({'action': 'save_product', 'product_id': '', 'name': 'Sugar 1kg', 'sku': 'SUG-1', 'barcode': '', 'category_id': 0, 'unit': 'packet', 'purchase_price': 0, 'selling_price': 120, 'wholesale_price': 0, 'stock_qty': 0, 'min_stock': 0, 'expiry_date': '', 'notes': ''}, page='?page=products')
sug = c.execute("select id from products where sku='SUG-1'").fetchone()[0]
ok(inv.post({'action': 'save_purchase', 'supplier_id': 1, 'purchase_json': json.dumps([{'id': sug, 'qty': 5, 'cost': 100}]), 'paid': 0, 'payment_method': 'cash', 'note': ''}, page='?page=purchases'), 'purchase sugar')
psug = c.execute('select max(id) from purchases').fetchone()[0]
sale(cash, [{'id': sug, 'qty': 3}], 360)
bad(a.post({'action': 'delete_purchase', 'purchase_id': psug, 'reason': 'x'}, page=P), 'purchase with sold goods refused', 'already sold')
ok(a.post({'action': 'edit_purchase', 'purchase_id': psug, 'supplier_id': 1, 'note': 'Bill 77'}, page=P), 'edit purchase note')
# ---- returns (Phase 8) and legacy
s0 = state()
sid = sale(cash, [{'id': 4, 'qty': 3}], 195)
item = c.execute('select id from sale_items where sale_id=?', (sid,)).fetchone()[0]
s_before_return = state()
ok(cash.post({'action': 'sales_return', 'sale_id': sid, 'sale_item_id': item, 'quantity': 1, 'refund_method': 'cash'}, page='?page=returns'), 'customer return')
srid = c.execute('select max(id) from sales_returns').fetchone()[0]
ok(a.post({'action': 'delete_sales_return', 'return_id': srid, 'reason': 'Mistake'}, page=P), 'delete customer return')
R.check(state() == s_before_return, 'customer return delete restores invoice, stock and batches exactly')
legacy_sr = c.execute('select id from sales_returns where refund_amount is null').fetchone()[0]
bad(a.post({'action': 'delete_sales_return', 'return_id': legacy_sr, 'reason': 'x'}, page=P), 'pre-Phase-8 return refused', 'before Phase 8')
pi = c.execute('select id from purchase_items where purchase_id=?', (psug,)).fetchone()[0]
s_before = state()
ok(inv.post({'action': 'purchase_return', 'purchase_id': psug, 'purchase_item_id': pi, 'quantity': 1, 'refund_method': 'supplier_credit'}, page='?page=returns'), 'supplier return')
prid = c.execute('select max(id) from purchase_returns').fetchone()[0]
ok(a.post({'action': 'delete_purchase_return', 'return_id': prid, 'reason': 'Mistake'}, page=P), 'delete supplier return')
R.check(state() == s_before, 'supplier return delete restores stock, cost and bill exactly', (s_before['purchases'][-1], state()['purchases'][-1]))
# ---- stock adjustments
for direction in ['add', 'remove']:
    s_before = state()
    ok(inv.post({'action': 'stock_adjustment', 'product_id': 3, 'quantity': 1.25, 'direction': direction, 'reason': 'count'}, page='?page=inventory'), f'adjust {direction}')
    mid = c.execute("select max(id) from stock_movements where reference_type='adjustment'").fetchone()[0]
    ok(a.post({'action': 'delete_stock_adjustment', 'movement_id': mid, 'reason': 'wrong'}, page=P), f'delete {direction} adjustment')
    st = state(); R.check(st['products'] == s_before['products'], f'{direction} adjustment reversed')
bad(a.post({'action': 'delete_stock_adjustment', 'movement_id': c.execute("select id from stock_movements where reference_type='sale' limit 1").fetchone()[0], 'reason': 'x'}, page=P), 'sale movements cannot be deleted as adjustments', 'Only manual stock adjustments')
# ---- cash entries and closings
ok(cash.post({'action': 'save_cash_movement', 'movement_date': today, 'movement_type': 'owner_drawing', 'amount': 200, 'reason': 'x'}, page='?page=cashbook'), 'cash entry') if not c.execute('select count(*) from cash_closings where closing_date=?', (today,)).fetchone()[0] else ok(a.post({'action': 'save_cash_movement', 'movement_date': today, 'movement_type': 'owner_drawing', 'amount': 200, 'reason': 'x'}, page='?page=cashbook'), 'cash entry')
cm = c.execute('select max(id) from cash_movements').fetchone()[0]
ok(a.post({'action': 'update_cash_movement', 'movement_id': cm, 'movement_type': 'bank_deposit', 'amount': 250, 'description': 'DBBL'}, page=P), 'edit cash entry')
R.check(tuple(c.execute('select movement_type,amount,reason from cash_movements where id=?', (cm,)).fetchone()) == ('bank_deposit', 250.0, 'DBBL'), 'cash entry edited')
ok(a.post({'action': 'delete_cash_movement', 'movement_id': cm, 'reason': 'x'}, page=P), 'delete cash entry')
R.check(c.execute('select count(*) from cash_movements where id=?', (cm,)).fetchone()[0] == 0, 'cash entry deleted')
ok(a.post({'action': 'save_cash_close', 'closing_date': today, 'opening_cash': 0, 'counted_cash': 0}, page='?page=cashbook'), 'close day')
ok(a.post({'action': 'delete_cash_closing', 'closing_date': today, 'reason': 'Counted wrong'}, page=P), 'reopen day')
R.check(c.execute('select count(*) from cash_closings where closing_date=?', (today,)).fetchone()[0] == 0, 'day reopened')
# ---- categories, suppliers, customers, products
ok(a.post({'action': 'save_category', 'category_name': 'Temp Cat'}, page='?page=products'), 'add category')
tc = c.execute("select id from categories where name='Temp Cat'").fetchone()[0]
ok(a.post({'action': 'update_category', 'category_id': tc, 'name': 'Temp Category'}, page=P), 'rename category')
ok(a.post({'action': 'delete_category', 'category_id': tc, 'reason': 'unused'}, page=P), 'delete empty category')
bad(a.post({'action': 'delete_category', 'category_id': 1, 'reason': 'x'}, page=P), 'non-empty category refused', 'still has')
ok(a.post({'action': 'update_supplier', 'supplier_id': 1, 'name': 'Rahman Traders Ltd', 'phone': '017', 'address': '', 'notes': ''}, page=P), 'edit supplier')
R.check(c.execute("select count(*) from purchases where supplier_name='Rahman Traders Ltd'").fetchone()[0] >= 1, 'supplier rename shown on purchases')
bad(a.post({'action': 'delete_supplier', 'supplier_id': 1, 'reason': 'x'}, page=P), 'supplier with purchases refused', 'cannot be deleted')
a.post({'action': 'save_supplier', 'name': 'Typo Supplier', 'phone': '', 'address': '', 'notes': ''}, page='?page=purchases')
ts = c.execute("select id from suppliers where name='Typo Supplier'").fetchone()[0]
ok(a.post({'action': 'delete_supplier', 'supplier_id': ts, 'reason': 'typo'}, page=P), 'delete unused supplier')
ok(a.post({'action': 'rename_customer', 'customer_key': 'Salma Begum|01912345678', 'new_name': 'Salma Akter', 'new_phone': '01912345678'}, page=P), 'rename customer')
R.check(c.execute("select count(*) from sales where customer_name='Salma Begum'").fetchone()[0] == 0 and c.execute("select count(*) from sales where customer_name='Salma Akter'").fetchone()[0] >= 2, 'customer renamed on all invoices')
ok(a.post({'action': 'delete_product', 'product_id': 5}, page='?page=products'), 'archive product')
R.check('Archived products' in a.get('?page=products').text, 'archived list shown')
ok(a.post({'action': 'restore_product', 'product_id': 5}, page=P), 'restore product')
R.check(c.execute('select active from products where id=5').fetchone()[0] == 1, 'product active again')
# ---- deleted records page + log
r = a.get('?page=deleted'); R.check(all(t in r.text for t in ['Sale', 'Purchase', 'Customer collection', 'Supplier payment', 'Customer return', 'Supplier return', 'Stock adjustment', 'Cash entry', 'Cash closing', 'Category', 'Supplier']), 'deleted records page lists every type')
R.check(c.execute("select count(*) from activity_log where username='admin' and (event like '%deleted%' or event like '%reopened%')").fetchone()[0] >= 11, 'every delete logged')
R.check(cash.get('?page=deleted').url.endswith('page=dashboard'), 'cashier cannot open deleted records')
for pg in ['dashboard', 'sales', 'customers', 'purchases', 'returns', 'inventory', 'cashbook', 'products', 'expenses', 'deleted', 'staff', 'health', 'reports']:
    r = a.get('?page=' + pg); R.check(r.status_code == 200 and 'Fatal' not in r.text and 'Warning' not in r.text, f'admin page {pg} renders')
R.check(c.execute('pragma integrity_check').fetchone()[0] == 'ok', 'database integrity ok')
R.check('Every invoice balances' in a.get('?page=health').text or c.execute("select count(*) from sales where abs(paid+due-total)>0.01").fetchone()[0] == 1, 'no new unbalanced invoices')
R.check(not php_errors(PORT), 'no PHP warnings', php_errors(PORT)[:3]); stop(PORT)
raise SystemExit(0 if R.summary('Edit/delete corrections') else 1)
