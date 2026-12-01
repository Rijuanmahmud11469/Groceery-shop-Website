# Phase 8 acceptance checklist: tests at the shop

The automated tests (346 checks) cover the software logic. The checks below need the real
computer, scanner, printers and your real data. **Do them on a copy first**, then once more on
the live installation. Tick each box and write down anything that differs.

## A. Before updating
- [ ] Phase 7: Backup & recovery → **Create & download backup**. Copy the file to a USB drive.
- [ ] Copy the whole app folder to a dated folder (for example `RayanGrocery-phase7-backup`).
- [ ] Note today's figures in Phase 7: number of products, total customer due, total supplier due, inventory value.

## B. Upgrade on a copy
- [ ] Extract Phase 8 into the **copy** folder. Keep the copy's `storage` folder.
- [ ] Start it, sign in as admin, and change the password if asked.
- [ ] Products, categories, stock quantities, customer due total, supplier due total and inventory value **match the figures from A**.
- [ ] `storage/backups` contains a `pre-upgrade-v8-…sqlite` file.
- [ ] **System health:** all rows OK (the backup reminder is expected).
- [ ] System health lists any invoices damaged by the old return bug. Correct each one (see release notes section 4) and confirm the customer due ledger looks right afterwards.
- [ ] In the browser, open `http://127.0.0.1:8080/storage/rayan_grocery.sqlite` and confirm it shows **Not found** (or the XAMPP equivalent).

## C. Staff and permissions
- [ ] Create one cashier and one inventory account. Each must set their own password at first sign-in.
- [ ] Cashier: can sell, collect dues, record expenses, close the day. **Cannot** open Reports, Pricing, Staff, Backups or Settings. Has no Edit button on products.
- [ ] Inventory: can add products, adjust stock, record purchases. Price fields on the product form are locked.
- [ ] Type `?page=reports` into the address bar as the cashier: you are sent back to the dashboard with a message.
- [ ] Deactivate a test account while it is signed in on another browser: its next click signs it out.
- [ ] Staff & activity log shows each person's actions under their own name.
- [ ] Leave a session idle for 30 minutes: it asks you to sign in again.

## D. Barcode scanner (USB, keyboard mode)
- [ ] Barcode & labels page: click the scan box and scan 5 real packaged products. The correct product and price appear.
- [ ] POS: scan the same products into the search box. Each scan adds 1 to the bill.
- [ ] Try a product whose barcode starts with 0 (UPC). It is found.
- [ ] If a real barcode is refused when saving a product ("check digit is wrong"), re-scan it rather than typing it.

## E. Labels
- [ ] Click **Create barcodes for products without one** (if offered).
- [ ] Print **one test page** of the label stock you use, on plain paper first. Hold it against the label sheet to check alignment.
- [ ] Print real labels, stick them on, and **scan each label with the shop scanner**.
- [ ] Thermal label roll: in the print dialog choose the label printer, set paper to the label size, margins **None**, scale **100%**. Check that one label prints per label with no skipping.
- Write down which label stock and printer settings worked: ______________________

## F. Receipt printer
- [ ] Shop settings → Receipt & label printing: choose 58 mm or 80 mm.
- [ ] Make a test sale with 3–4 items, one of them a fractional quantity (for example 0.75 kg).
- [ ] Print it: margins **None**, scale **100%**, headers/footers **off**.
- [ ] The receipt is fully readable, nothing is cut off on the right, and Bangla text prints correctly.
- [ ] The paper stops after the receipt (no long blank tail), and the cutter works.
- [ ] Adjust the margin or font size if needed, then reprint.
- Write down the working printer, driver and paper settings: ______________________

## G. A hand-checked cash day
Do this on the copy. Write each transaction on paper, then compare:
- [ ] Opening cash (for example ৳2,000).
- [ ] 2 cash sales, 1 bKash sale, 1 credit sale (customer name and phone, part payment in cash).
- [ ] Collect part of a due in cash and another part by bKash.
- [ ] 1 cash expense, 1 bKash expense.
- [ ] 1 supplier purchase paid partly in cash.
- [ ] 1 customer return refunded in cash.
- [ ] Owner drawing ৳500 (Daily cash closing → Cash in / cash out).
- [ ] Your paper calculation of expected cash = the **Expected cash in drawer** on the screen.
- [ ] Count the cash, enter it, and confirm over/short matches.
- [ ] Make one more cash sale: the "recorded after this day was closed" warning appears. Re-close as admin.

## H. Prices and history
- [ ] Change a selling price on the Pricing page. Old invoices still show the old price. New sales use the new price.
- [ ] The Activity log shows "Selling price changed: … old → new".

## I. Backup and restore
- [ ] Backup & recovery → download a backup. Copy it to a USB drive.
- [ ] On the **copy** installation, restore that file. Everyone is signed out; sign in again and the data is as at the backup time.
- [ ] Confirm `before-restore-…sqlite` appeared in `storage/backups`.

## J. Go live
- [ ] Repeat B on the live folder (with a fresh backup first).
- [ ] Keep the old Phase 7 folder until the shop has used Phase 8 for at least a week.

Accepted by: ____________________  Date: ____________
