#!/bin/bash
# Rayan's Grocery — installs the shop website on THIS Mac only.
#
#  • The website runs at http://127.0.0.1:8080 and listens on this Mac only:
#    phones, other computers and the internet cannot open it.
#  • It starts by itself when you log in, and restarts itself if it ever stops.
#  • Every 10 minutes it runs the daily jobs: automatic backup, Telegram alert, Google Sheets copy.
#  • Your shop data lives in ~/RayansGrocery/storage. Installing again (to update) never touches it.
#
# Double-click this file. If macOS blocks it: right-click → Open → Open.
set -euo pipefail

SRC="$(cd "$(dirname "$0")" && pwd)"
DEST="${RG_DEST:-$HOME/RayansGrocery}"
PORT="${RG_PORT:-8080}"
WEB=com.rayansgrocery.web
JOBS=com.rayansgrocery.automation
AGENTS="$HOME/Library/LaunchAgents"
DOMAIN="gui/$(id -u)"
say() { printf '\n\033[1m%s\033[0m\n' "$*"; }
fail() { printf '\n\033[31m✗ %s\033[0m\n\n' "$*"; [ -n "${RG_NO_OPEN:-}" ] || read -r -p "Press Return to close." _; exit 1; }

say "Rayan's Grocery — installing the shop website on this Mac"

[ "$(uname -s)" = Darwin ] || fail "This installer is for macOS."
[ "$(uname -m)" = arm64 ] || fail "This package is for Macs with an Apple chip (M1 or newer). Use the web version with Homebrew PHP instead."
[ -x "$SRC/app/runtime/php/php" ] || [ -f "$SRC/app/runtime/php/php" ] || fail "The app folder is missing. Unzip the whole download, then run this file from inside the RayansGrocery-Website folder."

# 1. Stop an older copy of this website (updating)
for L in "$WEB" "$JOBS"; do
  launchctl bootout "$DOMAIN/$L" 2>/dev/null || launchctl unload "$AGENTS/$L.plist" 2>/dev/null || true
done
sleep 1
if lsof -nP -iTCP:"$PORT" -sTCP:LISTEN >/dev/null 2>&1; then
  fail "Something else is already using port $PORT (probably the old start-mac.command window). Close that Terminal window, then run this installer again."
fi

# 2. Copy the program (your data folder is never touched)
say "Copying the program to $DEST/app …"
mkdir -p "$DEST/storage" "$DEST/logs" "$DEST/sessions"
chmod 700 "$DEST/storage" "$DEST/sessions"
rsync -a --delete "$SRC/app/" "$DEST/app/"
xattr -dr com.apple.quarantine "$DEST/app" 2>/dev/null || true
chmod +x "$DEST/app/runtime/php/php"
PHP="$DEST/app/runtime/php/php"
"$PHP" -v >/dev/null 2>&1 || fail "The bundled PHP could not start. Open System Settings → Privacy & Security, click Open Anyway for “php”, then run this installer again."

cat > "$DEST/php.ini" <<INI
; Written by the Rayan's Grocery installer. Running the installer again rewrites it.
memory_limit = 512M
upload_max_filesize = 100M
post_max_size = 110M
max_execution_time = 300
display_errors = Off
log_errors = On
error_log = "$DEST/logs/php-errors.log"
session.save_path = "$DEST/sessions"
date.timezone = Asia/Dhaka
expose_php = Off
curl.cainfo = "$DEST/app/runtime/cacert.pem"
openssl.cafile = "$DEST/app/runtime/cacert.pem"
INI

# 3. Bring data across from the desktop app, if this Mac used it and has no website data yet
DB="$DEST/storage/rayan_grocery.sqlite"
APPDB="$HOME/Library/Application Support/Rayans Grocery/storage/rayan_grocery.sqlite"
if [ ! -f "$DB" ] && [ -f "$APPDB" ]; then
  say "Found shop data from the Rayans Grocery desktop app — copying it into the website …"
  "$PHP" -n -d extension_dir= -r '$p = new PDO("sqlite:" . $argv[1]); $p->exec("VACUUM INTO " . $p->quote($argv[2]));' "$APPDB" "$DB" \
    || fail "Could not copy the desktop app's data. Quit the desktop app and run this installer again."
  echo "   Copied. From now on use the website, not the desktop app, so the two never drift apart."
fi

# 4. Start-at-login services (website + daily jobs)
mkdir -p "$AGENTS"
xml() { sed -e 's/&/\&amp;/g' -e 's/</\&lt;/g' -e 's/>/\&gt;/g' <<<"$1"; }
cat > "$AGENTS/$WEB.plist" <<PLIST
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict>
  <key>Label</key><string>$WEB</string>
  <key>ProgramArguments</key><array>
    <string>$(xml "$PHP")</string><string>-c</string><string>$(xml "$DEST/php.ini")</string><string>-q</string>
    <string>-S</string><string>127.0.0.1:$PORT</string><string>$(xml "$DEST/app/router.php")</string>
  </array>
  <key>WorkingDirectory</key><string>$(xml "$DEST/app")</string>
  <key>EnvironmentVariables</key><dict>
    <key>RG_STORAGE_DIR</key><string>$(xml "$DEST/storage")</string>
    <key>RG_DESKTOP</key><string>1</string>
    <key>PHP_CLI_SERVER_WORKERS</key><string>4</string>
  </dict>
  <key>RunAtLoad</key><true/>
  <key>KeepAlive</key><true/>
  <key>ThrottleInterval</key><integer>5</integer>
  <key>StandardOutPath</key><string>$(xml "$DEST/logs/server.log")</string>
  <key>StandardErrorPath</key><string>$(xml "$DEST/logs/server.log")</string>
</dict></plist>
PLIST
cat > "$AGENTS/$JOBS.plist" <<PLIST
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict>
  <key>Label</key><string>$JOBS</string>
  <key>ProgramArguments</key><array>
    <string>$(xml "$PHP")</string><string>-c</string><string>$(xml "$DEST/php.ini")</string><string>$(xml "$DEST/app/automation.php")</string>
  </array>
  <key>WorkingDirectory</key><string>$(xml "$DEST/app")</string>
  <key>EnvironmentVariables</key><dict>
    <key>RG_STORAGE_DIR</key><string>$(xml "$DEST/storage")</string>
    <key>RG_DESKTOP</key><string>1</string>
  </dict>
  <key>StartInterval</key><integer>600</integer>
  <key>RunAtLoad</key><true/>
  <key>StandardOutPath</key><string>$(xml "$DEST/logs/automation.log")</string>
  <key>StandardErrorPath</key><string>$(xml "$DEST/logs/automation.log")</string>
</dict></plist>
PLIST
# Keep the logs small
for f in server automation php-errors; do
  [ -f "$DEST/logs/$f.log" ] && [ "$(stat -f%z "$DEST/logs/$f.log")" -gt 5000000 ] && mv -f "$DEST/logs/$f.log" "$DEST/logs/$f.old.log"
done

say "Starting the website …"
for L in "$WEB" "$JOBS"; do
  launchctl bootstrap "$DOMAIN" "$AGENTS/$L.plist" 2>/dev/null || launchctl load -w "$AGENTS/$L.plist"
done
URL="http://127.0.0.1:$PORT/"
for _ in $(seq 1 40); do curl -fsS -o /dev/null "${URL}?page=login" 2>/dev/null && break; sleep 0.5; done
curl -fsS -o /dev/null "${URL}?page=login" || fail "The website did not start. Details: $DEST/logs/server.log"

# 5. Shortcut on the Desktop (opens in your normal browser)
for d in "$HOME/Desktop" "$DEST"; do
  cat > "$d/Rayans Grocery.webloc" <<WL
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict><key>URL</key><string>$URL</string></dict></plist>
WL
done
cp "$SRC/Uninstall Rayans Grocery.command" "$DEST/" 2>/dev/null || true

say "✓ Done. The shop website is running."
cat <<TXT
   Open it:      $URL   (or double-click “Rayans Grocery” on your Desktop)
   Who can open: only this Mac. Other devices and the internet cannot reach it.
   Starts:       by itself every time you log in to this Mac.
   Your data:    $DEST/storage   (keep a backup copy on a USB drive every week)

   First time? Sign in with  admin / ChangeMe123!  and choose a new password.
   Moving from another computer? Backup & recovery → Restore from backup.

TXT
[ -n "${RG_NO_OPEN:-}" ] || { open "$URL"; read -r -p "You can close this window now. Press Return." _; }
