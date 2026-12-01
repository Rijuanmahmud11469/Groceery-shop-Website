# Rayan's Grocery: Phase 8 release notes (v8.0.0)

Phase 8 finishes staff security, makes daily cash closing accurate, and replaces text-only barcodes
with real scannable barcodes. It also fixes several Phase 6/7 bugs found while building and testing it.

**Automated tests: 346 checks, all passing** (see `tests/`). They ran against a copy of a Phase 7
database with realistic data. Hardware (scanner, thermal printer, label stock) still has to be
tested at the shop: see `PHASE8_ACCEPTANCE_CHECKLIST.md`.

---

## 1. Bugs fixed (important: read these)

| # | Phase 7 problem | Effect at the shop | Phase 8 |
|---|---|---|---|
| 1 | **A customer return set the invoice's paid and due to ৳0.** PHP sent the amounts to SQLite as text, and `MIN(paid, '35')` always returned `paid`. | After any return, that invoice lost its paid figure and **the customer's unpaid due disappeared from the due ledger**. | Fixed. Returns now cancel unpaid due first and refund only the rest. **Invoices already affected are listed under System health, where you can correct them** (see section 4). |
| 2 | Cash closing counted later due collections twice (in both "cash sales" and "collections"), ignored cash refunds, and counted a bKash collection on a cash invoice as cash. | Expected cash was wrong whenever a due was collected or a return refunded. On the test day Phase 7 showed **৳-800**; the correct figure was **৳-720**. | Rewritten, with every line shown on screen. Checked against a hand-calculated day containing 20+ mixed transactions. |
| 3 | Any signed-in user could reach almost every action by URL or form: cashiers could restore or download the whole database (including password hashes), change prices, adjust stock and so on. Only 3 pages were blocked. | Staff roles gave no real protection. | Server-side permission check on **every page and every action** (31 actions × 3 roles tested). Anything not listed is refused. |
| 4 | Stock adjustments, returns and manual backup had **no CSRF check**, and stock adjustments worked through a plain link (GET). | A malicious web page could trigger them in a signed-in browser. | Every state-changing action now requires a POST and a valid token. |
| 5 | The database file could be downloaded directly at `http://127.0.0.1:8080/storage/rayan_grocery.sqlite`. | Bypassed every role check. | `router.php` (used by the start scripts) and `.htaccess` rules block `storage/`, `includes/` and `tests/`. |
| 6 | After checkout the browser went to `?page=invoice%26id%3D5`, which showed the **dashboard**, not the invoice. | The cashier had to find the receipt manually. | Checkout goes straight to the printable receipt. |
| 7 | Dates mixed UTC (database), the server's time zone (XAMPP defaults to Europe/Berlin) and the PC's time zone. | Sales near midnight could land on the wrong day in reports and cash closing. Invoice numbers could collide, **making the sale fail**. | All business dates use Asia/Dhaka. Invoice, purchase and return numbers continue from the highest existing number, so they can't collide. |
| 8 | CSV exports began with the literal text `\xEF\xBB\xBF`. | Junk in the first cell; Bangla and ৳ could display wrongly in Excel. | A real UTF-8 byte-order mark is written. |
| 9 | Restoring from the Settings page skipped the safety copy and validation. | A bad file could replace the live database with no way back. | Both restore paths use one validated route: integrity check, safety copy, then replace. |
| 10 | Profit counted the cost of goods that customers had returned. | Gross profit was understated after returns. | Cost of goods sold and analytics are net of returns. |
| 11 | WhatsApp links used `017…` without the country code. | Messages opened to the wrong or an invalid number. | Numbers are converted to `+880…`. |
| 12 | Dashboard always said "MONDAY". | Cosmetic. | Shows the real day. |

## 2. New and changed features

### Staff security and audit (Priority 3)
- **Permission matrix**, enforced by the server and shown on the Staff page:
  - **Administrator:** everything.
  - **Cashier:** POS, customers and dues, WhatsApp reminders, customer returns, expenses, cash closing, cash in/out, barcode lookup and labels, read-only products.
  - **Inventory:** products (not prices), stock adjustments, purchases, supplier returns, barcodes and labels.
- **Prices are administrator-only.** Inventory staff can edit a product, but the server keeps its existing prices.
- **Acting user recorded** on sales, receipts, purchases, supplier payments, expenses, stock movements, batches, both kinds of return, cash closings and cash entries. Invoices show "Served by".
- **Activity log** records the person for every event: sign-ins, failed sign-ins, refused access, price changes (old → new), product edits (field by field), stock changes, returns, closings and corrections. You can filter it by person or by text.
- **Staff accounts:** change role, deactivate or reactivate (history is kept), and set a temporary password. New and reset passwords **must be changed at first sign-in**. You cannot demote or deactivate yourself, and the last active administrator can't be removed.
- **My account** page, where every user can change their own password (minimum 10 characters).
- **Sessions:** sign-out after 30 minutes idle or 12 hours. Cookies are HttpOnly and SameSite=Strict. Deactivation and role changes apply immediately, even to someone already signed in. Restoring a backup signs everyone out.
- **Login throttling:** 5 failures in 15 minutes locks that username for 15 minutes.
- **The default admin password is forced to change.** The login screen stops showing it once it has been changed.

### Cash and accounting (Priority 4)
- **Cash closing breakdown.** Opening cash, plus cash sales at checkout, cash due collections, supplier cash refunds and other cash in; minus cash expenses, cash supplier payments, customer cash refunds and other cash out; equals expected cash. A live over/short preview shows while you type the counted amount.
- **Opening cash carries forward** from the last counted closing.
- **Cash in / cash out entries** for owner drawings, owner investment, bank deposits and withdrawals, and change float. Each needs a reason and records the user. These are not expenses, so they do not affect profit. This is the owner-drawings workflow.
- **Re-closing a day is administrator-only.** A warning appears if transactions were recorded after a day was closed.
- **Any business day** can be reviewed by date. Shows non-cash receipts by method and a **per-staff sales summary**.
- **Customer returns:** the invoice discount is shared across lines; unpaid due is cancelled first; only the rest is refunded, and the message tells the cashier exactly how much to give back. The invoice shows a "Returned items" line.
- **Supplier returns:** reduce the unpaid supplier bill first. The rest is either refunded now (cash, bKash and so on, counted in cash closing) or recorded as supplier credit. The weighted-average cost is recalculated.
- **Batches (FEFO):** sales, stock removals, product-form stock edits and supplier returns reduce the earliest-expiring batch. Customer returns and opening stock create batches.

**Decisions made (change them if they don't suit the shop):**
- **Split payments:** one payment method per invoice. To split, take the main payment at checkout and record the rest as a due collection with the other method. This keeps cash closing exact.
- **Credit sales need a customer name.** A walk-in sale with an unpaid balance is refused, because nobody could collect that due later.
- **"Store credit" refunds were removed.** There is no customer-credit ledger yet, so that money would have vanished from the records.

### Barcodes and printing (Priority 2)
- **Real barcodes as SVG**, generated without any internet library: EAN-13, UPC-A, EAN-8 and Code 128 (for SKUs such as `RICE-001`). All were decoded from rendered images in testing.
- **Check-digit validation** for EAN-13, UPC-A and EAN-8 when saving a product. Duplicate barcodes and SKUs are refused.
- **In-store barcodes:** one click creates EAN-13 codes beginning `20…` (reserved for internal use) for products that have none.
- **Label printing:** tick products, set copies (1–200) and choose the label stock: A4 3×8 (63.5×33.9 mm), A4 4×10 (48.5×25.4 mm), or thermal rolls of 38×25 or 50×30 mm. A4 sheets are split into exact pages.
- **Receipt settings:** 58 mm, 80 mm or A4 paper, margin and font size. The on-screen receipt is the real paper width. For roll printers the page height matches the receipt length, so no blank paper is fed.
- **POS keyboard shortcuts:** F2 search/scan, F4 amount received, F8 clear bill, F9 complete sale.

### Backup and reliability (Priority 0/7)
- **Before the database upgrade, a copy is saved automatically** to `storage/backups/pre-upgrade-v8-….sqlite`. If the upgrade fails, nothing is changed.
- Backups use SQLite `VACUUM INTO`, which gives a consistent snapshot even while the app is in use.
- The newest 30 daily automatic snapshots are kept; older ones are deleted.
- The Backup page shows the last download and the last snapshot, and lets you download any stored backup. Administrators see a reminder banner if nothing has been downloaded for 7 days.
- **Restore checks** the file is SQLite, its integrity, that it is a Rayan's Grocery database and that it has an admin account. It saves a safety copy, then replaces. Older (Phase 7) backups are upgraded automatically.
- **System health page:** PHP and SQLite versions, extensions, writable folders, storage protection, database integrity, schema version, time zone, last backup and upgrade history. It also runs **data checks**: invoices that don't balance (with a correction form), negative stock, batch drift, duplicate or invalid barcodes, and inconsistent purchases.

## 3. Installing the update

Follow the safe update procedure in the handover document. In short:

1. In Phase 7, go to **Backup & recovery → Create & download backup**. Copy the file to a USB drive.
2. Stop the PHP server (close its window).
3. Copy the whole application folder somewhere safe, for example `RayanGrocery-phase7-2026-11-30`.
4. Extract this ZIP **over a copy first** and test it there with a copy of the database.
5. When you're happy, extract it into the live folder. **Keep the existing `storage` folder**: the ZIP does not contain one.
6. Start with the new `start-windows.bat` or `start-mac.command`. They now run `php -S 127.0.0.1:8080 router.php`.
   - **If you use XAMPP/Apache** (htdocs) instead of the start script, the `.htaccess` files protect `storage/` automatically, as long as `AllowOverride All` is on (the XAMPP default). Check that `http://localhost/<folder>/storage/rayan_grocery.sqlite` shows "Not Found".
7. Sign in as admin. If you were still using the default password, you'll be asked to change it.
8. Open **System health**: every row should say OK, apart from the backup reminder until you download one.

Files in the package: `index.php` (replaced), `includes/` (new), `assets/phase8.css` (new), `assets/style.css` (unchanged),
`router.php` (new), start scripts and `.htaccess` (updated), `tests/` (for developers only; not needed to run the shop).

## 4. After installing: correct invoices damaged by the Phase 6/7 return bug

Open **System health → Invoices whose paid + due does not equal the total**. Each invoice listed had a
customer return in Phase 6 or 7. For each one:
- Check the paper receipt or the customer's account. Was the invoice fully paid, or was some still owed?
- Enter the correct **paid** and **due** (they must add up to the total shown), give a reason, and click **Correct**.
- The form starts with the amount paid at checkout as a suggestion. Adjust it if the customer paid any due later.

Until this is done, those customers' dues are understated in the due ledger.

## 5. Known limitations (not solved in Phase 8)
- Hardware must be tested at the counter: scanner, thermal printer driver (paper feed, cutter), label alignment on your label stock.
- Long Code 128 labels on narrow 38 mm rolls produce very thin bars on 203 dpi printers. If they don't scan, use the in-store EAN-13 codes or 50×30 mm labels.
- Records made before Phase 8 have no acting user ("not recorded"). Cash closings saved by Phase 7 keep their old (wrong) figures until re-closed.
- No customer-credit (store credit) ledger, no supplier-credit settlement screen, no VAT, no period locking: these are planned for Phase 10.
- Not every new screen has a Bangla translation yet.
- Unit conversion (carton → piece), stock counts, wastage workflows and reorder suggestions: Phase 9.

---

## Updates after v8.0.0

### v8.0.1: Cloudflare Tunnel support
- The session cookie is marked Secure when the page arrives over HTTPS through Cloudflare Tunnel. The cookie rule changed from SameSite=Strict to Lax, so you are not signed out after the Cloudflare login. Every form still needs its CSRF token.
- `start-windows.bat` finds XAMPP's PHP (`C:\xampp\php\php.exe`) when PHP is not in PATH.

### v8.1.0: expense corrections (schema 9)
- Administrators can **edit** and **delete** expenses. Deletions need a reason and are archived (Deleted records).
- New expense payment option, **Paid by owner (not from shop cash)**: it counts as an expense in profit, but is not taken out of the cash drawer.
- New categories: Shop setup & equipment, Licence & fees.

### v8.2.0: administrator edit/delete everywhere (schema 10)
Deleting a record **undoes everything it changed**, then keeps a full copy with the reason under **Deleted records** and in the activity log. If a record cannot be undone exactly, the delete is refused with an explanation.

| Record | Edit | Delete undoes | Refused when |
|---|---|---|---|
| Sale / invoice | customer, phone, payment method, note | stock and batches returned; leaves sales, dues and cash | it has returns or later due collections (delete those first) |
| Customer due collection | — | amount goes back on the invoice's due | the invoice no longer shows the payment |
| Customer | name and phone on all invoices and collections | — | — |
| Purchase | supplier, note | stock, weighted-average cost, batches; its supplier payments removed | goods already sold, or it has supplier returns |
| Supplier payment | — | bill becomes unpaid again | — |
| Supplier | name, phone, address, notes | — | it has purchases or payments |
| Customer / supplier return (made in Phase 8) | — | invoice or bill, stock, cost and batches restored | made before Phase 8 (no settlement details), or goods no longer in stock |
| Manual stock adjustment | — | stock reversed | added stock already used |
| Cash in/out entry | type, amount, reason | — | — |
| Cash closing | — | day reopened | — |
| Category | rename | — | it still has active products |
| Archived product | restore | — | its barcode or SKU is now used by another product |
| Expense | all fields | — | — |

Other changes:
- Due collections now record which invoice they paid, and sale lines record how much came from tracked batches, so deletes are exact.
- Batches given back to stock are capped so they never exceed real stock.
- New **Supplier payments** history on the Purchases page, an **Archived products** list on the Products page, and a **Deleted records** page.
- All of these actions are administrator-only, and cashier and inventory staff do not see the buttons. Verified for all 18 actions × 2 roles.

**Tests:** 581 checks, all passing, including "delete restores the exact previous state" for each record type.
