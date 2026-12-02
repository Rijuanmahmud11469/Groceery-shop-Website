# Puts the official PHP for Windows (x64, non-thread-safe) in desktop\runtime\php, with the Visual C++
# runtime DLLs next to php.exe (so the shop PC needs nothing else installed) and the certificate bundle.
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
$runtime = Join-Path $PSScriptRoot '..\runtime'
$out = Join-Path $runtime 'php'
New-Item -ItemType Directory -Force -Path $out | Out-Null

$rel = Invoke-RestMethod -Uri 'https://windows.php.net/downloads/releases/releases.json'
$picked = $null
foreach ($minor in @('8.3', '8.4')) {
  $v = $rel.$minor
  if (-not $v) { continue }
  $key = $v.PSObject.Properties.Name | Where-Object { $_ -match '^nts-vs\d+-x64$' } | Select-Object -First 1
  if ($key) { $picked = @{ version = $v.version; zip = $v.$key.zip }; break }
}
if (-not $picked) { throw 'Could not find a PHP 8.3/8.4 NTS x64 build in releases.json' }
Write-Host "-> PHP $($picked.version): $($picked.zip.path)"
$zipFile = Join-Path $env:TEMP 'php.zip'
Invoke-WebRequest -Uri ("https://windows.php.net/downloads/releases/" + $picked.zip.path) -OutFile $zipFile
$hash = (Get-FileHash $zipFile -Algorithm SHA256).Hash.ToLower()
if ($picked.zip.sha256 -and $hash -ne $picked.zip.sha256.ToLower()) { throw "Checksum mismatch for PHP download" }
Expand-Archive -Path $zipFile -DestinationPath $out -Force

foreach ($dll in @('vcruntime140.dll', 'vcruntime140_1.dll', 'msvcp140.dll')) {
  $src = Join-Path $env:WINDIR "System32\$dll"
  if (Test-Path $src) { Copy-Item $src $out -Force; Write-Host "   copied $dll" }
}
# Not needed by the shop app; keeps the installer smaller
Remove-Item -Recurse -Force -ErrorAction SilentlyContinue (Join-Path $out 'dev'), (Join-Path $out 'extras'), (Join-Path $out 'lib')

Invoke-WebRequest -Uri 'https://curl.se/ca/cacert.pem' -OutFile (Join-Path $runtime 'cacert.pem')

$php = Join-Path $out 'php.exe'
$ext = Join-Path $out 'ext'
$mods = & $php -n -d "extension_dir=$ext" -d extension=pdo_sqlite -d extension=sqlite3 -d extension=mbstring -d extension=curl -d extension=openssl -m
foreach ($need in @('pdo_sqlite', 'mbstring', 'curl', 'openssl', 'session', 'ctype', 'filter')) {
  if (-not ($mods -contains $need)) { throw "PHP is missing the $need extension" }
}
& $php -v
Write-Host "OK: PHP and certificates ready in $runtime"
