#!/bin/bash
# One-command HAXcms PHP load test: build the test server image, start it with a
# fixed CPU/RAM budget (haxcms-tune.sh sizes PHP-FPM to that budget when the
# container starts), drive it with loadtest.php from CPUs the server does not
# use, then project the result onto a target server with extrapolate.php.
#
#   bash test/perf/run.sh                          # server on CPU 1, generator on CPU 0
#   SERVER_CPUS=2,3 GEN_CPUS=0,1 MEMORY=8g bash test/perf/run.sh
#   bash test/perf/run.sh --site perf2000 --step-seconds 60   # extra args go to loadtest.php
#
# Environment: SERVER_CPUS (default 1), GEN_CPUS (default 0), MEMORY (default 4g),
# BASE (image to build on, default ubuntu:24.04), TARGET_CORES / TARGET_RAM_GB
# for the projection (default 8 / 32), KEEP=1 to leave the container running,
# DOCKER_BUILD_FLAGS for extra docker build flags (e.g. --network host),
# DOCKER_RUN_FLAGS for docker run (e.g. -e HAXCMS_PAGE_CACHE=off).
# Needs Docker and php-cli with curl on the host; Linux (taskset, cgroups).
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"
SERVER_CPUS=${SERVER_CPUS:-1}
GEN_CPUS=${GEN_CPUS:-0}
MEMORY=${MEMORY:-4g}
BASE=${BASE:-ubuntu:24.04}
NAME=${NAME:-haxcms-perf}
PASS=${HAXCMS_PERF_PASSWORD:-perf-load-test-only}
STAMP=$(date +%Y%m%d-%H%M%S)
OUT=${OUT:-test/perf/results/load-$STAMP.json}
mkdir -p "$(dirname "$OUT")"

docker build -q ${DOCKER_BUILD_FLAGS:-} --build-arg BASE="$BASE" --build-arg HAXCMS_PERF_PASSWORD="$PASS" \
  -f test/perf/docker/Dockerfile -t haxcms-perf . >/dev/null
docker rm -f "$NAME" >/dev/null 2>&1 || true
docker run -d ${DOCKER_RUN_FLAGS:-} --name "$NAME" --cpuset-cpus="$SERVER_CPUS" --memory="$MEMORY" haxcms-perf >/dev/null
[ "${KEEP:-0}" = 1 ] || trap 'docker rm -f "$NAME" >/dev/null 2>&1 || true' EXIT
IP=$(docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$NAME")
CID=$(docker inspect -f '{{.Id}}' "$NAME")
for _ in $(seq 1 60); do
  curl -s -o /dev/null "http://$IP/" && break
  sleep 1
done

# the server's CPU counter (cgroup v2, then v1)
CPU_FILE=""
for f in /sys/fs/cgroup/system.slice/docker-$CID.scope/cpu.stat \
         /sys/fs/cgroup/docker/$CID/cpu.stat \
         /sys/fs/cgroup/cpuacct/docker/$CID/cpuacct.usage; do
  [ -r "$f" ] && CPU_FILE=$f && break
done

# what the server is, as tuned
NCPU=$(docker exec "$NAME" nproc)
INFO=$(mktemp)
docker exec "$NAME" bash -c '
  pool=$(php-fpm8.3 -tt 2>&1 | sed -n "s/.*NOTICE:[[:space:]]*\(pm[.a-z_]*\) = \(.*\)$/\1=\2/p" | tr "\n" " ")
  printf "{\"os\":\"%s\",\"php\":\"%s\",\"cpus\":%s,\"memoryLimit\":\"%s\",\"tune\":\"%s\",\"fpmPool\":\"%s\",\"opcache\":\"%s\",\"apcu\":\"%s\"}" \
    "$(. /etc/os-release; echo $PRETTY_NAME)" "$(php -r "echo PHP_VERSION;")" "$(nproc)" "'"$MEMORY"'" \
    "$(grep "pool:" /var/log/haxcms-tune.log | sed "s/^ *//")" "$pool" \
    "$(php-fpm8.3 -i 2>/dev/null | grep -E "^opcache.(enable|memory_consumption) " | sed "s/ => .*=> / /" | tr "\n" " ")" \
    "$(php-fpm8.3 -i 2>/dev/null | grep -E "^apc.(enabled|shm_size) " | sed "s/ => .*=> / /" | tr "\n" " ")"' > "$INFO"
cat "$INFO"; echo

taskset -c "$GEN_CPUS" php test/perf/loadtest.php --base-url "http://$IP" --pass "$PASS" \
  --server-cpu-file "$CPU_FILE" --server-cpus "$NCPU" --fpm-status-url "http://$IP:8081/fpm-status" \
  --server-info "$INFO" --start-rate 5 --out "$OUT" "$@"

# PHP-FPM worker memory after the run (KB): the largest worker and the mean
RSS=$(docker exec "$NAME" ps -o rss= -C php-fpm8.3 | sort -n | awk '{a[NR]=$1; s+=$1} END {printf "%d %d", a[NR], s/NR}')
php test/perf/extrapolate.php --results "$OUT" --worker-rss-kb "${RSS% *}" \
  --cores "${TARGET_CORES:-8}" --ram-gb "${TARGET_RAM_GB:-32}" | tee "${OUT%.json}-projection.md"
rm -f "$INFO"
