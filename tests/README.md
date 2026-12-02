# Phase 8 automated tests (developers only)

Requires PHP 8.1+ with pdo_sqlite, and Python 3 with `requests`, `opencv-contrib-python`, `reportlab` and `numpy`, plus `rsvg-convert`.
Each test starts a PHP server on a copy of the app and of `baseline_phase7.sqlite`, which is a Phase 7 database
created by the original Phase 7 code. It contains sample data only.

    python3 test_upgrade_permissions.py   # upgrade integrity, 19 pages x 3 roles, 31 actions x 3 roles, CSRF, file access, accounts
    python3 test_cash_returns.py          # hand-calculated cash day, returns, weighted cost, COGS, user attribution
    python3 test_barcodes.py              # renders label SVGs and decodes them (OpenCV for EAN/UPC, independent Code 128 decoder)
    python3 test_v9.py                    # loans, reminders, WhatsApp links, Telegram + Google Sheets (mock servers), web-mode scheduler, CLI scheduler
    (cd ../desktop && node test-server.js) # desktop wrapper: bundled PHP, data folder outside the app, files not served
    python3 test_backup_fresh.py          # backup, restore (valid/invalid/older version), fresh install, receipt settings

Result at v9.0.0: 685 checks + 18 desktop-wrapper checks, 0 failures.
