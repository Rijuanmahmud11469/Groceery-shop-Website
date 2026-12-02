"""Backup download, restore (valid / invalid / older version) and fresh install."""
import re, glob, os, json
from harness import *
R = Results(); PORT = 8085
d, base = start(PORT)
a = admin(base)
r = a.post({'action': 'manual_backup'}, page='?page=backups')
R.check(r.content[:16] == b'SQLite format 3\x00' and 'attachment' in r.headers.get('Content-Disposition', ''), 'manual backup downloads a database')
open('/tmp/dl.sqlite', 'wb').write(r.content)
import sqlite3; R.check(sqlite3.connect('/tmp/dl.sqlite').execute('pragma integrity_check').fetchone()[0] == 'ok', 'downloaded backup is intact')
R.check(len(glob.glob(d + '/storage/backups/auto-*.sqlite')) == 1, 'daily automatic snapshot created')
r = a.get('?page=backups'); R.check('Last downloaded backup' in r.text and 'Never' not in r.text.split('Last downloaded backup')[1][:300], 'backup page shows last download')
fname = os.path.basename(glob.glob(d + '/storage/backups/manual-*.sqlite')[0])
r = a.get(f'?action=download_backup_file&file={fname}'); R.check(r.content[:6] == b'SQLite', 'download listed backup file')
r = a.get('?action=download_backup_file&file=../rayan_grocery.sqlite'); R.check(r.content[:6] != b'SQLite', 'path traversal refused')
# make a change after the backup, then restore
a.post({'action': 'save_supplier', 'name': 'After Backup Ltd', 'phone': '', 'address': '', 'notes': ''}, page='?page=purchases')
R.check(db(d).execute("select count(*) from suppliers where name='After Backup Ltd'").fetchone()[0] == 1, 'change made after backup')
# invalid file
open('/tmp/bad.sqlite', 'wb').write(b'not a database' * 100)
r = a.s.post(base + '/', data={'action': 'restore_backup', 'csrf': a.csrf('?page=backups')}, files={'backup_file': ('bad.sqlite', open('/tmp/bad.sqlite', 'rb'))})
R.check('not an SQLite database' in r.text, 'invalid restore refused')
R.check(db(d).execute("select count(*) from suppliers where name='After Backup Ltd'").fetchone()[0] == 1, 'invalid restore changed nothing')
# a non-shop SQLite file
c2 = sqlite3.connect('/tmp/other.sqlite'); c2.execute('create table if not exists x(a)'); c2.execute('insert into x values (1)'); c2.commit(); c2.close()
r = a.s.post(base + '/', data={'action': 'restore_backup', 'csrf': a.csrf('?page=backups')}, files={'backup_file': ('other.sqlite', open('/tmp/other.sqlite', 'rb'))})
R.check("not a Rayan's Grocery backup" in r.text or 'not a Rayan&#039;s Grocery backup' in r.text, 'foreign database refused')
# cashier cannot restore
cash = App(base); cash.login('cashier1', 'Cashier123!')
r = cash.s.post(base + '/', data={'action': 'restore_backup', 'csrf': cash.csrf()}, files={'backup_file': ('dl.sqlite', open('/tmp/dl.sqlite', 'rb'))}, allow_redirects=False)
R.check(r.status_code == 403, 'cashier cannot restore')
# valid restore
r = a.s.post(base + '/', data={'action': 'restore_backup', 'csrf': a.csrf('?page=backups')}, files={'backup_file': ('dl.sqlite', open('/tmp/dl.sqlite', 'rb'))})
R.check('Backup restored' in r.text and 'page=login' in r.url, 'restore succeeds and signs everyone out')
R.check(db(d).execute("select count(*) from suppliers where name='After Backup Ltd'").fetchone()[0] == 0, 'data returned to backup point')
R.check(len(glob.glob(d + '/storage/backups/before-restore-*.sqlite')) == 1, 'safety copy before restore')
safety = sqlite3.connect(glob.glob(d + '/storage/backups/before-restore-*.sqlite')[0])
R.check(safety.execute("select count(*) from suppliers where name='After Backup Ltd'").fetchone()[0] == 1, 'safety copy holds the replaced data')
r = cash.get('?page=sales'); R.check('page=login' in r.url, 'other sessions signed out after restore')
a2 = App(base); r = a2.login('admin', 'OwnerPass2026!'); R.check('page=login' not in r.url, 'sign in after restore')
R.check(db(d).execute("select count(*) from activity_log where event like 'Database restored%'").fetchone()[0] == 1, 'restore logged in restored database')
# restore an OLD Phase 7 backup -> auto-upgrade with pre-upgrade copy
r = a2.s.post(base + '/', data={'action': 'restore_backup', 'csrf': a2.csrf('?page=backups')}, files={'backup_file': ('p7.sqlite', open(ROOT + '/tests/baseline_phase7.sqlite', 'rb'))})
R.check('Backup restored' in r.text, 'Phase 7 backup can be restored', re.findall(r'alert error">([^<]*)', r.text))
a3 = App(base); r = a3.login('admin', 'ChangeMe123!'); R.check('page=account' in r.url, 'restored Phase 7 data upgraded on next request')
R.check(db(d).execute('pragma user_version').fetchone()[0] == 11, 'schema upgraded after restoring old backup')
R.check(len(glob.glob(d + '/storage/backups/pre-upgrade-v11-*.sqlite')) >= 2, 'pre-upgrade copy made again')
R.check(not php_errors(PORT), 'no PHP warnings', php_errors(PORT)[:3]); stop(PORT)
# ---------- fresh install ----------
PORT2 = 8086
d, base = start(PORT2, db_src=None)
f = App(base); r = f.get('?page=login'); R.check('First login: admin / ChangeMe123!' in r.text, 'fresh install shows default login hint')
r = f.login('admin', 'ChangeMe123!'); R.check('page=account' in r.url, 'fresh install forces password change')
r = f.post({'action': 'change_password', 'current_password': 'ChangeMe123!', 'new_password': 'ChangeMe123!', 'confirm_password': 'ChangeMe123!'}, page='?page=account')
R.check('other than the default' in r.text, 'cannot keep the default password')
f.post({'action': 'change_password', 'current_password': 'ChangeMe123!', 'new_password': 'FreshOwner#2026', 'confirm_password': 'FreshOwner#2026'}, page='?page=account')
r = f.post({'action': 'save_product', 'product_id': '', 'name': 'Egg (Farm)', 'sku': 'EGG-1', 'barcode': '', 'category_id': 6, 'unit': 'dozen', 'purchase_price': 120, 'selling_price': 140,
            'wholesale_price': 130, 'stock_qty': 10.5, 'min_stock': 2, 'expiry_date': '2026-12-20', 'notes': ''}, page='?page=products')
c = db(d)
R.check(c.execute("select count(*) from product_batches where source_type='opening' and quantity_remaining=10.5 and expiry_date='2026-12-20'").fetchone()[0] == 1, 'opening stock creates batch with expiry')
R.check(c.execute("select count(*) from stock_movements where movement_type='opening_in'").fetchone()[0] == 1, 'opening stock movement recorded')
R.check(c.execute('select count(*) from categories').fetchone()[0] == 14, 'default categories created')
r = f.post({'action': 'checkout', 'cart_json': json.dumps([{'id': 1, 'qty': 0.5}]), 'discount': 0, 'paid': 70, 'payment_method': 'cash', 'customer_name': '', 'customer_phone': '', 'sale_note': ''}, page='?page=sales')
R.check('page=invoice' in r.url and 'SERVED BY' in r.text and '70.00' in r.text, 'fresh install: sale and receipt')
R.check('@page{size:80mm 200mm' in r.text and 'width:80mm' in r.text, 'receipt uses 80 mm by default')
f.post({'action': 'save_print_settings', 'receipt_width': '58', 'receipt_margin_mm': 2, 'receipt_font_pt': 8, 'label_size': 'roll-38x25'}, page='?page=settings')
r = f.get(r.url.split('/')[-1]); R.check('@page{size:58mm 200mm' in r.text and 'font-size:8pt' in r.text, 'receipt switches to 58 mm / 8 pt')
R.check(not php_errors(PORT2), 'no PHP warnings (fresh)', php_errors(PORT2)[:3]); stop(PORT2)
raise SystemExit(0 if R.summary('Backup, restore & fresh install') else 1)
