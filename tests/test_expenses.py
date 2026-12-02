"""Expense edit/delete (admin only, archived, logged), owner-paid expenses excluded from cash, and 8.0 -> 8.1 upgrade."""
import re, datetime, glob, shutil, sqlite3, subprocess, os
from harness import *
R = Results(); PORT = 8087
# --- create a schema-8 database with the previous release (8.0.1), then upgrade it with this code ---
old_code = '/home/claude/dist/rayans-grocery-phase8'
if os.path.isdir(old_code):
    d8, base8 = start(PORT, code=old_code); a8 = admin(base8)
    a8.post({'action': 'save_expense', 'category': 'Other', 'description': 'rack', 'amount': 160000, 'payment_method': 'cash', 'expense_date': datetime.date.today().isoformat(), 'note': ''}, page='?page=expenses')
    stop(PORT); shutil.copy(d8 + '/storage/rayan_grocery.sqlite', '/tmp/schema8.sqlite')
    R.check(sqlite3.connect('/tmp/schema8.sqlite').execute('pragma user_version').fetchone()[0] == 8, 'made a schema-8 database')
    d, base = start(PORT, db_src='/tmp/schema8.sqlite')
    a = App(base); r = a.login('admin', 'OwnerPass2026!')
    c = db(d)
    R.check(c.execute('pragma user_version').fetchone()[0] == 11, '8.0 database upgraded to schema 11')
    R.check(len(glob.glob(d + '/storage/backups/pre-upgrade-v11-*.sqlite')) == 1, 'pre-upgrade backup before 8.1 upgrade')
    R.check(c.execute("select count(*) from expenses where description='rack'").fetchone()[0] == 1, 'existing expenses kept')
else:
    d, base = start(PORT); a = admin(base); c = db(d)
today = (datetime.datetime.now(datetime.timezone(datetime.timedelta(hours=6)))).date().isoformat()
cash = App(base); cash.login('cashier1', 'Cashier123!')
cash.post({'action': 'save_expense', 'category': 'Transport', 'description': 'van vara', 'amount': 100, 'payment_method': 'cash', 'expense_date': today, 'note': ''}, page='?page=expenses')
rack = c.execute("select id from expenses order by amount desc limit 1").fetchone()[0]
van = c.execute("select id from expenses where description='van vara'").fetchone()[0]
# cashier sees no edit/delete and cannot do it by form
r = cash.get('?page=expenses'); R.check('value="delete_expense"' not in r.text and 'ask an administrator' in r.text, 'cashier has no edit/delete buttons')
for act in ['update_expense', 'delete_expense']:
    r = cash.post({'action': act, 'expense_id': van, 'reason': 'x', 'category': 'Other', 'description': 'x', 'amount': 1, 'payment_method': 'cash', 'expense_date': today}, allow_redirects=False)
    R.check(r.status_code == 403, f'cashier refused {act}')
r = a.get('?page=expenses'); R.check(r.text.count('>Delete</button>') >= 2 and 'Paid by owner (not from shop cash)' in r.text, 'admin sees edit/delete and owner-paid option')
r = a.get(f'?page=expenses&edit={rack}'); R.check('Edit expense #' in r.text and 'value="160000' in r.text, 'edit form prefilled')
# cash closing before: includes rack 160000 as cash
def expected():
    t = a.get(f'?page=cashbook&date={today}').text
    m = re.search(r'Cash expenses</span><b>৳([\d,\.]+)', t); return float(m.group(1).replace(',', '')) if m else None
before = expected()
r = a.post({'action': 'update_expense', 'expense_id': rack, 'category': 'Shop setup & equipment', 'description': 'rack', 'amount': 160000, 'payment_method': 'owner', 'expense_date': today, 'note': 'paid by owner'}, page='?page=expenses')
R.check('Expense updated' in r.text, 'admin edits expense', re.findall(r'alert (?:error|success)">([^<]*)', r.text))
after = expected()
R.check(before is not None and abs(before - after - 160000) < 0.01, 'owner-paid expense removed from cash closing', (before, after))
R.check(tuple(c.execute('select payment_method,category from expenses where id=?', (rack,)).fetchone()) == ('owner', 'Shop setup & equipment'), 'edit saved')
R.check(c.execute("select count(*) from activity_log where event like 'Expense #%edited%method Cash → Paid by owner%'").fetchone()[0] == 1, 'edit logged with old → new')
pnl = a.get(f'?page=reports&from={today}&to={today}').text
R.check('paid by the owner personally' in pnl and '160,000.00' in pnl, 'reports still count owner-paid expense as expense, shown separately in cash summary')
# delete needs reason; deleted row archived
r = a.post({'action': 'delete_expense', 'expense_id': van, 'reason': ''}, page='?page=expenses'); R.check('Give a reason' in r.text, 'delete needs a reason')
r = a.post({'action': 'delete_expense', 'expense_id': van, 'reason': 'Entered twice'}, page='?page=expenses')
R.check('deleted' in r.text and c.execute('select count(*) from expenses where id=?', (van,)).fetchone()[0] == 0, 'expense deleted')
R.check(tuple(c.execute("select reason, amount from deleted_expenses where original_id=?", (van,)).fetchone()) == ('Entered twice', 100.0), 'deleted expense archived with reason')
R.check('Deleted expenses' in a.get('?page=expenses').text, 'deleted list shown')
R.check(c.execute("select count(*) from activity_log where event like 'Expense deleted: van vara%Entered twice'").fetchone()[0] == 1, 'delete logged')
r = a.post({'action': 'delete_expense', 'expense_id': van, 'reason': 'again'}, page='?page=expenses'); R.check('not found' in r.text, 'double delete handled')
# closed day warning
a.post({'action': 'save_cash_close', 'closing_date': today, 'opening_cash': 0, 'counted_cash': 0}, page='?page=cashbook')
r = a.post({'action': 'save_expense', 'category': 'Other', 'description': 'coke', 'amount': 120, 'payment_method': 'cash', 'expense_date': today, 'note': ''}, page='?page=expenses')
R.check('already closed' in r.text, 'warns when expense changes a closed cash day')
R.check(not php_errors(PORT), 'no PHP warnings', php_errors(PORT)[:3]); stop(PORT)
raise SystemExit(0 if R.summary('Expenses edit/delete & owner-paid') else 1)
