"""v9: loans, reminders, Telegram alert, Google Sheets copy, web-mode scheduler, reason dialog."""
import json, re, datetime, threading, subprocess, os, glob
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from harness import *

MOCK = 8099; PORT = 8091
TOKEN = '123456789:' + 'A' * 35
got = {'tg': [], 'sheets': [], 'updates_calls': 0}

class Mock(BaseHTTPRequestHandler):
    def log_message(self, *a): pass
    def reply(self, code, obj, headers=None):
        b = json.dumps(obj).encode(); self.send_response(code)
        for k, v in (headers or {}).items(): self.send_header(k, v)
        self.send_header('Content-Type', 'application/json'); self.send_header('Content-Length', str(len(b))); self.end_headers(); self.wfile.write(b)
    def do_GET(self):
        if self.path.endswith('/getUpdates'):
            got['updates_calls'] += 1
            if TOKEN not in self.path: return self.reply(401, {'ok': False, 'description': 'Unauthorized'})
            return self.reply(200, {'ok': True, 'result': [{'update_id': 1, 'message': {'chat': {'id': 555, 'first_name': 'Rayan', 'type': 'private'}, 'text': '/start'}}]})
        if self.path == '/echo': return self.reply(200, {'ok': True})          # what Google serves after the 302
        if self.path == '/echo-bad': return self.reply(200, {'ok': False, 'error': 'Wrong secret.'})
        self.reply(404, {})
    def do_POST(self):
        body = self.rfile.read(int(self.headers.get('Content-Length', 0)))
        if self.path.endswith('/sendMessage'):
            got['tg'].append(json.loads(body)); return self.reply(200, {'ok': True, 'result': {}})
        if self.path in ('/sheets', '/sheets-bad'):
            got['sheets'].append(json.loads(body))
            # Like Google Apps Script: answer the POST with a redirect that must be fetched with GET
            return self.reply(302, {}, {'Location': '/echo' if self.path == '/sheets' else '/echo-bad'})
        if self.path in ('/echo', '/echo-bad'): return self.reply(405, {'error': 'POST followed redirect'})
        self.reply(404, {})

srv = ThreadingHTTPServer(('127.0.0.1', MOCK), Mock); threading.Thread(target=srv.serve_forever, daemon=True).start()
ENV = {'RG_TELEGRAM_API': f'http://127.0.0.1:{MOCK}', 'RG_ALLOW_HTTP_SHEETS': '1'}

R = Results()
d, base = start(PORT, today=True, env=ENV)
a = admin(base)
cash = App(base); cash.login('cashier1', 'Cashier123!')
inv = App(base); inv.login('store1', 'Store1234!')
c = db(d)
today = (datetime.datetime.utcnow() + datetime.timedelta(hours=6)).date()
iso = lambda x: x.isoformat()
def msg(r): return ' | '.join(re.findall(r'alert (?:error|success|warning[^"]*)">([^<]*)', r.text))
def ok(r, what): R.check('alert error' not in r.text and 'alert success' in r.text, what, msg(r)); return r
def bad(r, what, text): R.check(text in r.text, what, msg(r)); return r
P = '?page=dashboard'

# ---------------- permissions ----------------
for page, roles in {'loans': ['admin'], 'automation': ['admin'], 'reminders': ['admin', 'cashier']}.items():
    for name, cl in (('admin', a), ('cashier', cash), ('inventory', inv)):
        r = cl.get('?page=' + page)
        allowed = 'cannot open that page' not in r.text and f'page={page}' in r.url
        R.check(allowed == (name in roles), f'{name} {"can" if name in roles else "cannot"} open {page}')
for act in ('save_loan', 'record_loan_payment', 'delete_loan', 'save_automation', 'telegram_connect', 'run_automation_now', 'delete_reminder'):
    r = cash.post({'action': act}, page=P)
    R.check('not allowed' in r.text.lower() or 'cannot' in r.text.lower() or 'alert error' in r.text, f'cashier refused {act}', msg(r))
R.check(c.execute('select count(*) from loans').fetchone()[0] == 0, 'no loan created by refused actions')

# ---------------- loans ----------------
due1 = iso(today + datetime.timedelta(days=3))
bad(a.post({'action': 'save_loan', 'lender_name': 'Karim', 'principal': '-5', 'received_date': iso(today), 'received_method': 'cash', 'frequency': 'monthly'}, page='?page=loans'), 'negative loan refused', 'Enter the lender')
bad(a.post({'action': 'save_loan', 'lender_name': 'Karim', 'principal': '100', 'received_date': iso(today + datetime.timedelta(days=1)), 'received_method': 'cash', 'frequency': 'monthly'}, page='?page=loans'), 'future-dated loan refused', 'Enter the lender')
ok(a.post({'action': 'save_loan', 'lender_name': 'Karim bhai', 'lender_phone': '01712345678', 'principal': '10000', 'received_date': iso(today), 'received_method': 'cash',
           'instalment_amount': '2500', 'frequency': 'monthly', 'next_due_date': due1, 'notes': '0% interest'}, page='?page=loans'), 'cash loan recorded')
loan = c.execute('select * from loans').fetchone()
R.check(loan and loan['principal'] == 10000 and loan['next_due_date'] == due1 and loan['status'] == 'active', 'loan stored')
r = a.get('?page=cashbook&date=' + iso(today))
R.check('Loan received in cash' in r.text and '10,000.00' in r.text, 'loan cash appears in today\'s cash closing')
r = a.get('?page=loans')
R.check('wa.me/8801712345678' in r.text, 'lender WhatsApp link with 880 prefix')
R.check('৳7,500.00' not in r.text and '৳10,000.00' in r.text, 'balance shows 10,000 before payment')
bad(a.post({'action': 'record_loan_payment', 'loan_id': loan['id'], 'amount': '10000.01', 'payment_date': iso(today), 'method': 'cash'}, page='?page=loans'), 'overpayment refused', 'more than the remaining balance')
ok(a.post({'action': 'record_loan_payment', 'loan_id': loan['id'], 'amount': '2500', 'payment_date': iso(today), 'method': 'cash', 'note': 'kisti 1'}, page='?page=loans'), 'instalment paid')
loan2 = c.execute('select * from loans').fetchone()
def plus_month(s):
    y, m, dd = map(int, s.split('-')); m += 1
    if m == 13: y, m = y + 1, 1
    import calendar; return f'{y:04d}-{m:02d}-{min(dd, calendar.monthrange(y, m)[1]):02d}'
R.check(loan2['next_due_date'] == plus_month(due1), 'next due moved one month', loan2['next_due_date'])
r = a.get('?page=cashbook&date=' + iso(today)); R.check('Loan instalments paid in cash' in r.text and '2,500.00' in r.text, 'instalment in cash closing')
pid = c.execute('select id from loan_payments').fetchone()[0]
bad(a.post({'action': 'delete_loan', 'loan_id': loan['id'], 'reason': 'test'}, page='?page=loans'), 'loan with payments cannot be deleted', 'has payments')
bad(a.post({'action': 'delete_loan_payment', 'payment_id': pid, 'reason': ''}, page='?page=loans'), 'delete needs reason', 'Give a reason')
ok(a.post({'action': 'delete_loan_payment', 'payment_id': pid, 'reason': 'wrong amount'}, page='?page=loans'), 'payment deleted')
loan3 = c.execute('select * from loans').fetchone()
R.check(loan3['next_due_date'] == due1 and c.execute('select count(*) from loan_payments').fetchone()[0] == 0, 'due date restored after delete')
R.check(c.execute("select count(*) from deleted_records where record_type='Loan payment'").fetchone()[0] == 1, 'deleted payment archived')
ok(a.post({'action': 'save_loan', 'loan_id': loan['id'], 'lender_name': 'Karim Uddin', 'lender_phone': '01712345678', 'principal': '10000', 'received_date': iso(today), 'received_method': 'cash',
           'instalment_amount': '5000', 'frequency': 'monthly', 'next_due_date': due1}, page='?page=loans'), 'loan edited')
R.check(c.execute('select lender_name, instalment_amount from loans').fetchone()[:] == ('Karim Uddin', 5000), 'edit saved')
for i in range(2): ok(a.post({'action': 'record_loan_payment', 'loan_id': loan['id'], 'amount': '5000', 'payment_date': iso(today), 'method': 'bkash'}, page='?page=loans'), f'payment {i+1} of 2')
R.check(c.execute('select status from loans').fetchone()[0] == 'closed', 'loan closes when fully repaid')
bad(a.post({'action': 'save_loan', 'loan_id': loan['id'], 'lender_name': 'Karim Uddin', 'principal': '9000', 'received_date': iso(today), 'received_method': 'cash', 'frequency': 'monthly'}, page='?page=loans'), 'cannot reduce below repaid', 'cannot be less than')
# a second loan for the alert
ok(a.post({'action': 'save_loan', 'lender_name': 'BRAC', 'principal': '50000', 'received_date': iso(today - datetime.timedelta(days=40)), 'received_method': 'bank',
           'instalment_amount': '4500', 'frequency': 'monthly', 'next_due_date': iso(today + datetime.timedelta(days=1))}, page='?page=loans'), 'bank loan recorded')

# ---------------- reminders ----------------
ok(cash.post({'action': 'save_reminder', 'title': 'Shop rent', 'due_date': iso(today + datetime.timedelta(days=2)), 'repeat_every': 'monthly', 'notify_days_before': '5',
              'contact_name': 'Landlord', 'contact_phone': '+8801812345678', 'amount': '15000'}, page='?page=reminders'), 'cashier adds reminder')
ok(a.post({'action': 'save_reminder', 'title': 'Trade licence renewal', 'due_date': iso(today + datetime.timedelta(days=30)), 'repeat_every': 'yearly', 'notify_days_before': '3'}, page='?page=reminders'), 'admin adds far reminder')
bad(a.post({'action': 'save_reminder', 'title': '', 'due_date': 'x', 'repeat_every': 'none'}, page='?page=reminders'), 'invalid reminder refused', 'Enter a title')
r = cash.get('?page=reminders')
R.check('Shop rent' in r.text and 'wa.me/8801812345678' in r.text, 'reminder in attention list with WhatsApp')
R.check('BRAC' not in r.text, 'cashier does not see loans')
R.check('Trade licence renewal' in r.text.split('All reminders')[1] and 'Trade licence renewal' not in r.text.split('All reminders')[0], 'far reminder not in the coming-up list')
R.check('wa.me/' in r.text and 'Customers who owe us' in r.text, 'customer dues section')
r = a.get('?page=reminders'); R.check('BRAC' in r.text and 'Suppliers we owe' in r.text, 'admin sees loans and suppliers')
rid = c.execute("select id, due_date from reminders where title='Shop rent'").fetchone()
licence = c.execute("select id from reminders where title like 'Trade%'").fetchone()[0]
bad(cash.post({'action': 'save_reminder', 'reminder_id': licence, 'title': 'hack', 'due_date': iso(today), 'repeat_every': 'none'}, page='?page=reminders'), 'cashier cannot edit admin reminder', 'Only an administrator')
ok(cash.post({'action': 'reminder_done', 'reminder_id': rid['id']}, page='?page=reminders'), 'repeating reminder done')
R.check(c.execute('select due_date, status from reminders where id=?', (rid['id'],)).fetchone()[:] == (plus_month(rid['due_date']), 'active'), 'moved to next month')
ok(a.post({'action': 'delete_reminder', 'reminder_id': licence, 'reason': 'duplicate'}, page='?page=reminders'), 'admin deletes reminder')
R.check(c.execute("select count(*) from deleted_records where record_type='Reminder'").fetchone()[0] == 1, 'deleted reminder archived')
# month-end clamp
ok(a.post({'action': 'save_reminder', 'title': 'Month end', 'due_date': '2027-01-31', 'repeat_every': 'monthly', 'notify_days_before': '0'}, page='?page=reminders'), 'month-end reminder')
me = c.execute("select id from reminders where title='Month end'").fetchone()[0]
a.post({'action': 'reminder_done', 'reminder_id': me}, page='?page=reminders')
R.check(c.execute('select due_date from reminders where id=?', (me,)).fetchone()[0] == '2027-02-28', '31 Jan monthly -> 28 Feb')

# ---------------- dashboard ----------------
r = a.get(P); R.check('Needs attention' in r.text and 'Loan instalments' in r.text, 'dashboard attention panel')
r = cash.get(P); R.check('Needs attention' in r.text and 'Loan instalments' not in r.text, 'cashier attention panel without loans')
r = inv.get(P); R.check('Needs attention' not in r.text, 'inventory role has no reminders panel')

# ---------------- Telegram ----------------
bad(a.post({'action': 'save_automation', 'tg_token': 'abc'}, page='?page=automation'), 'bad token refused', 'does not look like a Telegram bot token')
bad(a.post({'action': 'telegram_connect', 'tg_token': '987654321:' + 'B' * 35}, page='?page=automation'), 'wrong token reported', 'did not accept the bot token')
ok(a.post({'action': 'telegram_connect', 'tg_token': TOKEN}, page='?page=automation'), 'telegram connected')
R.check(c.execute("select value from app_settings where key='tg_chat_id'").fetchone()[0] == '555' and got['tg'] and 'connected' in got['tg'][-1]['text'], 'chat id found and test sent')
r = a.get('?page=automation'); R.check(TOKEN not in r.text and 'Connected to Rayan' in r.text, 'token is masked on the page')
n0 = len(got['tg'])
c.execute('update products set min_stock=stock_qty+5 where id=(select min(id) from products where active=1)'); c.commit()
ok(a.post({'action': 'save_automation', 'tg_enabled': '1', 'alert_time': '00:00', 'alert_days': '7', 'expiry_days': '30', 'sheets_url': '', 'sheets_time': '21:30', 'tpl_customer': 'Hi {name}, you owe {amount} to {shop}', 'tpl_supplier': '', 'tpl_lender': '', 'tpl_reminder': ''}, page='?page=automation'), 'alerts switched on')
R.check(c.execute("select value from app_settings where key='tg_enabled'").fetchone()[0] == '1', 'enabled stored')
a.get(P)
R.check(len(got['tg']) == n0 + 1, 'dashboard (web mode) sent the due alert once', len(got['tg']) - n0)
digest = got['tg'][-1]['text'] if got['tg'] else ''
R.check('BRAC' in digest and 'Low stock' in digest and 'Shop rent' not in digest and 'Customers owe' in digest, 'digest content', digest[:300])
a.get(P); a.get(P); R.check(len(got['tg']) == n0 + 1, 'not sent twice the same day')
R.check(c.execute("select count(*) from automation_log where task='telegram' and status='ok'").fetchone()[0] >= 1, 'logged')
r = a.get('?page=reminders'); R.check('Hi ' in r.text or 'Hi%20' in r.text, 'edited customer template used in WhatsApp link')
R.check(c.execute("select value from app_settings where key='tpl_supplier'").fetchone()[0].startswith('আসসালামু'), 'empty template falls back to standard')
ok(a.post({'action': 'telegram_test'}, page='?page=automation'), 'test message')

# ---------------- Google Sheets ----------------
bad(a.post({'action': 'save_automation', 'sheets_url': 'ftp://x'}, page='?page=automation'), 'bad sheets url refused', 'should look like')
ok(a.post({'action': 'save_automation', 'tg_enabled': '1', 'alert_time': '00:00', 'sheets_enabled': '1', 'sheets_url': f'http://127.0.0.1:{MOCK}/sheets', 'sheets_time': '23:59'}, page='?page=automation'), 'sheets set up')
secret = c.execute("select value from app_settings where key='sheets_secret'").fetchone()[0]
R.check(len(secret) == 32, 'secret generated')
r = a.get('?page=automation'); R.check(f"const SECRET = &#039;{secret}&#039;" in r.text, 'script shown with secret filled in')
ok(a.post({'action': 'run_automation_now', 'what': 'sheets'}, page='?page=automation'), 'copy now (POST then 302 followed with GET)')
p = got['sheets'][-1] if got['sheets'] else {}
R.check(p.get('secret') == secret, 'secret sent')
sh = p.get('sheets', {})
R.check(all(k in sh for k in ('Products', 'Sales', 'Loans', 'Loan payments', 'Reminders', 'Summary', 'Cash closings')), 'all sheets present', list(sh))
R.check(sh.get('Loans', [[]])[0][:3] == ['lender_name', 'lender_phone', 'principal'], 'loan headers')
cells = [x for rows in sh.values() for row in rows for x in row]
bad_cells = [x for x in cells if isinstance(x, str) and x[:1] in ('=', '+', '-', '@')]
R.check(not bad_cells, 'no formula-like text cells', bad_cells[:5])
R.check(any(x == "'01712345678" for x in cells), 'phone kept as text')
R.check(c.execute("select value from app_settings where key='last_sheets_ok'").fetchone() is not None, 'last copy time stored')
c.execute("update app_settings set value=? where key='sheets_url'", (f'http://127.0.0.1:{MOCK}/sheets-bad',)); c.commit()
r = a.post({'action': 'run_automation_now', 'what': 'sheets'}, page='?page=automation')
bad(r, 'google error shown', 'Wrong secret')
c.execute("update app_settings set value=? where key='sheets_url'", (f'http://127.0.0.1:{MOCK}/sheets',)); c.commit()

# ---------------- CLI scheduler (what the desktop app runs) ----------------
env = {**os.environ, **ENV, 'RG_STORAGE_DIR': d + '/storage', 'RG_DESKTOP': '1'}
c.execute("update app_settings set value='00:00' where key='sheets_time'"); c.commit()
out = subprocess.run(['php', d + '/automation.php'], env=env, capture_output=True, text=True, timeout=60)
res = json.loads(out.stdout or '{}').get('results', {})
R.check(res.get('sheets') == 'ok' and 'digest' not in res, 'CLI runs the due copy, not the already-sent alert', out.stdout + out.stderr)
out = subprocess.run(['php', d + '/automation.php'], env=env, capture_output=True, text=True, timeout=60)
R.check(json.loads(out.stdout or '{}').get('results') in ({}, []), 'second CLI run does nothing', out.stdout)
r = a.get('automation.php'); R.check(r.status_code in (403, 404), 'automation.php not reachable over HTTP', r.status_code)

# ---------------- reason dialog / no prompt() ----------------
r = a.get('?page=expenses'); R.check('reasonDialog' in r.text and 'prompt(' not in r.text, 'delete uses the dialog, no prompt()')
R.check(not php_errors(PORT), 'no PHP warnings', php_errors(PORT)[:3])
stop(PORT); srv.shutdown()
R.summary('v9 loans, reminders & automation')
