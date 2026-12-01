#!/bin/bash
# Rayan's Grocery - start the shop on macOS. Keep this Terminal window open while the shop is in use.
cd "$(dirname "$0")" || exit 1
PHP=""
MAMP_PHP="$(ls -1d /Applications/MAMP/bin/php/php8*/bin/php 2>/dev/null | tail -1)"
for p in "$(command -v php 2>/dev/null)" /opt/homebrew/bin/php /usr/local/bin/php "$MAMP_PHP"; do
  if [ -n "$p" ] && [ -x "$p" ]; then PHP="$p"; break; fi
done
if [ -z "$PHP" ]; then
  echo "PHP was not found. Install it first:  brew install php   (or install the free MAMP app)"
  read -r -p "Press Enter to close..."
  exit 1
fi
if ! "$PHP" -r "exit(version_compare(PHP_VERSION, '8.1.0', '>=') && extension_loaded('pdo_sqlite') ? 0 : 1);"; then
  echo "This PHP ($("$PHP" -r 'echo PHP_VERSION;')) is too old or has no pdo_sqlite. Run:  brew install php"
  read -r -p "Press Enter to close..."
  exit 1
fi
if lsof -nP -iTCP:8080 -sTCP:LISTEN >/dev/null 2>&1; then
  echo "The shop is already running (port 8080 is in use). Opening it in the browser."
  open "http://127.0.0.1:8080"
  sleep 2
  exit 0
fi
echo "Rayan's Grocery is running at http://127.0.0.1:8080 - keep this window open."
( sleep 1; open "http://127.0.0.1:8080" ) &
# router.php blocks direct download of the database and backups
exec "$PHP" -S 127.0.0.1:8080 router.php
