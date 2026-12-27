#!/bin/bash
# Tunes this machine's PHP-FPM for HAXcms: opcache + realpath cache, APCu and a
# pool sized from its CPUs and RAM. The Ubuntu installers run it on a fresh
# box; run it by hand on an existing one. scripts/perf-check.sh is its
# read-only twin: check first, tune, check again.
#
#   sudo bash scripts/haxcms-tune.sh          # newest PHP-FPM on the box
#   sudo bash scripts/haxcms-tune.sh 8.3      # a specific version
#
# - Only ever raises a setting: anything already at or above the HAXcms value
#   (a bigger cache, more workers) is left alone.
# - Pool: 4 workers per CPU, capped at half the RAM at 64 MB a worker, never
#   under 5. A warm worker holds about 30 MB; a page save peaks near 12 MB
#   more and an outline save near 20. Page views are CPU-bound, saves wait on
#   disk, git and the site write lock, so with the packaged 5 workers a few
#   waiting saves leave visitors queueing.
# - Safe to run twice. Backs up the pool file once (www.conf.bak-before-haxcms)
#   and puts it back, without reloading, if PHP-FPM rejects the result.
# - Debian/Ubuntu layout (/etc/php/<version>/fpm, apt). For PHP-FPM hosts: the
#   Docker image runs mod_php and gets its settings from scripts/docker/.
# The numbers match scripts/docker/opcache.ini, scripts/docker/apcu.ini and
# scripts/perf-check.sh; change them together.
set -euo pipefail
[ "$(id -u)" -eq 0 ] || { echo "Run with sudo."; exit 1; }

V=${1:-$(ls /usr/sbin/php-fpm* 2>/dev/null | sort -V | tail -1 | sed 's#.*php-fpm##')}
case "$V" in ''|*[!0-9.]*) echo "No PHP-FPM found under /usr/sbin (or a bad version: '$V')."; exit 1;; esac
FPM=/usr/sbin/php-fpm$V
[ -x "$FPM" ] || { echo "No $FPM on this machine."; exit 1; }
CONF=/etc/php/$V/fpm
POOL=$CONF/pool.d/www.conf
[ -f "$POOL" ] || { echo "No pool file at $POOL."; exit 1; }
echo "PHP-FPM $V"
# start from a config PHP-FPM accepts, so a failure below is ours to undo
"$FPM" -t 2>/dev/null || { echo "PHP-FPM rejects its current config ($FPM -t); fix that first. Nothing changed."; exit 1; }

# our own files from an earlier run must not count as "what the box already has"
rm -f "$CONF/conf.d/99-haxcms-opcache.ini" "$CONF/conf.d/99-haxcms-apcu.ini"

# 1. APCu
if ! "$FPM" -m 2>/dev/null | grep -qi '^apcu$'; then
  DEBIAN_FRONTEND=noninteractive apt-get install -y "php$V-apcu"
fi

# PHP extensions HAXcms needs. Reported, never installed here: apt may update
# PHP itself along with them. scripts/perf-check.sh checks the same list.
missing=""
mods=$("$FPM" -m 2>/dev/null)
for e in curl:curl gd:gd mbstring:mbstring dom:xml simplexml:xml xmlreader:xml xmlwriter:xml zip:zip; do
  grep -qix "${e%%:*}" <<< "$mods" && continue
  case " $missing " in *" php$V-${e#*:} "*) ;; *) missing="$missing php$V-${e#*:}";; esac
done

info=$("$FPM" -i 2>/dev/null)
now() { printf '%s\n' "$info" | awk -v k="$1" -F' => ' '$1 == k { print $2; exit }'; }
# "4096K", "1M", "16" -> a plain number (sizes in KB) so they can be compared
num() {
  local v=${1:-0} n
  n=$(printf '%s' "$v" | tr -dc '0-9'); n=${n:-0}
  case "$v" in *[Gg]) echo $((n * 1048576));; *[Mm]) echo $((n * 1024));; *) echo "$n";; esac
}
# raise NAME to WANT unless the box already has that much or more
raise() {
  local name=$1 want=$2 have
  have=$(now "$name")
  if [ "$(num "$have")" -lt "$(num "$want")" ]; then
    echo "$name=$want" >> "$3"
    echo "  $name: ${have:-unset} -> $want"
  else
    echo "  $name: $have (kept)"
  fi
}

# 2. opcache + realpath cache
OPC=$CONF/conf.d/99-haxcms-opcache.ini
echo "; HAXcms opcache + realpath cache, written by scripts/haxcms-tune.sh" > "$OPC"
raise opcache.memory_consumption 128 "$OPC"
raise opcache.interned_strings_buffer 16 "$OPC"
raise opcache.max_accelerated_files 20000 "$OPC"
raise realpath_cache_size 4096K "$OPC"
raise realpath_cache_ttl 600 "$OPC"

# 3. APCu settings
APC=$CONF/conf.d/99-haxcms-apcu.ini
echo "; HAXcms APCu, written by scripts/haxcms-tune.sh" > "$APC"
echo "apc.enabled=1" >> "$APC"
raise apc.shm_size 256M "$APC"

# 4. pool: 4 workers per CPU, capped at half the RAM at 64 MB each, never under 5,
#    and never fewer than the box already allows
cpus=$(nproc)
mem_kb=$(awk '/^MemTotal:/ {print $2}' /proc/meminfo)
max=$((cpus * 4)); by_mem=$((mem_kb / 2 / 65536))
[ "$by_mem" -lt "$max" ] && max=$by_mem
[ "$max" -lt 5 ] && max=5
BACKUP=$POOL.bak-before-haxcms
[ -f "$BACKUP" ] || cp "$POOL" "$BACKUP"
sed -i '/^; BEGIN HAXcms pool sizing$/,/^; END HAXcms pool sizing$/d' "$POOL"
have_max=$("$FPM" -tt 2>&1 | sed -n 's/.*NOTICE:[[:space:]]*pm.max_children = \(.*\)$/\1/p' | head -1 || true)
[ -n "$have_max" ] && [ "$have_max" -gt "$max" ] && max=$have_max
start=$cpus; [ "$start" -gt "$max" ] && start=$max
spare=$((cpus * 2)); [ "$spare" -gt "$max" ] && spare=$max
[ "$spare" -lt "$start" ] && spare=$start
cat >> "$POOL" <<POOLCONF
; BEGIN HAXcms pool sizing
pm = dynamic
pm.max_children = $max
pm.start_servers = $start
pm.min_spare_servers = $start
pm.max_spare_servers = $spare
pm.max_requests = 1000
; END HAXcms pool sizing
POOLCONF
echo "  pool: ${have_max:-?} -> $max workers ($cpus CPU, $((mem_kb / 1024)) MB RAM), start/min spare $start, max spare $spare"

# 5. validate, then reload gracefully; restore the pool file if the config is bad
if ! "$FPM" -t; then
  cp "$BACKUP" "$POOL"
  rm -f "$OPC" "$APC"
  echo "Config test failed: pool file restored, HAXcms ini files removed, nothing reloaded."
  exit 1
fi
systemctl reload "php$V-fpm" 2>/dev/null || service "php$V-fpm" reload
echo "Done. Pool backup: $BACKUP"
if [ -n "$missing" ]; then
  echo
  echo "WARNING: PHP-FPM $V is missing extensions HAXcms needs. To add them:"
  echo "  sudo apt-get install -y$missing && sudo systemctl restart php$V-fpm"
fi
