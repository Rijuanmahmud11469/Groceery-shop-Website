#!/bin/bash
# Rayan's Grocery — stops the shop website and removes it from login.
# Your shop data (~/RayansGrocery/storage) is KEPT. Delete it yourself only after copying a backup.
set -uo pipefail
DEST="${RG_DEST:-$HOME/RayansGrocery}"
AGENTS="$HOME/Library/LaunchAgents"
for L in com.rayansgrocery.web com.rayansgrocery.automation; do
  launchctl bootout "gui/$(id -u)/$L" 2>/dev/null || launchctl unload "$AGENTS/$L.plist" 2>/dev/null || true
  rm -f "$AGENTS/$L.plist"
done
rm -rf "$DEST/app" "$DEST/sessions"
rm -f "$HOME/Desktop/Rayans Grocery.webloc"
printf '\n✓ The shop website is stopped and will no longer start at login.\n'
printf '  Your shop data is still in %s/storage\n\n' "$DEST"
[ -n "${RG_NO_OPEN:-}" ] || read -r -p "Press Return to close." _
