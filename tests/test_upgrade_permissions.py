"""Upgrade integrity + permission matrix + security tests."""
import re, sqlite3, subprocess, json
from harness import *
R = Results()
PORT = 8082
d, base = start(PORT)
a = admin(base)
# ---------- 1. Upgrade integrity ----------
old = sqlite3.connect(ROOT + '/tests/baseline_phase7.sqlite'); new = db(d)
for (t,) in old.execute("select name from sqlite_master where type='table' and name not like 'sqlite_%'"):
    cols = [c[1] for c in old.execute(f'pragma table_info({t})')]
    a_rows = old.execute(f'select {",".join(cols)} from {t} order by 1').fetchall()
    b_rows = [tuple(r) for r in new.execute(f'select {",".join(cols)} from {t} order by 1').fetchall()]
    if t in ('activity_log', 'backup_log', 'users'):   # these legitimately gain rows / change (sign-in, password, snapshot)
        R.check(b_rows[:len(a_rows)] == a_rows if t != 'users' else len(b_rows) == len(a_rows), f'upgrade keeps {t}')
    else:
        R.check(a_rows == b_rows, f'upgrade keeps all rows/values of {t}', f'{len(a_rows)} vs {len(b_rows)}')
R.check(new.execute('pragma user_version').fetchone()[0] == 10, 'schema version 10')
import glob
R.check(len(glob.glob(d + '/storage/backups/pre-upgrade-v10-*.sqlite')) == 1, 'pre-upgrade backup created')
R.check(new.execute("select count(*) from migration_history").fetchone()[0] == 1, 'migration history recorded')
R.check(new.execute("pragma integrity_check").fetchone()[0] == 'ok', 'integrity ok after upgrade')
# ---------- 2. Staff accounts from Phase 7 still work; create more ----------
cash = App(base); r = cash.login('cashier1', 'Cashier123!'); R.check('page=dashboard' in r.url or r.url.endswith('/'), 'phase7 cashier can sign in', r.url)
inv = App(base); r = inv.login('store1', 'Store1234!'); R.check('page=account' not in r.url, 'phase7 inventory user can sign in')
roles = {'admin': a, 'cashier': cash, 'inventory': inv}
# ---------- 3. Page permission matrix ----------
src = open(ROOT + '/includes/security.php').read()
def parse(name):
    block = src[src.index(f'const {name} = ['):]; block = block[:block.index('];')]
    out = {}
    for k, v in re.findall(r"'(\w+)'\s*=>\s*(ALL_ROLES|\[[^\]]*\])", block):
        out[k] = ['admin', 'cashier', 'inventory'] if v == 'ALL_ROLES' else re.findall(r"'(\w+)'", v)
    return out
pages, actions = parse('PAGE_PERMISSIONS'), parse('ACTION_PERMISSIONS')
R.check(len(pages) == 20 and len(actions) == 51, 'parsed matrix', f'{len(pages)} pages {len(actions)} actions')
for role, cl in roles.items():
    for pg, allowed in pages.items():
        r = cl.get('?page=' + pg)
        landed = r.url.split('?')[-1]
        ok = (('page=' + pg) in landed) if role in allowed else ('page=dashboard' in landed and 'cannot open that page' in r.text)
        R.check(ok, f'page {pg} as {role}', f'-> {landed}')
# ---------- 4. Action permission matrix (POST with token, harmless/invalid data) ----------
skip = {'logout'}
harmless = {'generate_barcodes': None}  # real side effect; tested separately
for role, cl in roles.items():
    tok = cl.csrf('?page=dashboard')
    for act, allowed in actions.items():
        if act in skip or act in harmless: continue
        method_get = act in ('send_due_whatsapp', 'export_report', 'backup', 'download_backup_file')
        if method_get:
            r = cl.get(f'?action={act}&file=nope.sqlite&name=x&phone=0', allow_redirects=False)
        else:
            r = cl.post({'action': act, 'user_id': '999999', 'product_id': '999999', 'sale_id': '999999'}, token=tok, allow_redirects=False)
        denied = r.status_code == 403
        R.check(denied == (role not in allowed), f'action {act} as {role}', f'status {r.status_code}')
# generate_barcodes: cashier denied, inventory allowed
r = cash.post({'action': 'generate_barcodes'}, token=cash.csrf(), allow_redirects=False); R.check(r.status_code == 403, 'cashier cannot generate barcodes')
# specific "denied changes nothing" checks
price_before = new.execute('select selling_price from products where id=1').fetchone()[0]
cash.post({'action': 'save_pricing', 'product_id': 1, 'selling_price': 1}, token=cash.csrf())
inv.post({'action': 'save_pricing', 'product_id': 1, 'selling_price': 1}, token=inv.csrf())
R.check(db(d).execute('select selling_price from products where id=1').fetchone()[0] == price_before, 'non-admins cannot change price via pricing')
# inventory edits product: prices must be kept
p = dict(db(d).execute('select * from products where id=1').fetchone())
r = inv.post({'action': 'save_product', 'product_id': 1, 'name': p['name'], 'sku': p['sku'], 'barcode': '', 'category_id': p['category_id'], 'unit': p['unit'],
              'purchase_price': 1, 'selling_price': 1, 'wholesale_price': 1, 'stock_qty': p['stock_qty'], 'min_stock': 3, 'expiry_date': '', 'notes': 'edited by store'}, token=inv.csrf('?page=products'))
p2 = dict(db(d).execute('select * from products where id=1').fetchone())
R.check(p2['selling_price'] == p['selling_price'] and p2['purchase_price'] == p['purchase_price'] and p2['min_stock'] == 3, 'inventory edit keeps prices, saves other fields')
R.check('Prices can only be changed by an administrator' in r.text, 'inventory told prices are locked')
# cashier cannot download DB even via backup link
r = cash.get('?action=backup', allow_redirects=False); R.check(r.status_code == 403 and b'SQLite' not in r.content, 'cashier cannot download database')
# ---------- 5. CSRF, method and file access ----------
r = a.s.post(base + '/', data={'action': 'save_settings', 'shop_name': 'Hacked'}, allow_redirects=False); R.check(r.status_code == 419, 'POST without CSRF token rejected', r.status_code)
r = a.get('?action=save_settings&shop_name=Hacked', allow_redirects=False); R.check(r.status_code == 405, 'GET on POST-only action rejected', r.status_code)
r = a.get('?action=stock_adjustment&product_id=1&quantity=5&direction=add&reason=x', allow_redirects=False); R.check(r.status_code == 405, 'GET stock adjustment rejected (Phase 7 accepted it)')
R.check(db(d).execute("select shop_name from settings").fetchone()[0] != 'Hacked', 'settings unchanged')
anon = App(base)
for path in ['storage/rayan_grocery.sqlite', 'storage/backups/', 'includes/security.php', 'router.php', 'README.md', 'storage/backups/' + glob.glob(d + '/storage/backups/*.sqlite')[0].split('/')[-1]]:
    r = anon.get(path); R.check(r.status_code == 404 and b'SQLite format' not in r.content, f'direct access blocked: {path}', r.status_code)
r = anon.get('assets/style.css'); R.check(r.status_code == 200 and 'sidebar' in r.text, 'assets still served')
r = anon.get('?page=reports'); R.check('page=login' in r.url, 'anonymous redirected to login')
r = anon.post({'action': 'checkout', 'cart_json': '[]'}, allow_redirects=False, token=anon.csrf()); R.check(r.status_code == 302 and 'login' in r.headers.get('Location', ''), 'anonymous action -> login')
r = a.post({'action': 'drop_everything'}, token=a.csrf(), allow_redirects=False); R.check(r.status_code == 403, 'unknown action refused')
# ---------- 6. Account controls ----------
tok = a.csrf('?page=staff')
r = a.post({'action': 'save_staff', 'username': 'rafi', 'password': 'short', 'role': 'cashier'}, token=tok); R.check('at least 10' in r.text, 'short staff password rejected')
r = a.post({'action': 'save_staff', 'username': 'rafi', 'password': 'TempPass123', 'role': 'cashier'}, token=tok); R.check('Staff account created' in r.text, 'staff created')
rafi = App(base); r = rafi.login('rafi', 'TempPass123'); R.check('page=account' in r.url, 'new staff forced to change password')
r = rafi.get('?page=sales'); R.check('page=account' in r.url, 'new staff blocked until password changed')
r = rafi.post({'action': 'change_password', 'current_password': 'TempPass123', 'new_password': 'RafiOwnPass1', 'confirm_password': 'RafiOwnPass1'}, token=rafi.csrf('?page=account'))
r = rafi.get('?page=sales'); R.check('page=sales' in r.url, 'staff can work after changing password')
rid = db(d).execute("select id from users where username='rafi'").fetchone()[0]
r = a.post({'action': 'update_staff', 'user_id': rid, 'role': 'cashier', 'active': '0'}, token=a.csrf('?page=staff')); R.check('updated' in r.text, 'deactivate staff')
r = rafi.get('?page=sales'); R.check('page=login' in r.url and 'not active' in r.text, 'deactivated user kicked out of live session')
r = App(base).login('rafi', 'RafiOwnPass1'); R.check('deactivated' in r.text, 'deactivated user cannot sign in')
R.check(db(d).execute("select count(*) from users where username='rafi'").fetchone()[0] == 1, 'deactivated account kept')
aid = db(d).execute("select id from users where username='admin'").fetchone()[0]
r = a.post({'action': 'update_staff', 'user_id': aid, 'role': 'cashier', 'active': '1'}, token=a.csrf('?page=staff')); R.check('cannot change your own role' in r.text, 'admin cannot demote self')
# role change takes effect immediately
cid = db(d).execute("select id from users where username='cashier1'").fetchone()[0]
a.post({'action': 'update_staff', 'user_id': cid, 'role': 'inventory', 'active': '1'}, token=a.csrf('?page=staff'))
r = cash.get('?page=sales'); R.check('page=dashboard' in r.url, 'role change applies to live session')
a.post({'action': 'update_staff', 'user_id': cid, 'role': 'cashier', 'active': '1'}, token=a.csrf('?page=staff'))
r = a.post({'action': 'reset_staff_password', 'user_id': cid, 'new_password': 'NewTemp12345'}, token=a.csrf('?page=staff')); R.check('Temporary password set' in r.text, 'admin reset password')
r = App(base).login('cashier1', 'NewTemp12345'); R.check('page=account' in r.url, 'reset password must be changed at sign-in')
# login lockout
x = App(base)
for i in range(5): x.login('store1', 'wrong-password')
r = x.login('store1', 'Store1234!'); R.check('Too many failed' in r.text, 'lockout after 5 failures (even with right password)')
R.check(db(d).execute("select count(*) from activity_log where event='Failed sign-in attempt' and username='store1'").fetchone()[0] >= 5, 'failed sign-ins logged')
# default-password hint hidden now
R.check('First login' not in App(base).get('?page=login').text, 'default password hint hidden once changed')
# audit: refused access logged with user
R.check(db(d).execute("select count(*) from activity_log where event like 'Access refused%' and username='cashier1'").fetchone()[0] > 0, 'refused access logged with username')
R.check(not php_errors(PORT), 'no PHP warnings', php_errors(PORT)[:3])
stop(PORT)
ok = R.summary('Upgrade, permissions & security')
raise SystemExit(0 if ok else 1)
