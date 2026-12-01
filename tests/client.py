import re, requests

class App:
    def __init__(self, base):
        self.base = base.rstrip('/')
        self.s = requests.Session()
        self.s.trust_env = False  # localhost only, never use the proxy
    def get(self, query='', **kw):
        return self.s.get(self.base + '/' + query, allow_redirects=kw.pop('allow_redirects', True), timeout=20, **kw)
    def csrf(self, page='?page=login'):
        r = self.get(page)
        m = re.search(r'name="csrf" value="([0-9a-f]+)"', r.text)
        return m.group(1) if m else ''
    def post(self, data, files=None, page='?page=dashboard', allow_redirects=True, token=None):
        d = dict(data)
        d.setdefault('csrf', token if token is not None else self.csrf(page))
        return self.s.post(self.base + '/', data=d, files=files, allow_redirects=allow_redirects, timeout=30)
    def login(self, user, pw):
        tok = self.csrf('?page=login')
        return self.post({'action': 'login', 'username': user, 'password': pw}, token=tok)
