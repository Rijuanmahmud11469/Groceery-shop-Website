# Rayan's Grocery Management System — v9.0.0

A local-first, bilingual (English/Bangla) grocery shop management application.
It runs two ways from the same code:

- **Desktop app** (new in v9): a Mac app (DMG, Apple Silicon) and a Windows installer (EXE) with PHP built in.
  Nothing else to install. All data stays on that computer, in the app's data folder
  (Mac: `~/Library/Application Support/Rayans Grocery/storage`, Windows: `%APPDATA%\Rayans Grocery\storage`).
- **Web version**: `start-windows.bat` / `start-mac.command` with PHP installed (as before).

## New in v9
- **Loans** (money the shop borrowed): instalments, next due date that moves forward on each payment, repayment history, cash loans in the daily cash closing.
- **Reminders & important dates**: rent, bills, licence renewals, repeating weekly/monthly/yearly; one list of everything due soon.
- **WhatsApp tap-to-send** for customers who owe us, suppliers we owe, lenders and reminder contacts (opens WhatsApp with the message ready; editable Bangla templates).
- **Telegram morning alert** to the owner: low stock, expired/expiring stock, loan instalments, important dates, customer and supplier dues.
- **Daily copy to Google Sheets** through a small Apps Script web app (`docs/google-sheets-sync.gs`, shown with the secret filled in on the Alerts & Google Sheets page).
- Delete confirmations use an in-page dialog (works in the desktop app).

## Building the desktop apps
GitHub → **Actions → Build desktop apps → Run workflow**. When it finishes, the DMG and EXE are under **Releases**.
The workflow downloads PHP (static build for macOS, official build for Windows), tests the server wrapper, then packages with Electron.
Local development: `cd desktop && npm install && npm start` (uses the PHP on your PATH if `desktop/runtime` is empty).

## Included in Phase 1 through Phase 5
- Administrator login/logout
- Dashboard shell with business overview cards
- Shop profile settings
- English/Bangla interface toggle
- Change administrator password
- Local SQLite database created automatically
- Download database backup and restore a valid backup
- Responsive interface for desktop and smaller screens
- Grocery category defaults (14 categories) and custom categories
- Product create/edit/archive and search/filter
- SKU and barcode fields
- Purchase, retail and wholesale prices
- Fractional stock quantities (for example 0.5 kg, 1.25 litres)
- Units: kg, g, litre, ml, piece, packet, carton, dozen, bottle and box
- Minimum-stock threshold and low-stock status
- POS checkout with product search and barcode/SKU quick match
- Fractional sale quantities, stock validation and automatic stock reduction
- Cash, bKash, Nagad and bank/card payment methods
- Customer name and phone capture
- Discount, partial payment and due calculation
- Invoice history and printable invoice layout
- Supplier registration and supplier contact records
- Multi-item purchase invoices with fractional quantities
- Cash, bKash, Nagad and bank/card supplier payments
- Partial payments and supplier outstanding balances
- Supplier balance payments allocated to oldest outstanding purchases
- Automatic stock increase after purchase
- Weighted-average purchase cost recalculation
- Customer due ledger and partial due collection
- Operating expense records with categories and payment methods
- Cashbook summary of sales receipts, due collections, supplier payments and expenses
- Profit & loss reporting using recorded sale-time costs
- Date-filtered financial dashboard and CSV exports for Excel
- Browser print / Save as PDF for financial reports
- Optional expiry date and product notes

## Requirements
- PHP 8.1 or newer
- PHP extensions: PDO and PDO_SQLITE
- A modern browser (Chrome, Edge, Firefox or Safari)

The PHP built-in server is intended for a single local computer. This application binds to `127.0.0.1` so it is not exposed to your network. The start scripts run `php -S 127.0.0.1:8080 router.php`; the router serves only the app and `assets/`, and never the database or backups.

**Updating from Phase 7?** Read `PHASE8_RELEASE_NOTES.md` first, then follow `PHASE8_ACCEPTANCE_CHECKLIST.md`.

## Windows setup
1. Install PHP 8.1+ and ensure `php.exe` is added to PATH. Alternatively, use the PHP executable included with a local PHP stack.
2. Extract this ZIP to a folder such as `C:\RayanGrocery`.
3. Open Command Prompt in that folder.
4. Run `start-windows.bat`.
5. Open http://127.0.0.1:8080 in your browser.

## macOS setup
1. Install PHP 8.1+ (for example, with Homebrew: `brew install php`).
2. Extract this ZIP to a folder such as `~/RayanGrocery`.
3. Open Terminal and `cd` into the extracted folder.
4. Run `chmod +x start-mac.command` once, then double-click it or run `./start-mac.command`.
5. Open http://127.0.0.1:8080 in your browser.

## First login
- Username: `admin`
- Password: `ChangeMe123!`

You must choose a new password at first sign-in (minimum 10 characters). Afterwards, change it from **My account**.

## Data location
Your business database is created at `storage/rayan_grocery.sqlite`. Keep this file private. Use **Backup & recovery** to download a backup regularly, and keep a copy off this computer.

## Important
- Do not delete the `storage` folder; it contains your business database.
- Keep backup copies on an external drive and/or a trusted cloud drive. The optional Google Drive backup connection is not configured in this phase.
- The built-in PHP server is for a single-computer local application, not for public internet hosting.


## Phase 6 additions
- Advanced inventory valuation using on-hand stock × weighted-average purchase cost.
- Stock adjustment entries with movement history and reason.
- Purchase batch records; expiry date is copied from the product's saved expiry date at purchase time.
- 30-day expiry and expired-batch alerts for tracked batches.
- Supplier purchase returns and customer sales returns with quantity validation and stock movement records.
- Business analytics: best sellers, category revenue, estimated gross profit and slow-moving products.
- Daily local automatic database snapshots on the first authenticated app visit of each day, plus manual download and restore.
- Backup restore validates the SQLite file signature and creates a pre-restore safety copy.


## Phase 7 additions
- Barcode lookup screen for USB keyboard-mode scanners and printable product price labels.
- Thermal-friendly print stylesheet; receipt output still uses the browser print dialog and printer driver settings.
- Pricing advisor with target-markup calculations and manual price updates.
- Daily cash closing with cash sales, cash customer collections, cash expenses, cash supplier payments, expected cash and counted-cash variance.
- Staff accounts with admin/cashier/inventory roles and restricted access to administration, staff and backup pages for non-admins.
- Recent activity log.
- WhatsApp due reminder link from customer balance records (manual send via WhatsApp; no automated API integration).


## Phase 8 additions (see PHASE8_RELEASE_NOTES.md)
- Server-side permission matrix for every page and action (administrator / cashier / inventory). Prices are administrator-only.
- Acting user recorded on every sale, payment, purchase, return, stock movement, expense and cash entry; a searchable activity log.
- Staff deactivation, temporary passwords that must be changed, self-service password change, session timeout, login throttling.
- Accurate daily cash closing with a line-by-line breakdown, opening-cash carry-forward, cash in/out (owner drawings, bank deposits, float), and per-staff sales.
- Customer and supplier returns that cancel unpaid due first, then refund the rest; the invoice discount is shared across lines; cost of goods is net of returns.
- Scannable EAN-13 / UPC-A / EAN-8 / Code 128 labels with check-digit validation, in-store barcode generation, selectable labels, copies and label stock.
- Receipt width (58 mm / 80 mm / A4), margins and font size; the receipt preview is the true paper width.
- Pre-upgrade automatic backup, consistent snapshots, 30-day snapshot retention, validated restore, System health page with data checks and corrections.
- Fixes: returns zeroing invoice paid/due, cash-closing double counting, checkout not opening the invoice, time-zone date errors, CSV byte-order mark, open database download.

## Folder layout
- `index.php`: the application
- `includes/`: security, accounting, barcode and backup modules (not web-accessible)
- `assets/`: `style.css` plus `phase8.css`
- `router.php`: router for the PHP built-in server
- `storage/`: your database and backups (created on first run; **never overwrite it**)
- `tests/`: automated tests for developers (Python 3 + requests, OpenCV, reportlab); not needed to run the shop
