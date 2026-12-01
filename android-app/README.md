# Rayan's Grocery — Android App (v8.2.0)

Standalone offline-first Android application (Kotlin + Jetpack Compose + SQLite schema v10) built to match the Rayan's Grocery Phase 8 PHP web application.

## Features
- **Offline SQLite Database (`rayan_grocery.sqlite`, schema v10):** Import and export `.sqlite` backups directly compatible with the desktop/web PHP app.
- **POS Billing & Thermal/A4 Receipts:** Search or scan products with CameraX + ML Kit, fractional quantities, discounts, credit sales, FEFO batch deduction, and receipt printing/PDF.
- **Products, Inventory & Barcodes:** Categories, role-based price locking, archive/restore, weighted-average purchase costing, FEFO batches, EAN-13/UPC-A/EAN-8 check-digit validation, `20…` in-store barcode generation, and label sheet/roll printing.
- **Customers, Purchases, Cash & Expenses:** Due ledger, oldest-first collections, `+880` WhatsApp reminders, supplier bills/payments, returns, daily cash closing with live over/short preview, and deleted-records audit archive.
- **Security & Bilingual UI:** PHP-compatible `$2y$` BCrypt authentication, Admin/Cashier/Inventory permissions, 30-minute idle timeout, and English / বাংলা toggle.

## Build & Test
Requires JDK 17 or JDK 21 and Android SDK (API 35).

```bash
cd android-app
./gradlew testDebugUnitTest assembleDebug
```

The debug APK is generated at `android-app/app/build/outputs/apk/debug/app-debug.apk`.
