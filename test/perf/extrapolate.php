#!/usr/bin/env php
<?php
/**
 * Projects a loadtest.php result onto another server: how many visits/s a box
 * with --cores CPUs and --ram-gb RAM should serve before HAXcms gets slow,
 * painful, then fails, if it runs the same software tuned by haxcms-tune.sh.
 *
 *   php test/perf/extrapolate.php --results test/perf/results/load-X.json \
 *     --cores 8 --ram-gb 32 [--worker-rss-kb 52000] [--cpu-speed-ratio 1.0] [--efficiency 0.85]
 *
 * Method (printed with the numbers, so the report explains itself):
 *  1. Server CPU per visit = slope of server CPU against visits/s over the
 *     steps that still met the OK/SLOW level (the intercept is the editors'
 *     background work).
 *  2. Saturation = CPUs x 1000 ms / CPU per visit. HAXcms page renders are
 *     CPU-bound, so this is the hard ceiling; the measured box shows how close
 *     to it each level sits (its "usable fraction").
 *  3. Target ceiling = target cores x per-core rate x --cpu-speed-ratio x
 *     --efficiency (multi-core scaling losses: shared cache and memory
 *     bandwidth, Apache, the kernel; 0.85 by default).
 *  4. Levels on the target: the same usable fractions (conservative), and an
 *     M/M/c queueing estimate (more cores queue less at the same utilisation),
 *     which is the optimistic end.
 *  5. Memory: workers haxcms-tune.sh would configure x the largest worker
 *     measured, plus opcache/APCu, against the RAM.
 * --cpu-speed-ratio: target core speed relative to the test core. Measure it
 * by running loadtest.php with --rates 0.5 --step-seconds 10 on the target and
 * dividing this run's calibration land p50 by the target's.
 */
if (PHP_SAPI !== 'cli') {
  http_response_code(404);
  exit;
}
$opt = getopt('', array('results:', 'cores:', 'ram-gb:', 'worker-rss-kb:', 'cpu-speed-ratio:', 'efficiency:', 'json'));
if (empty($opt['results']) || !is_readable($opt['results'])) {
  fwrite(STDERR, "Usage: php test/perf/extrapolate.php --results <load.json> --cores 8 --ram-gb 32\n");
  exit(1);
}
$r = json_decode(file_get_contents($opt['results']), true);
$cores = (float) (isset($opt['cores']) ? $opt['cores'] : 8);
$ramGb = (float) (isset($opt['ram-gb']) ? $opt['ram-gb'] : 32);
$speed = (float) (isset($opt['cpu-speed-ratio']) ? $opt['cpu-speed-ratio'] : 1.0);
$eff = (float) (isset($opt['efficiency']) ? $opt['efficiency'] : 0.85);
$rssKb = isset($opt['worker-rss-kb']) ? (float) $opt['worker-rss-kb'] : null;
$testCpus = (float) (isset($r['config']['serverCpus']) ? $r['config']['serverCpus'] : 1);
$cfg = $r['config'];

// 1. CPU per visit (least squares over steps that were OK or SLOW)
$xs = $ys = array();
foreach ($r['steps'] as $s) {
  if (in_array($s['verdict'], array('OK', 'SLOW'), true) && $s['serverCpuPct'] !== null) {
    $xs[] = $s['offeredVisitsPerSec'];
    $ys[] = $s['serverCpuPct'] / 100 * $testCpus * 1000; // CPU ms per second
  }
}
if (count($xs) < 2) {
  fwrite(STDERR, "Need at least two OK/SLOW steps with server CPU measured.\n");
  exit(1);
}
$n = count($xs);
$mx = array_sum($xs) / $n;
$my = array_sum($ys) / $n;
$sxy = $sxx = 0;
foreach ($xs as $i => $x) {
  $sxy += ($x - $mx) * ($ys[$i] - $my);
  $sxx += ($x - $mx) * ($x - $mx);
}
$cpuPerVisit = $sxy / $sxx;          // ms of server CPU per visit
$background = $my - $cpuPerVisit * $mx; // ms/s: editors + idle work

// 2. saturation and usable fractions on the test box
$satTest = ($testCpus * 1000 - max(0, $background)) / $cpuPerVisit;
$th = $r['thresholds'];
$frac = function ($v) use ($satTest) {
  return $v === null ? null : $v / $satTest;
};

// 3. target ceiling
$perCore = 1000 / $cpuPerVisit;
$satTarget = ($cores * 1000 * $speed * $eff - max(0, $background)) / $cpuPerVisit;

// 4. M/M/c: the arrival rate at which p95 "page ready" reaches $limitMs
function erlangC($c, $a)
{
  // probability an arrival waits; $a = offered load in servers (lambda/mu)
  $sum = 0.0;
  $term = 1.0;
  for ($k = 0; $k < $c; $k++) {
    if ($k > 0) {
      $term *= $a / $k;
    }
    $sum += $term;
  }
  $last = $term * $a / $c;
  $rho = $a / $c;
  $top = $last / (1 - $rho);
  return $top / ($sum + $top);
}
function mmcRateAt($c, $serviceMs, $limitMs)
{
  $mu = 1000 / $serviceMs;
  $lo = 0.0;
  $hi = $c * $mu * 0.999999;
  for ($i = 0; $i < 80; $i++) {
    $lambda = ($lo + $hi) / 2;
    $pw = erlangC((int) $c, $lambda / $mu);
    $wait95 = $pw <= 0.05 ? 0 : log($pw / 0.05) / ($c * $mu - $lambda) * 1000;
    if ($serviceMs + $wait95 > $limitMs) {
      $hi = $lambda;
    } else {
      $lo = $lambda;
    }
  }
  return $lo;
}
$svcTarget = $cpuPerVisit / ($speed * $eff);
$mmc = array();
foreach (array('slowMs' => 'okUpTo', 'painfulMs' => 'slowUpTo', 'failMs' => 'painfulUpTo') as $limit => $level) {
  $mmc[$level] = mmcRateAt((int) round($cores), $svcTarget, $cfg[$limit]);
}

// 5. memory
$mem = $ramGb * 1024 * 1024; // KB
$workers = max(5, min((int) $cores * 4, (int) floor($mem / 2 / 65536)));
$opcacheApcuMb = 128 + 32;
$ramUse = $rssKb !== null ? ($workers * $rssKb / 1024 + $opcacheApcuMb + 300) : null; // +300 MB Apache/OS

$fmt = function ($v, $d = 1) {
  return $v === null ? 'n/a' : number_format($v, $d);
};
$people = function ($visitsPerSec) use ($fmt) {
  return $visitsPerSec === null ? '' : ' (~' . $fmt($visitsPerSec * 60, 0) . ' active readers*)';
};
$levels = array('okUpTo' => 'OK (page ready p95 ≤ ' . $cfg['slowMs'] . ' ms)',
  'slowUpTo' => 'SLOW but usable (≤ ' . $cfg['painfulMs'] . ' ms)',
  'painfulUpTo' => 'PAINFUL (≤ ' . $cfg['failMs'] . ' ms)');

$o = "# Capacity projection: " . $cores . " cores, " . $ramGb . " GB RAM\n\n";
$o .= "From " . basename($opt['results']) . ' (' . $r['site']['name'] . ', ' . $r['site']['pages'] . " pages; test server "
  . $testCpus . " CPU)\n\n";
$o .= "## Measured on the test server\n\n";
$o .= "- Server CPU per visit: " . $fmt($cpuPerVisit, 2) . " ms (slope over " . $n . " steps), background " . $fmt($background, 0) . " ms/s (editors)\n";
$o .= "- CPU ceiling: " . $fmt($satTest) . " visits/s (" . $fmt($perCore) . " per core)\n";
foreach ($levels as $k => $label) {
  $o .= '- ' . $label . ': up to ' . $fmt($th[$k]) . ' visits/s (' . $fmt($frac($th[$k]) * 100, 0) . "% of the CPU ceiling)\n";
}
$o .= '- FAILING from: ' . $fmt($th['failingFrom']) . " visits/s\n";
if ($th['failingFrom'] === null) {
  $o .= "- This run never reached FAILING, so the conservative column below only says the levels hold at least that far; rerun with higher --rates for real thresholds.\n";
}
$o .= "\n## Projected for " . $cores . " cores / " . $ramGb . " GB\n\n";
$o .= "- CPU ceiling: " . $fmt($satTarget) . " visits/s (" . $cores . " × " . $fmt($perCore) . " × speed " . $speed . " × scaling " . $eff . ")\n\n";
$o .= "| level | conservative (same share of ceiling) | queueing model (M/M/" . (int) $cores . ") |\n|---|---:|---:|\n";
foreach ($levels as $k => $label) {
  $cons = $frac($th[$k]) === null ? null : $frac($th[$k]) * $satTarget;
  $o .= '| ' . $label . ' | ' . $fmt($cons) . $people($cons) . ' | ' . $fmt(min($mmc[$k], $satTarget)) . $people(min($mmc[$k], $satTarget)) . " |\n";
}
$failCons = $th['failingFrom'] === null ? null : $th['failingFrom'] / $satTest * $satTarget;
$o .= '| FAILING from | ' . $fmt($failCons) . ' | ≈ ' . $fmt($satTarget) . " (ceiling) |\n\n";
$o .= "Requests/s = visits/s × 5 (1 PHP page render, site.json, 3 content files).\n";
$o .= "*Active readers: people each opening one fresh page (a server render) per minute and clicking around inside the site; real traffic is burstier, so plan on the OK column.\n\n";
$o .= "## Memory\n\n- haxcms-tune.sh pool on this box: " . $workers . " workers (4 per CPU, capped at half the RAM at 64 MB each)\n";
if ($ramUse !== null) {
  $o .= "- Largest worker measured: " . $fmt($rssKb / 1024, 0) . " MB → all workers busy ≈ " . $fmt($ramUse / 1024, 1) . ' GB of ' . $ramGb . " GB\n";
  $o .= "- RAM is not the limit: CPU saturates long before memory. More workers would not raise page throughput (renders are CPU-bound); they only help requests that wait on disk, git or the site lock (saves).\n";
}
if (isset($opt['json'])) {
  echo json_encode(array('cpuPerVisitMs' => $cpuPerVisit, 'ceilingTest' => $satTest, 'ceilingTarget' => $satTarget,
    'mmc' => $mmc, 'workers' => $workers, 'ramUseMb' => $ramUse), JSON_PRETTY_PRINT) . "\n";
} else {
  echo $o;
}
