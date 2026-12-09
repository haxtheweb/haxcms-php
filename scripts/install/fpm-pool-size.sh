#!/bin/bash
# Prints PHP-FPM pool sizes for this machine, as pool config lines:
#   pm.max_children     4 per CPU, capped so the workers fit in half the RAM
#                       at 64 MB each (a warm worker is ~30 MB; saves add ~20)
#   pm.start_servers / pm.min_spare_servers   one per CPU
#   pm.max_spare_servers                      two per CPU
# Never fewer than 5 workers (the packaged default).
# Usage: bash scripts/install/fpm-pool-size.sh >> /etc/php/8.3/fpm/pool.d/www.conf
cpus=$(nproc 2>/dev/null || echo 1)
mem_kb=$(awk '/^MemTotal:/ {print $2}' /proc/meminfo 2>/dev/null)
mem_kb=${mem_kb:-1048576}
by_cpu=$((cpus * 4))
by_mem=$((mem_kb / 2 / 65536))
max=$by_cpu
if [ "$by_mem" -lt "$max" ]; then max=$by_mem; fi
if [ "$max" -lt 5 ]; then max=5; fi
start=$cpus
if [ "$start" -gt "$max" ]; then start=$max; fi
spare=$((cpus * 2))
if [ "$spare" -gt "$max" ]; then spare=$max; fi
if [ "$spare" -lt "$start" ]; then spare=$start; fi
echo "pm.max_children = $max"
echo "pm.start_servers = $start"
echo "pm.min_spare_servers = $start"
echo "pm.max_spare_servers = $spare"
