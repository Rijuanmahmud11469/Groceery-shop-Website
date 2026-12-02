import os, shutil, subprocess, time, sqlite3, socket
from client import App
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
def shift_to_today(path):
    import datetime
    c = sqlite3.connect(path)
    row = c.execute("select max(created_at) from sales").fetchone()[0]
    if not row: return
    seeded = (datetime.datetime.fromisoformat(row) + datetime.timedelta(hours=6)).date()
    today = (datetime.datetime.utcnow() + datetime.timedelta(hours=6)).date()
    n = (today - seeded).days
    if n == 0: return
    for (t,) in c.execute("select name from sqlite_master where type='table'").fetchall():
        cols = [r[1] for r in c.execute(f'pragma table_info({t})')]
        for col in ('created_at', 'expense_date', 'closing_date', 'expiry_date'):
            if col in cols: c.execute(f"update {t} set {col}=datetime({col}, '{n:+d} days') where {col} is not null" if col == 'created_at' else f"update {t} set {col}=date({col}, '{n:+d} days') where {col} is not null")
    c.commit(); c.close()

def start(port, db_src=os.path.join(ROOT, 'tests/baseline_phase7.sqlite'), code=ROOT, today=False, env=None):
    d = f'/tmp/p8_{port}'
    subprocess.run(['pkill', '-f', f'127.0.0.1:{port}'])
    shutil.rmtree(d, ignore_errors=True); shutil.copytree(code, d)
    os.makedirs(d + '/storage', exist_ok=True)
    if db_src:
        shutil.copy(db_src, d + '/storage/rayan_grocery.sqlite')
        if today: shift_to_today(d + '/storage/rayan_grocery.sqlite')
    log = open(f'/tmp/p8_{port}.log', 'w')
    subprocess.Popen(['php', '-S', f'127.0.0.1:{port}', 'router.php'], cwd=d, stdout=log, stderr=subprocess.STDOUT, env={**os.environ, **(env or {})})
    for _ in range(50):
        try: socket.create_connection(('127.0.0.1', port), 0.2).close(); break
        except OSError: time.sleep(0.1)
    return d, f'http://127.0.0.1:{port}'
def stop(port): subprocess.run(['pkill', '-f', f'127.0.0.1:{port}'])
def db(d): c = sqlite3.connect(d + '/storage/rayan_grocery.sqlite'); c.row_factory = sqlite3.Row; return c
def php_errors(port):
    return [l for l in open(f'/tmp/p8_{port}.log') if 'PHP ' in l and ('Warning' in l or 'Error' in l or 'Notice' in l or 'Deprecated' in l)]
def admin(base, pw='ChangeMe123!', new='OwnerPass2026!'):
    a = App(base); r = a.login('admin', pw)
    if 'page=account' in r.url and new:
        tok = a.csrf('?page=account')
        r = a.post({'action': 'change_password', 'current_password': pw, 'new_password': new, 'confirm_password': new}, token=tok)
        assert 'Password changed successfully' in r.text
    return a
class Results:
    def __init__(self): self.passed = 0; self.failed = []
    def check(self, cond, name, detail=''):
        if cond: self.passed += 1
        else: self.failed.append(f'{name} {detail}'); print('  FAIL:', name, detail)
    def summary(self, title):
        print(f'== {title}: {self.passed} passed, {len(self.failed)} failed')
        return not self.failed
