#!/usr/bin/env bash
# CI check on a real Mac: install, open, only-this-Mac, scheduler, update keeps data, uninstall keeps data.
set -uo pipefail
PKG="$(cd "$(dirname "$0")" && pwd)/dist/RayansGrocery-Website"
export RG_NO_OPEN=1
fails=0; ok() { echo "  ✓ $1"; }; bad() { echo "  ✗ $1"; fails=$((fails+1)); }
URL=http://127.0.0.1:8080/

bash "$PKG/Install Rayans Grocery.command" || bad "installer exit code"
curl -fsS "${URL}?page=login" | grep -q "Sign in" && ok "sign-in page at $URL" || bad "sign-in page"
IP="$(ipconfig getifaddr en0 || ipconfig getifaddr en1 || true)"
if [ -n "$IP" ]; then curl -fsS -m 3 -o /dev/null "http://$IP:8080/" && bad "reachable from network address $IP" || ok "not reachable from $IP (other devices)"; fi
lsof -nP -iTCP:8080 -sTCP:LISTEN | grep -q "127.0.0.1:8080" && ok "listening on 127.0.0.1 only" || bad "listen address"
for p in storage/rayan_grocery.sqlite includes/bootstrap.php automation.php; do
  [ "$(curl -s -o /dev/null -w '%{http_code}' "$URL$p")" = 404 ] && ok "$p not served" || bad "$p served"
done
[ -f ~/RayansGrocery/storage/rayan_grocery.sqlite ] && ok "database in ~/RayansGrocery/storage" || bad "database location"
for _ in $(seq 1 30); do grep -q '"ok":' ~/RayansGrocery/logs/automation.log 2>/dev/null && break; sleep 1; done
grep -q '"ok":true' ~/RayansGrocery/logs/automation.log && ok "daily-jobs service ran" || { bad "daily-jobs service"; cat ~/RayansGrocery/logs/automation.log; }
ls ~/RayansGrocery/storage/backups/*.sqlite >/dev/null 2>&1 && ok "automatic backup made" || bad "automatic backup"
[ -f ~/Desktop/"Rayans Grocery.webloc" ] && ok "Desktop shortcut" || bad "Desktop shortcut"

# sign in and change the password, then "update" by installing again: data must survive
J=$(mktemp); H=$(curl -s -c "$J" "${URL}?page=login"); C=$(echo "$H" | grep -oE 'name="csrf" value="[0-9a-f]+"' | head -1 | cut -d'"' -f4)
curl -s -b "$J" -c "$J" -o /dev/null --data-urlencode action=login --data-urlencode csrf="$C" --data-urlencode username=admin --data-urlencode password='ChangeMe123!' "$URL"
SUM1=$(sqlite3 ~/RayansGrocery/storage/rayan_grocery.sqlite "select count(*)||'-'||max(id) from activity_log")
bash "$PKG/Install Rayans Grocery.command" >/dev/null || bad "second install"
SUM2=$(sqlite3 ~/RayansGrocery/storage/rayan_grocery.sqlite "select count(*)||'-'||max(id) from activity_log where id<=${SUM1#*-}")
[ "$SUM1" = "$SUM2" ] && ok "installing again keeps the data ($SUM1)" || bad "data changed on reinstall: $SUM1 vs $SUM2"
curl -fsS "${URL}?page=login" | grep -q "Sign in" && ok "running after update" || bad "running after update"

# restart resilience: kill php, launchd must bring it back
pkill -f "127.0.0.1:8080" ; sleep 8
curl -fsS -o /dev/null "${URL}?page=login" && ok "restarts itself after a crash" || bad "no restart after crash"

bash ~/RayansGrocery/"Uninstall Rayans Grocery.command" >/dev/null
sleep 2
curl -fsS -m 3 -o /dev/null "$URL" && bad "still running after uninstall" || ok "stopped after uninstall"
[ -f ~/RayansGrocery/storage/rayan_grocery.sqlite ] && ok "data kept after uninstall" || bad "data lost on uninstall"
echo "== Mac website package: $fails failure(s)"
exit $fails
