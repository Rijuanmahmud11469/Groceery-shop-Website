#!/usr/bin/env bash
# Puts a self-contained PHP (no Homebrew needed on the shop's Mac) in desktop/runtime/php/php,
# plus the certificate bundle used for Telegram and Google Sheets. Runs on the macOS build machine.
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
RUNTIME="$HERE/../runtime"
OUT="$RUNTIME/php"
ARCH="${PHP_ARCH:-aarch64}"
EXTS="bcmath,ctype,curl,fileinfo,filter,mbstring,openssl,pdo,pdo_sqlite,session,sqlite3,tokenizer,zlib"
NEED="pdo_sqlite mbstring curl openssl session ctype filter"
mkdir -p "$OUT"

check() {
  local bin="$1" missing=0
  # On a Linux build machine the Mac binary cannot run: look for the extensions' names inside the binary instead
  if [ "$(uname -s)" != Darwin ]; then
    # pdo_sqlite is the one the "bulk" builds lacked; its module name is a plain string in the binary
    LC_ALL=C grep -aq "pdo_sqlite" "$bin" || { echo "   missing extension: pdo_sqlite"; return 1; }
    return 0
  fi
  local mods; mods="$("$bin" -n -m 2>/dev/null | tr 'A-Z' 'a-z')"
  for e in $NEED; do echo "$mods" | grep -qx "$e" || { echo "   missing extension: $e"; missing=1; }; done
  return $missing
}

try_prebuilt() {
  for dir in common bulk; do
    local list f
    list="$(curl -fsSL --retry 3 "https://dl.static-php.dev/static-php-cli/$dir/" || true)"
    for minor in 8.3 8.4; do
      f="$(printf '%s' "$list" | grep -oE "php-${minor//./\\.}\.[0-9]+-cli-macos-${ARCH}\.tar\.gz" | sort -uV | tail -1 || true)"
      [ -n "$f" ] || continue
      echo "→ trying $dir/$f"
      curl -fsSL --retry 3 "https://dl.static-php.dev/static-php-cli/$dir/$f" -o /tmp/php.tgz || continue
      rm -rf /tmp/phpx && mkdir -p /tmp/phpx && tar -xzf /tmp/php.tgz -C /tmp/phpx
      local bin; bin="$(find /tmp/phpx -type f -name php | head -1)"
      [ -n "$bin" ] || continue
      chmod +x "$bin"
      if check "$bin"; then cp "$bin" "$OUT/php"; echo "✓ using prebuilt $f"; return 0; fi
    done
  done
  return 1
}

build_with_spc() {
  echo "→ no suitable prebuilt PHP; building one with static-php-cli (takes 10–20 minutes)"
  local spc=/tmp/spc-work; rm -rf "$spc"; mkdir -p "$spc"; cd "$spc"
  curl -fsSL --retry 3 "https://dl.static-php.dev/static-php-cli/spc-bin/nightly/spc-macos-${ARCH}" -o spc
  chmod +x spc
  ./spc doctor --auto-fix
  ./spc download --with-php=8.3 --for-extensions="$EXTS" --prefer-pre-built
  ./spc build "$EXTS" --build-cli
  cp buildroot/bin/php "$OUT/php"
  check "$OUT/php"
}

if [ "$(uname -s)" = Darwin ]; then try_prebuilt || build_with_spc; else try_prebuilt || { echo "No prebuilt PHP found"; exit 1; }; fi
chmod +x "$OUT/php"
[ "$(uname -s)" != Darwin ] || "$OUT/php" -v
curl -fsSL --retry 3 https://curl.se/ca/cacert.pem -o "$RUNTIME/cacert.pem"
echo "✓ PHP and certificates ready in $RUNTIME"
