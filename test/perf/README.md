# HAXcms PHP load test

How much traffic can a HAXcms PHP server take before it gets slow, then
painful, then fails, and what would a bigger server take? Everything here is
PHP and shell; Docker builds the server.

| file | what it does |
|---|---|
| `docker/Dockerfile` | test server in the production shape: Ubuntu 24.04, Apache event MPM → PHP 8.3-FPM, HAXcms installed by `scripts/haxtheweb.sh`. `scripts/haxcms-tune.sh` runs when the container **starts**, so opcache, APCu and the FPM pool are sized from the CPUs and RAM the container is given. Test-only (fixed password, FPM status page on port 8081). |
| `loadtest.php` | the load generator (curl_multi, no dependencies). Builds a `perf<N>` fixture site, measures unloaded requests, then ramps visitor arrivals until the server fails, with two editors saving in the background. |
| `lib/Fixture.php` | the `perf<N>` fixture: same seeded generator as haxcms-nodejs `test/perf/fixture.cjs`, byte-identical output, so both backends measure the same site. |
| `extrapolate.php` | projects a result onto another server (`--cores`, `--ram-gb`). |
| `run.sh` | all of the above in one command. |

## Run it

```bash
bash test/perf/run.sh                       # server on CPU 1, generator on CPU 0
SERVER_CPUS=1-7 GEN_CPUS=0 MEMORY=24g bash test/perf/run.sh   # an 8-core box: measure 7 cores directly
bash test/perf/run.sh --site perf2000 --rates 10,20,40,60     # extra args go to loadtest.php
```

Keep the generator off the server's CPUs (`SERVER_CPUS` / `GEN_CPUS`): on
shared CPUs its own work counts against the server. Each step reports the
generator's CPU and lag, so you can see when it is the bottleneck.

Other modes: `--visit page` (only the page landing: pages/s, comparable with
other CMSs), `--visitor-login` (every landing carries a login cookie, so the
page cache never answers it), and `--url-list <file>` (land on any URLs, any
CMS). `DOCKER_RUN_FLAGS="-e HAXCMS_PAGE_CACHE=off"` runs the server without
the page cache (`system/backend/php/lib/PageCache.php`), which is on by
default; `-e HAXCMS_PAGE_CACHE=disk` forces its disk store.

## What is measured

- **Visit** (the unit of load): land on a deep page (PHP renders the HTML),
  then `site.json`, then three in-site clicks (page content files, served by
  Apache without PHP) a second apart. Each visit opens its own connection.
  Build JS/CSS is left out: browsers cache it and production serves it from a
  CDN path.
- **Page ready**: land + `site.json`, what a visitor waits for.
- **Open loop**: visits arrive at the step's rate (Poisson) whether or not
  the server keeps up, like real visitors. Closed-loop tools slow down with
  the server and hide the cliff.
- **Levels** (page-ready p95): OK ≤ 1 s, SLOW ≤ 3 s, PAINFUL ≤ 10 s, FAILING
  above that or with > 1% errors (timeouts at 30 s count as errors).
- Per step: requests/s served, p50/p95/p99, p95 in the first and second half
  (a second half much slower than the first means the queue is growing
  without bound, so the rate cannot be sustained), errors by type and code,
  editors' save latency, server CPU (from the container's cgroup), FPM busy
  workers and queue.

## Reading the projection

`extrapolate.php` fits server CPU per visit across the healthy steps. Page
renders are CPU-bound, so CPUs ÷ CPU-per-visit is the ceiling; the measured
run shows where each level sits against it. On a bigger box it scales the
ceiling by cores × `--cpu-speed-ratio` × `--efficiency` (0.85 by default)
and gives two columns: the same share of the ceiling (conservative) and an
M/M/c queueing estimate (optimistic). The cheapest way to replace the
estimate with a measurement is to run `run.sh` on the target box itself.

Not covered: HTTPS (handshakes add CPU per new visitor), HAXiam's
multi-tenant layer, and static asset traffic when Apache serves the build
itself.
