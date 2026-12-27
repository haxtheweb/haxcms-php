#!/bin/bash
# Read-only check of the PHP runtime settings HAXcms performance depends on,
# compared with what HAXcms ships (scripts/docker/opcache.ini, apcu.ini and the
# pool sizing in scripts/haxcms-tune.sh, which applies them). Run it on each
# box (dev, staging, production); it changes nothing and serves nothing over
# HTTP.
#
#   sudo bash scripts/perf-check.sh            # sudo lets it read the FPM pool
#   sudo bash scripts/perf-check.sh 8.3        # pick a PHP version when several are installed
#
# It reads PHP-FPM's own configuration (php-fpm -i and -tt), not the CLI's,
# because the two load different ini folders. Exit code: 0 when everything
# matches, 1 when something is off (listed under "To change").

version="$1"
if [ -n "$version" ]; then
  fpm="/usr/sbin/php-fpm$version"
else
  fpm=$(ls /usr/sbin/php-fpm* 2>/dev/null | sort -V | tail -1)
fi
if [ -z "$fpm" ] || [ ! -x "$fpm" ]; then
  echo "No PHP-FPM binary found under /usr/sbin (php-fpm8.x). Is this box running mod_php or a container?"
  echo "In the HAXcms Docker image run instead: docker exec <container> php -i | grep -E 'opcache|apc'"
  exit 1
fi

info=$("$fpm" -i 2>/dev/null)
ini() {
  # the local value of one ini setting as PHP-FPM sees it
  printf '%s\n' "$info" | awk -v k="$1" -F' => ' '$1 == k { print $2; exit }'
}
pool=$("$fpm" -tt 2>&1)
poolval() {
  printf '%s\n' "$pool" | sed -n "s/.*NOTICE:[[:space:]]*$1 = \(.*\)$/\1/p" | head -1
}

cpus=$(nproc 2>/dev/null || echo 1)
mem_kb=$(awk '/^MemTotal:/ {print $2}' /proc/meminfo 2>/dev/null)
mem_kb=${mem_kb:-1048576}
want_children=$((cpus * 4))
by_mem=$((mem_kb / 2 / 65536))
[ "$by_mem" -lt "$want_children" ] && want_children=$by_mem
[ "$want_children" -lt 5 ] && want_children=5

problems=()
row() {
  # setting, current, recommended, ok (yes/no/info)
  local mark="ok"
  [ "$4" = "no" ] && mark="CHANGE" && problems+=("$1: now $2, use $3")
  [ "$4" = "info" ] && mark="-"
  printf '%-34s %-22s %-22s %s\n' "$1" "$2" "$3" "$mark"
}
num() { printf '%s' "$1" | tr -dc '0-9'; }
atleast() { [ -n "$(num "$1")" ] && [ "$(num "$1")" -ge "$2" ] && echo yes || echo no; }

echo "HAXcms runtime check on $(hostname) — $(date '+%Y-%m-%d %H:%M')"
echo "PHP-FPM: $fpm ($(ini 'PHP Version')), $cpus CPU, $((mem_kb / 1024)) MB RAM"
if command -v apache2ctl >/dev/null 2>&1; then
  mpm=$(apache2ctl -M 2>/dev/null | grep -o 'mpm_[a-z]*' | head -1)
  echo "Apache MPM: ${mpm:-unknown}"
fi
echo
printf '%-34s %-22s %-22s %s\n' "setting" "now" "recommended" ""
printf '%-34s %-22s %-22s %s\n' "-------" "---" "-----------" ""

if [ -n "$mpm" ]; then
  row "Apache MPM" "$mpm" "mpm_event" "$([ "$mpm" = mpm_event ] && echo yes || echo no)"
fi

# extensions HAXcms needs, the same list as scripts/haxcms-tune.sh
mods=$("$fpm" -m 2>/dev/null)
ver=${fpm##*php-fpm}
missing=""
for e in curl:curl gd:gd mbstring:mbstring dom:xml simplexml:xml xmlreader:xml xmlwriter:xml zip:zip; do
  grep -qix "${e%%:*}" <<< "$mods" && continue
  case " $missing " in *" php$ver-${e#*:} "*) ;; *) missing="$missing php$ver-${e#*:}";; esac
done
row "PHP extensions" "$([ -z "$missing" ] && echo "all loaded" || echo missing)" "$(echo ${missing:-all loaded})" "$([ -z "$missing" ] && echo yes || echo no)"

op=$(ini opcache.enable)
row "opcache.enable" "${op:-not loaded}" "On" "$([ "$op" = On ] && echo yes || echo no)"
v=$(ini opcache.memory_consumption);      row "opcache.memory_consumption" "$v" "128 or more" "$(atleast "$v" 128)"
v=$(ini opcache.interned_strings_buffer); row "opcache.interned_strings_buffer" "$v" "16 or more" "$(atleast "$v" 16)"
v=$(ini opcache.max_accelerated_files);   row "opcache.max_accelerated_files" "$v" "20000 or more" "$(atleast "$v" 20000)"
v=$(ini opcache.validate_timestamps)
row "opcache.validate_timestamps" "$v" "On (or Off + reload on deploy)" "info"
v=$(ini opcache.revalidate_freq);         row "opcache.revalidate_freq" "$v" "2" "info"
v=$(ini opcache.jit);                     row "opcache.jit" "${v:-off}" "off (no gain measured)" "info"
v=$(ini realpath_cache_size);             row "realpath_cache_size" "$v" "4096K or more" "$(atleast "$v" 4096)"
v=$(ini realpath_cache_ttl);              row "realpath_cache_ttl" "$v" "600" "$(atleast "$v" 600)"

ap=$(ini apc.enabled)
if [ -z "$ap" ]; then
  row "APCu" "not installed" "installed, apc.enabled=On" "no"
else
  row "apc.enabled" "$ap" "On" "$([ "$ap" = On ] && echo yes || echo no)"
  v=$(ini apc.shm_size); row "apc.shm_size" "$v" "256M or more" "$(atleast "$v" 256)"
fi

if printf '%s' "$pool" | grep -q "pm.max_children"; then
  row "pm (www pool)" "$(poolval pm)" "dynamic" "$([ "$(poolval pm)" = dynamic ] || [ "$(poolval pm)" = static ] && echo yes || echo no)"
  v=$(poolval pm.max_children)
  row "pm.max_children" "$v" "$want_children" "$([ -n "$v" ] && [ "$v" -ge "$want_children" ] && echo yes || echo no)"
  v=$(poolval pm.max_requests)
  row "pm.max_requests" "${v:-0}" "1000" "$([ -n "$v" ] && [ "$v" -gt 0 ] && echo yes || echo no)"
else
  echo "(run with sudo to read the PHP-FPM pool settings)"
fi

echo
if [ ${#problems[@]} -eq 0 ]; then
  echo "Everything matches what HAXcms ships."
  exit 0
fi
echo "To change:"
for p in "${problems[@]}"; do echo "  - $p"; done
echo
echo "To apply them: sudo bash scripts/haxcms-tune.sh (it only raises settings, sizes the"
echo "pool for this machine, backs up the pool file and reloads PHP-FPM)."
if [ -n "$missing" ]; then
  echo "It does not install extensions. For those: sudo apt-get install -y$missing && sudo systemctl restart php$ver-fpm"
fi
exit 1
