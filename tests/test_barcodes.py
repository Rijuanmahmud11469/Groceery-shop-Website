"""Render the real label SVGs from the Barcode page and decode them from pixels.
EAN/UPC: OpenCV's barcode detector. Code 128: an independent scan-line decoder using reportlab's pattern table."""
import re, json, subprocess, html, os
import numpy as np, cv2
import reportlab.graphics.barcode.code128 as rl
from harness import *
R = Results(); PORT = 8084
d, base = start(PORT)
a = admin(base)
c = db(d)
def edit(pid, **kw):
    p = dict(c.execute('select * from products where id=?', (pid,)).fetchone()); p.update(kw)
    data = {'action': 'save_product', 'product_id': pid, 'name': p['name'], 'sku': p['sku'], 'barcode': p['barcode'], 'category_id': p['category_id'] or 0, 'unit': p['unit'],
            'purchase_price': p['purchase_price'], 'selling_price': p['selling_price'], 'wholesale_price': p['wholesale_price'], 'stock_qty': p['stock_qty'], 'min_stock': p['min_stock'],
            'expiry_date': p['expiry_date'] or '', 'notes': p['notes']}
    return a.post(data, page='?page=products')
r = edit(1, barcode='8941100500018'); R.check('check digit is wrong' in r.text, 'invalid EAN-13 rejected on save')
r = edit(1, barcode='8941100500019'); R.check('Product updated' in r.text, 'valid EAN-13 accepted')
r = edit(2, barcode='036000291452'); R.check('Product updated' in r.text, 'valid UPC-A accepted')
r = edit(3, barcode='96385074'); R.check('Product updated' in r.text, 'valid EAN-8 accepted')
r = edit(5, barcode='036000291452'); R.check('already used by' in r.text, 'duplicate barcode rejected')
r = a.post({'action': 'generate_barcodes'}, page='?page=barcode'); R.check('created for 1 product' in r.text, 'in-store barcode generated for product without one', re.findall(r'alert success">([^<]*)', r.text))
R.check(c.execute('select barcode from products where id=5').fetchone()[0] == '2000000000053', 'in-store EAN-13 value')
page = a.get('?page=barcode').text
tpls = re.findall(r'<div class="shelf-label" data-id="(\d+)">.*?(<svg.*?</svg>)<span>(.*?)</span>', page, re.S)
R.check(len(tpls) == 5, 'label template per product', len(tpls))
CODE128 = {''.join(str(ord(ch.lower()) - 96) for ch in v): k for k, v in rl._patterns.items()}
EAN_L = ['0001101','0011001','0010011','0111101','0100011','0110001','0101111','0111011','0110111','0001011']
def scan_modules(img):
    row = img[img.shape[0] // 2]
    bits = (row < 128).astype(int)
    runs = []; cur = bits[0]; n = 0
    for b in bits:
        if b == cur: n += 1
        else: runs.append((cur, n)); cur = b; n = 1
    runs.append((cur, n))
    runs = runs[1:-1]   # drop quiet zones
    unit = min(n for _, n in runs)
    return [max(1, round(n / unit)) for _, n in runs]
def decode128(widths):
    syms = []; i = 0
    while i < len(widths):
        if i + 7 == len(widths): syms.append(CODE128.get(''.join(map(str, widths[i:i + 7])))); break
        syms.append(CODE128.get(''.join(map(str, widths[i:i + 6])))); i += 6
    if None in syms or syms[-1] != 106: return None
    start, data, chk = syms[0], syms[1:-2], syms[-2]
    if (start + sum((i + 1) * v for i, v in enumerate(data))) % 103 != chk: return 'BAD-CHECKSUM'
    if start == 104: return ''.join(chr(v + 32) for v in data)
    if start == 105: return ''.join(f'{v:02d}' for v in data)
    return None
os.makedirs('/tmp/labels', exist_ok=True)
for pid, svg, text in tpls:
    text = html.unescape(text)
    w = int(re.search(r'viewBox="0 0 (\d+) 100"', svg).group(1))
    svg = re.sub(r'style="height:[^"]*"', f'width="{w*4}" height="160"', svg, count=1)
    open(f'/tmp/labels/{pid}.svg', 'w').write(svg)
    subprocess.run(['rsvg-convert', '-b', 'white', '-o', f'/tmp/labels/{pid}.png', f'/tmp/labels/{pid}.svg'], check=True)
    def render_at(px_per_module):
        sv = re.sub(r'width="\d+" height="160"', f'width="{int(w*px_per_module)}" height="{int(w*px_per_module*0.45)}"', svg, count=1)
        open(f'/tmp/labels/{pid}_t.svg', 'w').write(sv)
        subprocess.run(['rsvg-convert', '-b', 'white', '-o', f'/tmp/labels/{pid}_t.png', f'/tmp/labels/{pid}_t.svg'], check=True)
        return cv2.imread(f'/tmp/labels/{pid}_t.png')
    img = cv2.imread(f'/tmp/labels/{pid}.png', cv2.IMREAD_GRAYSCALE)
    pad = cv2.copyMakeBorder(img, 60, 60, 60, 60, cv2.BORDER_CONSTANT, value=255)
    sym = 'Code 128'
    if text.isdigit() and len(text) in (8, 12, 13):
        body = text[:-1]; chk = (10 - sum(int(ch) * (3 if i % 2 == 0 else 1) for i, ch in enumerate(reversed(body))) % 10) % 10
        if chk == int(text[-1]): sym = 'EAN/UPC'
    if sym == 'EAN/UPC':
        expect = ('0' + text) if len(text) == 12 else text
        hits = []
        for ppm in (1.5, 2, 2.5, 3, 4):
            im = cv2.copyMakeBorder(render_at(ppm), 60, 60, 60, 60, cv2.BORDER_CONSTANT, value=(255, 255, 255))
            res = cv2.barcode.BarcodeDetector().detectAndDecodeWithType(im)
            hits += [(ppm, g, t) for g, t in zip(res[1], res[2]) if g]
        R.check(any(g in (text, expect) for _, g, _ in hits), f'OpenCV decodes label {text}', hits)
        R.check(all(g in (text, expect) for _, g, _ in hits), f'OpenCV never misreads label {text}', hits)
        print(f'   {text}: decoded as {sorted({(g, t) for _, g, t in hits})} at {sorted({p for p, _, _ in hits})} px/module')
    else:
        got = decode128(scan_modules(img))
        R.check(got == text, f'Code 128 decodes label {text}', got)
# Phase 7 style invalid EAN stored in DB still prints (as Code 128) and is flagged
c.execute("update products set barcode='8941100500017' where id=4"); c.commit()
page = a.get('?page=barcode').text
R.check('wrong check digit' in page, 'labels page warns about stored invalid check digit')
m = re.search(r'<div class="shelf-label" data-id="4">.*?(<svg.*?</svg>)', page, re.S)
svg = m.group(1); w = int(re.search(r'viewBox="0 0 (\d+) 100"', svg).group(1))
svg = re.sub(r'style="height:[^"]*"', f'width="{w*4}" height="160"', svg, count=1); open('/tmp/labels/inv.svg', 'w').write(svg)
subprocess.run(['rsvg-convert', '-b', 'white', '-o', '/tmp/labels/inv.png', '/tmp/labels/inv.svg'], check=True)
R.check(decode128(scan_modules(cv2.imread('/tmp/labels/inv.png', cv2.IMREAD_GRAYSCALE))) == '8941100500017', 'invalid-EAN product prints as scannable Code 128 of the stored value')
# scanner lookup data on page
R.check('"barcode":"2000000000053"' in page, 'scan lookup includes generated barcode')
R.check(not php_errors(PORT), 'no PHP warnings', php_errors(PORT)[:3])
stop(PORT)
raise SystemExit(0 if R.summary('Barcodes') else 1)
