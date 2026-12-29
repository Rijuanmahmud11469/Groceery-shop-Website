#!/usr/bin/env bash
# Assembles RayansGrocery-Mac-Website-<version>.zip (run on macOS after desktop/scripts/get-php-macos.sh).
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
VERSION="$(grep -oE "APP_VERSION = '[^']+'" "$ROOT/includes/bootstrap.php" | cut -d"'" -f2)"
OUT="$ROOT/mac-website/dist/RayansGrocery-Website"
rm -rf "$ROOT/mac-website/dist" && mkdir -p "$OUT/app/runtime"
for item in index.php router.php automation.php includes pages assets docs; do cp -R "$ROOT/$item" "$OUT/app/"; done
cp -R "$ROOT/desktop/runtime/php" "$OUT/app/runtime/php"
cp "$ROOT/desktop/runtime/cacert.pem" "$OUT/app/runtime/"
chmod +x "$OUT/app/runtime/php/php"
if command -v codesign >/dev/null; then codesign --force --sign - "$OUT/app/runtime/php/php"; fi
cp "$ROOT/mac-website/install.command" "$OUT/Install Rayans Grocery.command"
cp "$ROOT/mac-website/uninstall.command" "$OUT/Uninstall Rayans Grocery.command"
cp "$ROOT/mac-website/READ-ME-FIRST.txt" "$OUT/"
chmod +x "$OUT/"*.command
if command -v ditto >/dev/null; then (cd "$ROOT/mac-website/dist" && ditto -c -k --keepParent RayansGrocery-Website "RayansGrocery-Mac-Website-$VERSION.zip")
else (cd "$ROOT/mac-website/dist" && zip -q -r -X -y "RayansGrocery-Mac-Website-$VERSION.zip" RayansGrocery-Website); fi   # zip keeps the run permissions
echo "✓ $(ls "$ROOT/mac-website/dist/"*.zip)"
