"""Products import: order-website JSON (via URL), CSV file, matching on re-import, permissions, nothing saved before Import."""
import json, threading, re, sys, os
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from harness import *

MOCK = 8098; PORT = 8092
ITEMS = [   # same shape as rayans-grocery.pages.dev/api/products
    {"id": "A01", "category": "Snacks", "name_en": "Potato Crackers (Bombay)", "name_bn": "পটেটো ক্র্যাকার্স", "size": "regular", "price": 10, "weight_kg": 0.01, "stock": "yes", "max_qty": 10, "price_ok": "no", "image": ""},
    {"id": "A15", "category": "snacks", "name_en": "Ruchi Chanachur (BBQ)", "name_bn": "রুচি চানাচুর", "size": "500 gm", "price": 150, "weight_kg": 0.5, "stock": "yes", "max_qty": 10, "price_ok": "no", "image": ""},
    {"id": "B08", "category": "Biscuits & Cakes", "name_en": "Lexus (Funtustic)", "name_bn": "লেক্সাস", "size": "বড়", "price": 100, "weight_kg": 0.2, "stock": "yes", "max_qty": 10, "price_ok": "no", "image": ""},
    {"id": "E02", "category": "Oil, Spices & Staples", "name_en": "Fresh Cooking Oil", "name_bn": "ফ্রেশ তেল", "size": "1L", "price": 190, "weight_kg": 1, "stock": "yes", "max_qty": 5, "price_ok": "no", "image": ""},
    {"id": "E28", "category": "Oil, Spices & Staples", "name_en": "Tomato Ketchup", "name_bn": "টমেটো কেচাপ", "size": "Bottle", "price": 180, "weight_kg": 0.5, "stock": "no", "max_qty": 5, "price_ok": "no", "image": ""},
    {"id": "H02", "category": "Baby & Party", "name_en": "Twinkle Baby Diapers", "name_bn": "ডায়াপার", "size": "Large pack", "price": 650, "weight_kg": 1, "stock": "yes", "max_qty": 5, "price_ok": "no", "image": ""},
    {"id": "A15", "category": "Snacks", "name_en": "Duplicate code", "name_bn": "", "size": "", "price": 1, "weight_kg": 0, "stock": "yes", "max_qty": 1, "price_ok": "no", "image": ""},
    {"id": "Z01", "category": "Snacks", "name_en": "", "name_bn": "", "size": "", "price": 5, "weight_kg": 0, "stock": "yes", "max_qty": 1, "price_ok": "no", "image": ""},
]
state = {'items': ITEMS}
class Mock(BaseHTTPRequestHandler):
    def log_message(self, *a): pass
    def do_GET(self):
        b = json.dumps(state['items'], ensure_ascii=False).encode()
        self.send_response(200 if self.path == '/api/products' else 404); self.send_header('Content-Type', 'application/json; charset=utf-8')
        self.send_header('Content-Length', str(len(b))); self.end_headers(); self.wfile.write(b)
srv = ThreadingHTTPServer(('127.0.0.1', MOCK), Mock); threading.Thread(target=srv.serve_forever, daemon=True).start()
URL = f'http://127.0.0.1:{MOCK}/api/products'

R = Results()
d, base = start(PORT, env={'RG_ALLOW_HTTP_SHEETS': '1'})
a = admin(base)
cash = App(base); cash.login('cashier1', 'Cashier123!')
inv = App(base); inv.login('store1', 'Store1234!')
c = db(d)
def msg(r): return ' | '.join(re.findall(r'alert (?:error|success|warning[^"]*)">([^<]*)', r.text))
n0 = c.execute('select count(*) from products').fetchone()[0]

# permissions
for name, cl in (('cashier', cash), ('inventory', inv)):
    r = cl.get('?page=import'); R.check('page=import' not in r.url, f'{name} cannot open import')
    r = cl.post({'action': 'import_check', 'source': 'url', 'url': URL}, page='?page=products'); R.check('products read' not in r.text and 'page=import' not in r.url, f'{name} cannot read a list')
r = a.get('?page=products'); R.check('page=import' in r.text and 'Import products' in r.text, 'Import button on Products')

# step 1: read; nothing saved
r = a.post({'action': 'import_check', 'source': 'url', 'url': URL}, page='?page=import')
R.check('8 products read' in r.text, 'list read', msg(r))
R.check(c.execute('select count(*) from products').fetchone()[0] == n0, 'nothing saved before Import')
R.check('Ruchi Chanachur (BBQ) 500 gm' in r.text and 'Lexus (Funtustic) Large' in r.text and 'Fresh Cooking Oil 1L' in r.text, 'names include the size (বড় → Large)')
R.check('Potato Crackers (Bombay)</b>' in r.text, '"regular" size not added to the name')
R.check('same code A15 as line 2' in r.text and 'no product name' in r.text, 'duplicate code and empty name skipped with reason')
R.check('no buying price' in r.text, 'buying-price warning shown')
r = a.post({'action': 'import_cancel'}, page='?page=import'); R.check('Nothing was changed' in r.text and c.execute('select count(*) from products').fetchone()[0] == n0, 'cancel changes nothing')

# step 2: import
a.post({'action': 'import_check', 'source': 'url', 'url': URL}, page='?page=import')
r = a.post({'action': 'import_commit', 'update_existing': '1', 'opening_stock': '0'}, page='?page=import')
R.check('6 added' in r.text and '2 skipped' in r.text and 'page=stockcount' in r.url and 'type the stock' in r.text, 'import result, then the stock count page', msg(r))
rows = {x['sku']: x for x in c.execute("select p.*, c.name cat from products p left join categories c on c.id=p.category_id where sku in ('A01','A15','B08','E02','E28','H02')")}
R.check(len(rows) == 6, 'six products stored')
R.check(rows['A15']['cat'].lower() == 'snacks' and rows['A01']['category_id'] == rows['A15']['category_id'], '"Snacks" and "snacks" share one category')
R.check(rows['E02']['selling_price'] == 190 and rows['E02']['purchase_price'] == 0 and rows['E02']['stock_qty'] == 0, 'price stored, buy price and stock 0')
R.check(rows['E28']['unit'] == 'bottle' and rows['H02']['unit'] == 'packet' and rows['E02']['unit'] == 'piece', 'units guessed from size')
R.check('বাংলা: ফ্রেশ তেল' in rows['E02']['notes'] and 'Out of stock' in rows['E28']['notes'], 'Bangla name and availability kept in notes')
R.check(c.execute("select count(*) from activity_log where event like 'Products imported:%'").fetchone()[0] == 1, 'import logged')
r = a.get('?page=sales'); R.check('Fresh Cooking Oil 1L' not in r.text, 'not at the checkout while stock is 0')
ids = {x['sku']: x['id'] for x in c.execute("select id, sku from products where sku in ('E02','A01','B08')")}
r = inv.get('?page=stockcount&only=zero'); R.check('Fresh Cooking Oil 1L' in r.text, 'inventory staff see the stock count list')
r = inv.post({'action': 'save_stock_count', 'only': 'zero', f'count[{ids["E02"]}]': '10', f'count[{ids["A01"]}]': '24', f'count[{ids["B08"]}]': '-3'}, page='?page=stockcount')
R.check('2 product(s) updated' in r.text and 'Not a valid number' in r.text, 'stock count saved, bad value reported', msg(r))
R.check(c.execute("select stock_qty from products where id=?", (ids['E02'],)).fetchone()[0] == 10 and c.execute("select coalesce(sum(quantity_remaining),0) from product_batches where product_id=?", (ids['E02'],)).fetchone()[0] == 10, 'stock and batches in step')
r = inv.post({'action': 'save_stock_count', f'count[{ids["E02"]}]': '7'}, page='?page=stockcount')
R.check(c.execute("select stock_qty from products where id=?", (ids['E02'],)).fetchone()[0] == 7 and c.execute("select coalesce(sum(quantity_remaining),0) from product_batches where product_id=?", (ids['E02'],)).fetchone()[0] == 7, 'counting down consumes batches')
r = cash.post({'action': 'save_stock_count', f'count[{ids["E02"]}]': '99'}, page='?page=dashboard'); R.check(c.execute("select stock_qty from products where id=?", (ids['E02'],)).fetchone()[0] == 7, 'cashier cannot count stock')
r = a.get('?page=sales'); R.check('Fresh Cooking Oil 1L' in r.text, 'counted products appear at the POS checkout')
c.execute("update products set stock_qty=12 where sku='E02'"); c.execute("update product_batches set quantity_remaining=12 where product_id=? and quantity_remaining>0", (ids['E02'],)); c.commit()

# re-import after a price change on the website: updates, never duplicates, keeps stock
state['items'] = [dict(x, price=200) if x['id'] == 'E02' else x for x in ITEMS]
r = a.post({'action': 'import_check', 'source': 'url', 'url': URL}, page='?page=import')
R.check('price 190.00 → 200.00' in r.text, 'preview shows the price change')
r = a.post({'action': 'import_commit', 'update_existing': '1', 'opening_stock': '0'}, page='?page=import')
R.check('0 added, 1 updated, 5 already up to date' in r.text, 're-import result', msg(r))
e2 = c.execute("select selling_price, stock_qty, (select count(*) from products where sku='E02') n from products where sku='E02'").fetchone()
R.check(tuple(e2) == (200, 12, 1), 'price updated, stock kept, no duplicate', tuple(e2))

# CSV file (another program), with opening stock
csv = 'Product Name,Category,Unit,Selling Price,Purchase Price,Stock,Barcode\r\nBasmati Rice Special,Rice,kg,78,70,25,\r\nSugar 1kg,Staples,pcs,"135",120,,8901234567890\r\nBad price,Other,pcs,abc,,,\r\n'
r = a.post({'action': 'import_check', 'source': 'file'}, page='?page=import', files={'import_file': ('items.csv', csv.encode(), 'text/csv')})
R.check('3 products read' in r.text and 'a price is not a number' in r.text, 'CSV read with a bad row flagged', msg(r))
r = a.post({'action': 'import_commit', 'update_existing': '1', 'opening_stock': '5'}, page='?page=import')
rice = c.execute("select unit, selling_price, purchase_price, stock_qty from products where name='Basmati Rice Special'").fetchone()
sugar = c.execute("select unit, stock_qty, barcode from products where name='Sugar 1kg'").fetchone()
R.check(rice and tuple(rice) == ('kg', 78, 70, 25), 'CSV row with its own stock', rice and tuple(rice))
R.check(sugar and tuple(sugar) == ('piece', 5, '8901234567890'), 'opening stock used when the file has none; barcode kept', sugar and tuple(sugar))
R.check(c.execute("select count(*) from product_batches where product_id=(select id from products where name='Basmati Rice Special')").fetchone()[0] == 1, 'opening stock batch made')
r = a.post({'action': 'import_check', 'source': 'file'}, page='?page=import', files={'import_file': ('items.xlsx', b'PK\x03\x04', 'application/octet-stream')})
R.check('Save As' in r.text, 'Excel file: told to save as CSV')
r = a.post({'action': 'import_check', 'source': 'url', 'url': 'ftp://x'}, page='?page=import'); R.check('https://' in r.text, 'bad address refused')
r = a.post({'action': 'import_commit'}, page='?page=import'); R.check('Read the list again' in r.text, 'import without reading refused')
R.check(not php_errors(PORT), 'no PHP warnings', php_errors(PORT)[:3])
stop(PORT); srv.shutdown()
R.summary('Products import')
