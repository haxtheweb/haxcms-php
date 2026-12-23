#!/bin/bash
# Lets a NEW server take uploads up to 256 MB, HAXcms's own default
# (MediaSettingsService::DEFAULT_MAX_UPLOAD_SIZE_MB). PHP ships with 2 MB, which
# refuses most phone photos.
#
#   sudo bash scripts/install/upload-limit.sh 8.3
#
# Only the Ubuntu installers run this. Updating HAXcms never does, and
# scripts/haxcms-tune.sh, which is meant for existing servers too, leaves
# upload limits alone: a low one can be deliberate (development, staging).
# For the same reason a limit that is not PHP's stock 2 MB is kept.
set -euo pipefail
[ "$(id -u)" -eq 0 ] || { echo "Run with sudo."; exit 1; }
V=${1:-}
case "$V" in ''|*[!0-9.]*) echo "Say which PHP version, for example 8.3."; exit 1;; esac
FPM=/usr/sbin/php-fpm$V
[ -x "$FPM" ] || { echo "No $FPM on this machine."; exit 1; }
INI=/etc/php/$V/fpm/conf.d/99-haxcms-uploads.ini

info=$("$FPM" -i 2>/dev/null)
have=$(awk -F' => ' '$1 == "upload_max_filesize" { print $2 }' <<< "$info")
if [ "$have" != "2M" ]; then
  echo "Upload limit: ${have:-unknown} (kept)"
  exit 0
fi
# a request carries the file and a little more, so post_max_size is above it
cat > "$INI" <<'INICONF'
; HAXcms upload limit, written once by scripts/install/upload-limit.sh when this
; server was installed. Change it here, then restart PHP-FPM.
upload_max_filesize=256M
post_max_size=264M
INICONF
if ! "$FPM" -t 2>/dev/null; then
  rm -f "$INI"
  echo "PHP-FPM rejected $INI, so it was removed. Upload limit: $have"
  exit 1
fi
echo "Upload limit: $have -> 256M ($INI)"
