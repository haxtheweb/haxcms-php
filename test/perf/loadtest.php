#!/usr/bin/env php
<?php
/**
 * HAXcms PHP load test: at what traffic does a HAXcms server stop being
 * pleasant, then painful, then fail? Open-loop (arrivals keep coming whether
 * or not the server keeps up, like real visitors), stepped up until it breaks.
 * Pure PHP (curl_multi), no dependencies. See test/perf/README.md.
 *
 *   php test/perf/loadtest.php --base-url http://172.17.0.2 --pass <password> [options]
 *
 * What one "visit" is (the unit of load):
 *   1. GET a deep page's route        server-rendered HTML (PHP renders it)
 *   2. GET site.json                  right after, as the page boots
 *   3. GET 3 page content files       in-site clicks, --think seconds apart
 * Each visit opens a fresh connection (keep-alive within the visit). Static
 * build assets (JS/CSS) are left out: browsers cache them and production
 * serves them from a CDN path; they never reach PHP.
 * "Page ready" = steps 1+2, what a visitor waits for before they see the page.
 *
 * In the background, --editors signed-in editors (default 2, the most this
 * deployment sees at once) each read an item, then save their own page, then
 * wait --editor-think seconds, all through the ramp, so save latency under
 * visitor load is measured too.
 *
 * Options
 *   --base-url <url>        server (required)
 *   --user <name>           HAXcms user (default admin), --pass <password> (required,
 *                           or HAXCMS_PERF_PASSWORD)
 *   --site <perfN>          fixture site, created if missing (default perf500)
 *   --sites-dir <dir>       URL folder sites live under (default: auto, _sites or sites)
 *   --rates <list>          visits/s per step, e.g. 1,2,4,8 (default: auto ramp,
 *                           --start-rate x --factor until it fails twice or --max-rate)
 *   --start-rate <n>        default 1     --factor <n>  default 1.3   --max-rate <n> default 400
 *   --step-seconds <n>      seconds per step (default 30)
 *   --think <s>             seconds between in-site clicks (default 1)
 *   --visit page            a visit is only the page landing (no site.json, no
 *                           clicks): pages/s, comparable with other systems
 *   --visitor-cookie <c>    Cookie header visitors send on the landing, e.g. a
 *                           HAXcms login cookie (signed-in readers, which no page
 *                           cache may serve)
 *   --visitor-login         log in once and send that login cookie
 *                           (haxcms_refresh_token) with every landing: readers
 *                           with a session, as on a site that requires login
 *   --url-list <file>       land on these URLs (one per line) instead of the
 *                           fixture's pages: any site, any CMS; use with --visit
 *                           page (implied, with no editors and no calibration)
 *   --editors <n>           background editors (default 2; 0 for none)
 *   --editor-think <s>      seconds between an editor's saves (default 10)
 *   --timeout <s>           a request slower than this is an error (default 30)
 *   --slow-ms <n>           page-ready p95 above this = SLOW (default 1000)
 *   --painful-ms <n>        page-ready p95 above this = PAINFUL (default 3000)
 *   --fail-ms <n>           page-ready p95 above this = FAILING (default 10000)
 *   --fail-errors <ratio>   error share above this = FAILING (default 0.01)
 *   --server-cpu-file <p>   the server's cgroup CPU counter (cpuacct.usage or
 *                           cpu.stat), to report server CPU and CPU per request
 *   --server-cpus <n>       CPUs the server has (for CPU %), default 1
 *   --fpm-status-url <url>  PHP-FPM status page (pm.status_path) to sample each second
 *   --server-info <file>    JSON about the server, copied into the results
 *   --calibrate <n>         unloaded serial requests per type first (default 60; 0 skips)
 *   --out <file>            results JSON (default test/perf/results/load-<time>.json),
 *                           markdown report next to it
 *
 * Run the generator on CPUs the server does not use (see run.sh), or its own
 * CPU use is counted against the server. Writes only to the fixture site.
 */
if (PHP_SAPI !== 'cli') {
  http_response_code(404);
  exit;
}
if (!function_exists('curl_multi_init')) {
  fwrite(STDERR, "The curl extension is required.\n");
  exit(1);
}
require __DIR__ . '/lib/Fixture.php';

// ------------------------------------------------------------------ options

$opt = getopt('', array(
  'base-url:', 'user:', 'pass:', 'visit:', 'visitor-cookie:', 'visitor-login', 'url-list:', 'site:', 'sites-dir:', 'rates:', 'start-rate:', 'factor:',
  'max-rate:', 'step-seconds:', 'think:', 'editors:', 'editor-think:', 'timeout:', 'slow-ms:',
  'painful-ms:', 'fail-ms:', 'fail-errors:', 'server-cpu-file:', 'server-cpus:',
  'fpm-status-url:', 'server-info:', 'calibrate:', 'out:', 'help',
));
// an option given twice (run.sh defaults, then yours): the last one wins
foreach ($opt as $k => $v) {
  if (is_array($v)) {
    $opt[$k] = end($v);
  }
}
if (isset($opt['help']) || empty($opt['base-url'])) {
  fwrite(STDERR, "Usage: php test/perf/loadtest.php --base-url <url> --pass <password> [options]\n(see the header of this file)\n");
  exit(isset($opt['help']) ? 0 : 1);
}
$cfg = array(
  'baseUrl' => rtrim($opt['base-url'], '/'),
  'user' => isset($opt['user']) ? $opt['user'] : 'admin',
  'pass' => isset($opt['pass']) ? $opt['pass'] : (string) getenv('HAXCMS_PERF_PASSWORD'),
  'site' => isset($opt['site']) ? $opt['site'] : 'perf500',
  'sitesDir' => isset($opt['sites-dir']) ? trim($opt['sites-dir'], '/') : null,
  'rates' => isset($opt['rates']) ? array_map('floatval', explode(',', $opt['rates'])) : null,
  'startRate' => (float) (isset($opt['start-rate']) ? $opt['start-rate'] : 1),
  'factor' => (float) (isset($opt['factor']) ? $opt['factor'] : 1.3),
  'maxRate' => (float) (isset($opt['max-rate']) ? $opt['max-rate'] : 400),
  'stepSeconds' => (float) (isset($opt['step-seconds']) ? $opt['step-seconds'] : 30),
  'think' => (float) (isset($opt['think']) ? $opt['think'] : 1),
  'visit' => isset($opt['visit']) && $opt['visit'] === 'page' ? 'page' : 'full',
  'visitorCookie' => isset($opt['visitor-cookie']) ? (string) $opt['visitor-cookie'] : '',
  'urlList' => isset($opt['url-list']) ? array_values(array_filter(array_map('trim', file($opt['url-list'])))) : null,
  'editors' => (int) (isset($opt['editors']) ? $opt['editors'] : 2),
  'editorThink' => (float) (isset($opt['editor-think']) ? $opt['editor-think'] : 10),
  'timeout' => (float) (isset($opt['timeout']) ? $opt['timeout'] : 30),
  'slowMs' => (float) (isset($opt['slow-ms']) ? $opt['slow-ms'] : 1000),
  'painfulMs' => (float) (isset($opt['painful-ms']) ? $opt['painful-ms'] : 3000),
  'failMs' => (float) (isset($opt['fail-ms']) ? $opt['fail-ms'] : 10000),
  'failErrors' => (float) (isset($opt['fail-errors']) ? $opt['fail-errors'] : 0.01),
  'cpuFile' => isset($opt['server-cpu-file']) ? $opt['server-cpu-file'] : null,
  'serverCpus' => (float) (isset($opt['server-cpus']) ? $opt['server-cpus'] : 1),
  'fpmStatusUrl' => isset($opt['fpm-status-url']) ? $opt['fpm-status-url'] : null,
  'serverInfo' => isset($opt['server-info']) ? $opt['server-info'] : null,
  'calibrate' => (int) (isset($opt['calibrate']) ? $opt['calibrate'] : 60),
  'out' => isset($opt['out']) ? $opt['out'] : __DIR__ . '/results/load-' . date('Ymd-His') . '.json',
);
if ($cfg['pass'] === '' && !isset($opt['url-list'])) {
  fwrite(STDERR, "Give the password with --pass or HAXCMS_PERF_PASSWORD.\n");
  exit(1);
}
mt_srand(3293);

function say($msg)
{
  fwrite(STDOUT, '[perf:load] ' . $msg . "\n");
}

// ------------------------------------------------------- blocking HTTP (setup)

function http($method, $url, $headers = array(), $json = null, $timeout = 600)
{
  $ch = curl_init($url);
  $h = array('Accept: application/json');
  foreach ($headers as $k => $v) {
    $h[] = $k . ': ' . $v;
  }
  if ($json !== null) {
    $h[] = 'Content-Type: application/json';
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json));
  }
  curl_setopt_array($ch, array(
    CURLOPT_CUSTOMREQUEST => $method,
    CURLOPT_HTTPHEADER => $h,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => $timeout,
    CURLOPT_ENCODING => '',
  ));
  $t0 = microtime(true);
  $body = curl_exec($ch);
  $ms = (microtime(true) - $t0) * 1000;
  $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  curl_close($ch);
  return array('status' => $status, 'body' => $body === false ? '' : $body, 'ms' => $ms,
    'json' => json_decode($body === false ? '' : $body, true));
}

function login(array $cfg, $site = null)
{
  $payload = array('username' => $cfg['user'], 'password' => $cfg['pass']);
  if ($site) {
    $payload['site'] = array('name' => $site);
  }
  $r = http('POST', $cfg['baseUrl'] . '/system/api/v1/session/login', array(), $payload);
  if ($r['status'] !== 200 || empty($r['json']['jwt'])) {
    throw new RuntimeException('login failed: HTTP ' . $r['status'] . ' ' . substr($r['body'], 0, 200));
  }
  return $r['json'];
}

/** Log in and return the Cookie header value the browser would then send. */
function loginCookie(array $cfg)
{
  $cookies = array();
  $ch = curl_init($cfg['baseUrl'] . '/system/api/v1/session/login');
  curl_setopt_array($ch, array(
    CURLOPT_POSTFIELDS => json_encode(array('username' => $cfg['user'], 'password' => $cfg['pass'])),
    CURLOPT_HTTPHEADER => array('Content-Type: application/json', 'Accept: application/json'),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$cookies) {
      if (preg_match('/^Set-Cookie:\s*([^=;\s]+)=([^;]*)/i', $line, $m) && $m[2] !== '') {
        $cookies[$m[1]] = $m[1] . '=' . $m[2];
      }
      return strlen($line);
    },
  ));
  curl_exec($ch);
  curl_close($ch);
  if (!$cookies) {
    throw new RuntimeException('login set no cookie');
  }
  return implode('; ', $cookies);
}

function siteHeaders(array $session)
{
  return array(
    'Authorization' => 'Bearer ' . $session['jwt'],
    'X-HAXCMS-User-Token' => isset($session['userToken']) ? $session['userToken'] : '',
    'X-HAXCMS-Site-Token' => isset($session['siteToken']) ? $session['siteToken'] : '',
    'X-HAX-Actor' => 'agent',
  );
}

function fetchItems(array $cfg, $sitesDir)
{
  $r = http('GET', $cfg['baseUrl'] . '/' . $sitesDir . '/' . $cfg['site'] . '/site.json');
  if ($r['status'] !== 200 || !isset($r['json']['items']) || !is_array($r['json']['items'])) {
    return null;
  }
  return $r['json']['items'];
}

function ensureFixture(array &$cfg)
{
  $dirs = $cfg['sitesDir'] ? array($cfg['sitesDir']) : array('_sites', 'sites');
  foreach ($dirs as $dir) {
    $items = fetchItems($cfg, $dir);
    if ($items) {
      $cfg['sitesDir'] = $dir;
      say('reusing ' . $cfg['site'] . ' (' . count($items) . ' items) under /' . $dir . '/');
      return $items;
    }
  }
  $shape = PerfFixture::shape($cfg['site']);
  say('creating fixture ' . $cfg['site'] . ' (' . $shape['size'] . ' pages)');
  $session = login($cfg);
  $r = http('POST', $cfg['baseUrl'] . '/system/api/v1/sites', siteHeaders($session), array(
    'site' => array('name' => $cfg['site'], 'description' => 'perf fixture ' . $cfg['site'], 'theme' => 'clean-two'),
    'build' => array('type' => 'website', 'structure' => 'course'),
  ));
  if ($r['status'] !== 200) {
    throw new RuntimeException('createSite failed: HTTP ' . $r['status'] . ' ' . substr($r['body'], 0, 300));
  }
  if (!$cfg['sitesDir']) {
    foreach (array('_sites', 'sites') as $dir) {
      if (fetchItems($cfg, $dir) !== null) {
        $cfg['sitesDir'] = $dir;
        break;
      }
    }
    if (!$cfg['sitesDir']) {
      throw new RuntimeException('created the site but cannot find its site.json; pass --sites-dir');
    }
  }
  $siteSession = login($cfg, $cfg['site']);
  $batches = PerfFixture::batches(PerfFixture::outline($shape), 250);
  $url = $cfg['baseUrl'] . '/' . $cfg['sitesDir'] . '/' . $cfg['site'] . '/x/api/v1/items';
  foreach ($batches as $i => $batch) {
    $r = http('POST', $url, siteHeaders($siteSession), array('site' => array('name' => $cfg['site']), 'items' => $batch));
    if ($r['status'] !== 200) {
      throw new RuntimeException('bulk create failed (batch ' . ($i + 1) . '): HTTP ' . $r['status'] . ' ' . substr($r['body'], 0, 300));
    }
    say('  batch ' . ($i + 1) . '/' . count($batches) . ' (' . count($batch) . ' items, ' . round($r['ms']) . ' ms)');
  }
  $items = fetchItems($cfg, $cfg['sitesDir']);
  if (!$items || count($items) < $shape['size']) {
    throw new RuntimeException('fixture is missing items after create');
  }
  return $items;
}

// ------------------------------------------------------------------ stats

function pct(array $values, $p)
{
  if (!$values) {
    return null;
  }
  sort($values);
  $i = (int) max(0, min(count($values) - 1, ceil($p / 100 * count($values)) - 1));
  return round($values[$i], 1);
}

function summary(array $values)
{
  return array('n' => count($values), 'p50' => pct($values, 50), 'p95' => pct($values, 95),
    'p99' => pct($values, 99), 'max' => $values ? round(max($values), 1) : null);
}

/** user + system CPU of this process, in ms */
function ruMs(array $ru)
{
  return ($ru['ru_utime.tv_sec'] + $ru['ru_stime.tv_sec']) * 1000 + ($ru['ru_utime.tv_usec'] + $ru['ru_stime.tv_usec']) / 1000;
}

function readCpuNs($file)
{
  if (!$file || !is_readable($file)) {
    return null;
  }
  $raw = trim((string) @file_get_contents($file));
  if (preg_match('/usage_usec\s+(\d+)/', $raw, $m)) {
    return (float) $m[1] * 1000;
  }
  return is_numeric($raw) ? (float) $raw : null;
}

// ------------------------------------------------------------ the open loop

/**
 * Drives curl_multi with a timer queue. Each request is a context array; when
 * it finishes, its 'done' callback runs with (ctx, ok, latencyMs, status).
 */
final class Loop
{
  public $mh;
  private $live = array();
  private $timers;
  private $seq = 0;
  public $timeout;
  /** false while draining: nothing new gets scheduled after a step ends */
  private $accepting = true;

  public function __construct($timeout)
  {
    $this->mh = curl_multi_init();
    if (defined('CURLMOPT_MAX_TOTAL_CONNECTIONS')) {
      curl_multi_setopt($this->mh, CURLMOPT_MAX_TOTAL_CONNECTIONS, 0);
    }
    $this->timers = new SplPriorityQueue();
    $this->timers->setExtractFlags(SplPriorityQueue::EXTR_BOTH);
    $this->timeout = $timeout;
  }

  public function at($time, callable $fn)
  {
    if (!$this->accepting) {
      return;
    }
    // SplPriorityQueue is a max-heap: negate the time, break ties by order
    $this->timers->insert($fn, array(-$time, -(++$this->seq)));
  }

  public function inFlight()
  {
    return count($this->live);
  }

  /** Start one request on $ch (a handle reused for keep-alive, or a new one). */
  public function send($ch, $method, $url, array $headers, $body, array $ctx)
  {
    curl_reset($ch);
    $h = array();
    foreach ($headers as $k => $v) {
      $h[] = $k . ': ' . $v;
    }
    $opts = array(
      CURLOPT_URL => $url,
      CURLOPT_CUSTOMREQUEST => $method,
      CURLOPT_HTTPHEADER => $h,
      CURLOPT_ENCODING => '',
      CURLOPT_TIMEOUT_MS => (int) ($this->timeout * 1000),
      CURLOPT_CONNECTTIMEOUT_MS => (int) ($this->timeout * 1000),
      CURLOPT_NOSIGNAL => true,
    );
    if ($body !== null) {
      $opts[CURLOPT_POSTFIELDS] = $body;
    }
    if (!empty($ctx['keepBody'])) {
      $opts[CURLOPT_RETURNTRANSFER] = true;
    } else {
      $opts[CURLOPT_WRITEFUNCTION] = static function ($c, $data) {
        return strlen($data);
      };
    }
    curl_setopt_array($ch, $opts);
    $ctx['ch'] = $ch;
    $ctx['started'] = microtime(true);
    if (!isset($ctx['scheduled'])) {
      $ctx['scheduled'] = $ctx['started'];
    }
    $this->live[spl_object_id($ch)] = $ctx;
    curl_multi_add_handle($this->mh, $ch);
  }

  /** Run until $until (absolute time) or, with $until null, until idle. */
  public function run($until)
  {
    while (true) {
      $now = microtime(true);
      while (!$this->timers->isEmpty()) {
        $top = $this->timers->top();
        if (-$top['priority'][0] > $now) {
          break;
        }
        $this->timers->extract();
        ($top['data'])();
      }
      do {
        $st = curl_multi_exec($this->mh, $running);
      } while ($st === CURLM_CALL_MULTI_PERFORM);
      while ($info = curl_multi_info_read($this->mh)) {
        $ch = $info['handle'];
        $id = spl_object_id($ch);
        if (!isset($this->live[$id])) {
          continue;
        }
        $ctx = $this->live[$id];
        unset($this->live[$id]);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $ok = $info['result'] === CURLE_OK && $status >= 200 && $status < 300;
        if (!empty($ctx['keepBody'])) {
          $ctx['body'] = curl_multi_getcontent($ch);
        }
        curl_multi_remove_handle($this->mh, $ch);
        $ms = (microtime(true) - $ctx['scheduled']) * 1000;
        ($ctx['done'])($ctx, $ok, $ms, $info['result'] !== CURLE_OK ? 'curl' . $info['result'] : $status);
      }
      $now = microtime(true);
      if ($until !== null && $now >= $until) {
        return;
      }
      if ($until === null && !$this->live && $this->timers->isEmpty()) {
        return;
      }
      $next = $until === null ? $now + 0.05 : $until;
      if (!$this->timers->isEmpty()) {
        $next = min($next, -$this->timers->top()['priority'][0]);
      }
      $wait = max(0.0, min(0.01, $next - $now));
      if ($this->live) {
        if (curl_multi_select($this->mh, $wait) === -1 && $wait > 0) {
          usleep((int) ($wait * 1e6));
        }
      } elseif ($wait > 0) {
        usleep((int) ($wait * 1e6));
      }
    }
  }

  /**
   * End a step: drop pending timers, schedule nothing new (visitors' next
   * clicks, editors' next saves), and let what is in flight finish or time out.
   */
  public function drain()
  {
    $this->accepting = false;
    $this->timers = new SplPriorityQueue();
    $this->timers->setExtractFlags(SplPriorityQueue::EXTR_BOTH);
    $this->run(null);
    $this->accepting = true;
  }
}

/** One step: visitors arriving at $rate visits/s for $seconds, plus editors. */
function runStep(Loop $loop, array $cfg, array $ctx, $rate, $seconds)
{
  $rec = array('land' => array(), 'siteJson' => array(), 'navigate' => array(), 'ready' => array(),
    'read' => array(), 'save' => array(), 'landFirstHalf' => array(), 'landSecondHalf' => array(),
    'lag' => array());
  $err = array('land' => 0, 'siteJson' => 0, 'navigate' => 0, 'read' => 0, 'save' => 0);
  $codes = array();
  $count = array('visits' => 0, 'requests' => 0, 'ok' => 0);
  $fpm = array('maxActive' => 0, 'maxQueue' => 0, 'childrenReachedStart' => null, 'childrenReachedEnd' => null, 'samples' => 0);
  $t0 = microtime(true);
  $end = $t0 + $seconds;
  $mid = $t0 + $seconds / 2;
  $deep = $ctx['deep'];
  $base = $ctx['siteBase'];

  $note = function ($type, $ok, $ms, $code, $scheduled) use (&$rec, &$err, &$codes, &$count, $mid) {
    $count['requests']++;
    if ($ok) {
      $count['ok']++;
      $rec[$type][] = $ms;
      if ($type === 'land') {
        $rec[$scheduled < $mid ? 'landFirstHalf' : 'landSecondHalf'][] = $ms;
      }
    } else {
      $err[$type]++;
      $codes[(string) $code] = (isset($codes[(string) $code]) ? $codes[(string) $code] : 0) + 1;
      // a failed request still cost the visitor its wait: count it in latency
      $rec[$type][] = $ms;
    }
  };

  // visitors -------------------------------------------------------------
  $startVisit = function ($scheduled) use ($loop, $cfg, $base, $deep, &$count, $note, &$rec) {
    $count['visits']++;
    $n = mt_rand(0, count($deep) - 1);
    $ch = curl_init();
    $visitStart = $scheduled;
    $navs = array($deep[($n + 1) % count($deep)], $deep[($n + 7) % count($deep)], $deep[($n + 13) % count($deep)]);
    $nav = function ($i) use (&$nav, $loop, $ch, $base, $navs, $note, $cfg) {
      if ($i >= count($navs)) {
        curl_close($ch);
        return;
      }
      $go = function () use ($i, &$nav, $loop, $ch, $base, $navs, $note) {
        $loop->send($ch, 'GET', $base . $navs[$i]['location'], array('Accept' => '*/*'), null, array(
          'done' => function ($c, $ok, $ms, $code) use ($i, &$nav, $note, $ch) {
            $note('navigate', $ok, $ms, $code, $c['scheduled']);
            if ($ok) {
              $nav($i + 1);
            } else {
              curl_close($ch);
            }
          },
        ));
      };
      $loop->at(microtime(true) + $cfg['think'], $go);
    };
    $landHeaders = array('Accept' => 'text/html');
    if ($cfg['visitorCookie'] !== '') {
      $landHeaders['Cookie'] = $cfg['visitorCookie'];
    }
    $landUrl = $cfg['urlList'] ? $cfg['urlList'][$n % count($cfg['urlList'])] : $base . $deep[$n]['slug'];
    $loop->send($ch, 'GET', $landUrl, $landHeaders, null, array(
      'scheduled' => $scheduled,
      'done' => function ($c, $ok, $ms, $code) use ($loop, $ch, $base, $note, $nav, &$rec, $visitStart, $cfg) {
        $rec['lag'][] = ($c['started'] - $c['scheduled']) * 1000;
        $note('land', $ok, $ms, $code, $c['scheduled']);
        if (!$ok || $cfg['visit'] === 'page') {
          if ($ok) {
            $rec['ready'][] = (microtime(true) - $visitStart) * 1000;
          }
          curl_close($ch);
          return;
        }
        $loop->send($ch, 'GET', $base . 'site.json', array('Accept' => 'application/json'), null, array(
          'done' => function ($c2, $ok2, $ms2, $code2) use ($note, $nav, &$rec, $visitStart, $ch) {
            $note('siteJson', $ok2, $ms2, $code2, $c2['scheduled']);
            if ($ok2) {
              $rec['ready'][] = (microtime(true) - $visitStart) * 1000;
              $nav(0);
            } else {
              curl_close($ch);
            }
          },
        ));
      },
    ));
  };
  // Poisson arrivals: exponential gaps, scheduled ahead of time so a busy
  // generator cannot quietly slow the arrival rate (lag is reported).
  $t = $t0;
  $arrive = function () use (&$arrive, &$t, $rate, $loop, $end, $startVisit) {
    $scheduled = $t;
    $startVisit($scheduled);
    $t += -log(max(1e-12, mt_rand() / mt_getrandmax())) / $rate;
    if ($t < $end) {
      $loop->at($t, $arrive);
    }
  };
  if ($rate > 0) {
    $loop->at($t, $arrive);
  }

  // editors --------------------------------------------------------------
  // one scope per editor, so each editor's closures keep their own state
  $startEditor = function ($e) use ($loop, $cfg, $ctx, $base, $note, $t0) {
    $page = $ctx['editorPages'][$e % count($ctx['editorPages'])];
    $ch = curl_init();
    $i = 0;
    $cycle = function () use (&$cycle, $loop, $ch, $cfg, $ctx, $page, $base, $note, $e, &$i) {
      $headers = siteHeaders($ctx['session']) + array('Accept' => 'application/json');
      $loop->send($ch, 'GET', $base . 'x/api/v1/items/' . $page['id'], $headers, null, array(
        'done' => function ($c, $ok, $ms, $code) use (&$cycle, $loop, $ch, $cfg, $page, $base, $note, $e, &$i, $headers) {
          $note('read', $ok, $ms, $code, $c['scheduled']);
          $loop->at(microtime(true) + 2, function () use (&$cycle, $loop, $ch, $cfg, $page, $base, $note, $e, &$i, $headers) {
            $i++;
            $body = json_encode(array('site' => array('name' => $cfg['site']),
              'body' => '<page-break published></page-break><p data-perf-marker="save-' . $e . '-' . $i . '">perf save ' . $e . '-' . $i . '</p>'));
            $loop->send($ch, 'PATCH', $base . 'x/api/v1/content/' . $page['id'], $headers + array('Content-Type' => 'application/json'), $body, array(
              'done' => function ($c, $ok, $ms, $code) use (&$cycle, $loop, $cfg, $note) {
                $note('save', $ok, $ms, $code, $c['scheduled']);
                $loop->at(microtime(true) + $cfg['editorThink'], $cycle);
              },
            ));
          });
        },
      ));
    };
    // stagger editors so their saves do not line up
    $loop->at($t0 + 0.5 + $e * ($cfg['editorThink'] / max(1, $cfg['editors'])), $cycle);
  };
  for ($e = 0; $e < $cfg['editors']; $e++) {
    $startEditor($e);
  }

  // FPM status, once a second -------------------------------------------
  if ($cfg['fpmStatusUrl']) {
    $sch = curl_init();
    $poll = function () use (&$poll, $loop, $sch, $cfg, &$fpm) {
      $loop->send($sch, 'GET', $cfg['fpmStatusUrl'] . (strpos($cfg['fpmStatusUrl'], '?') === false ? '?json' : '&json'), array(), null, array(
        'keepBody' => true,
        'done' => function ($c, $ok, $ms, $code) use (&$poll, $loop, &$fpm) {
          $s = $ok ? json_decode($c['body'], true) : null;
          if (is_array($s)) {
            $fpm['samples']++;
            $fpm['maxActive'] = max($fpm['maxActive'], (int) $s['active processes']);
            $fpm['maxQueue'] = max($fpm['maxQueue'], (int) $s['listen queue']);
            if ($fpm['childrenReachedStart'] === null) {
              $fpm['childrenReachedStart'] = (int) $s['max children reached'];
            }
            $fpm['childrenReachedEnd'] = (int) $s['max children reached'];
            $fpm['totalProcesses'] = (int) $s['total processes'];
          }
          $loop->at(microtime(true) + 1, $poll);
        },
      ));
    };
    $loop->at($t0, $poll);
  }

  $cpu0 = readCpuNs($cfg['cpuFile']);
  $ru0 = getrusage();
  $loop->run($end);
  $cpu1 = readCpuNs($cfg['cpuFile']);
  $ru1 = getrusage();
  $wall = microtime(true) - $t0;
  $loop->drain();
  $drained = microtime(true) - $t0 - $wall;

  $errors = array_sum($err);
  $result = array(
    'rate' => $rate,
    'seconds' => round($wall, 2),
    'drainSeconds' => round($drained, 2),
    'visits' => $count['visits'],
    'offeredVisitsPerSec' => round($count['visits'] / $wall, 2),
    'requests' => $count['requests'],
    'okPerSec' => round($count['ok'] / $wall, 2),
    'errors' => $errors,
    'errorRate' => $count['requests'] ? round($errors / $count['requests'], 4) : 0,
    'errorCodes' => $codes,
    'errorsByType' => $err,
    'ready' => summary($rec['ready']),
    'land' => summary($rec['land']),
    'landP95FirstHalf' => pct($rec['landFirstHalf'], 95),
    'landP95SecondHalf' => pct($rec['landSecondHalf'], 95),
    'siteJson' => summary($rec['siteJson']),
    'navigate' => summary($rec['navigate']),
    'read' => summary($rec['read']),
    'save' => summary($rec['save']),
    'generatorLagP95' => pct($rec['lag'], 95),
    'generatorCpuPct' => round((ruMs($ru1) - ruMs($ru0)) / 10 / max(0.001, $wall), 1),
    'serverCpuPct' => ($cpu0 !== null && $cpu1 !== null) ? round(($cpu1 - $cpu0) / 1e9 / $wall / $cfg['serverCpus'] * 100, 1) : null,
    'fpm' => $fpm['samples'] ? array('maxActive' => $fpm['maxActive'], 'maxListenQueue' => $fpm['maxQueue'],
      'maxChildrenReached' => $fpm['childrenReachedEnd'] - $fpm['childrenReachedStart'], 'workers' => $fpm['totalProcesses']) : null,
  );
  $result['verdict'] = verdict($cfg, $result);
  return $result;
}

function verdict(array $cfg, array $r)
{
  $p95 = $r['ready']['p95'];
  if ($p95 === null) {
    return 'FAILING';
  }
  if ($r['errorRate'] > $cfg['failErrors'] || $p95 > $cfg['failMs']) {
    return 'FAILING';
  }
  if ($p95 > $cfg['painfulMs'] || $r['errorRate'] > $cfg['failErrors'] / 10) {
    return 'PAINFUL';
  }
  if ($p95 > $cfg['slowMs']) {
    return 'SLOW';
  }
  return 'OK';
}

/** Unloaded, serial: latency and (with --server-cpu-file) server CPU per request. */
function calibrate(array $cfg, array $ctx, $n)
{
  $out = array();
  $headers = siteHeaders($ctx['session']);
  $deep = $ctx['deep'];
  $page = $ctx['editorPages'][0];
  $kinds = array(
    'land' => function ($i) use ($ctx, $deep) {
      return http('GET', $ctx['siteBase'] . $deep[($i * 37) % count($deep)]['slug'], array('Accept' => 'text/html'));
    },
    'siteJson' => function ($i) use ($ctx) {
      return http('GET', $ctx['siteBase'] . 'site.json');
    },
    'navigate' => function ($i) use ($ctx, $deep) {
      return http('GET', $ctx['siteBase'] . $deep[($i * 37) % count($deep)]['location'], array('Accept' => '*/*'));
    },
    'read' => function ($i) use ($ctx, $page, $headers) {
      return http('GET', $ctx['siteBase'] . 'x/api/v1/items/' . $page['id'], $headers);
    },
    'save' => function ($i) use ($cfg, $ctx, $page, $headers) {
      return http('PATCH', $ctx['siteBase'] . 'x/api/v1/content/' . $page['id'], $headers, array(
        'site' => array('name' => $cfg['site']),
        'body' => '<page-break published></page-break><p data-perf-marker="cal-' . $i . '">perf cal ' . $i . '</p>'));
    },
  );
  foreach ($kinds as $kind => $fn) {
    $count = $kind === 'save' ? max(5, (int) ($n / 3)) : $n;
    for ($i = 0; $i < 3; $i++) {
      $fn($i); // warm opcache/APCu and the page cache
    }
    $ms = array();
    $bad = 0;
    $cpu0 = readCpuNs($cfg['cpuFile']);
    for ($i = 0; $i < $count; $i++) {
      $r = $fn($i + 3);
      $ms[] = $r['ms'];
      if ($r['status'] !== 200) {
        $bad++;
      }
    }
    $cpu1 = readCpuNs($cfg['cpuFile']);
    $out[$kind] = summary($ms) + array(
      'errors' => $bad,
      'cpuMsPerRequest' => ($cpu0 !== null && $cpu1 !== null) ? round(($cpu1 - $cpu0) / 1e6 / $count, 2) : null,
    );
    say(sprintf('  %-9s p50 %7.1f ms  p95 %7.1f ms  cpu %s ms/req%s', $kind, $out[$kind]['p50'], $out[$kind]['p95'],
      $out[$kind]['cpuMsPerRequest'] === null ? '?' : $out[$kind]['cpuMsPerRequest'], $bad ? "  ($bad errors)" : ''));
  }
  return $out;
}

// --------------------------------------------------------------------- main

if ($cfg['urlList']) {
  // any site, any CMS: no fixture, no editors, no calibration
  $cfg['editors'] = 0;
  $cfg['calibrate'] = 0;
  $cfg['visit'] = 'page';
  $items = array();
  $ctx = array('siteBase' => $cfg['baseUrl'] . '/', 'deep' => array_fill(0, count($cfg['urlList']), array()),
    'editorPages' => array(array()), 'session' => array());
  $probe = http('GET', $cfg['urlList'][0], array('Accept' => 'text/html'));
} else {
  $items = ensureFixture($cfg);
  $deep = array_values(array_filter($items, function ($it) {
    return isset($it['indent']) && (int) $it['indent'] >= 2;
  }));
  if (count($deep) < max(4, $cfg['editors'] + 1)) {
    fwrite(STDERR, "The fixture has too few deep pages.\n");
    exit(1);
  }
  // Editors own the last pages of the outline and visitors never land on them:
  // saving a page whose slug is not canonical (the fixture's are flat) moves it
  // to its nested canonical slug (haxtheweb/issues#3466), so its old URL 404s.
  $editorPages = array_slice($deep, -max(1, $cfg['editors']));
  $ctx = array(
    'siteBase' => $cfg['baseUrl'] . '/' . $cfg['sitesDir'] . '/' . $cfg['site'] . '/',
    'deep' => array_slice($deep, 0, count($deep) - count($editorPages)),
    'editorPages' => $editorPages,
    'session' => login($cfg, $cfg['site']),
  );
  $probe = http('GET', $ctx['siteBase'] . $deep[0]['slug'], array('Accept' => 'text/html'));
  if ($probe['status'] !== 200) {
    fwrite(STDERR, 'Landing on a page answered HTTP ' . $probe['status'] . "; check --sites-dir.\n");
    exit(1);
  }
}

if (isset($opt['visitor-login'])) {
  $cfg['visitorCookie'] = loginCookie($cfg);
  say('visitors send a login cookie (' . strtok($cfg['visitorCookie'], '=') . ')');
}

$results = array(
  'tool' => 'haxcms-php test/perf/loadtest.php',
  'when' => date('c'),
  'config' => array_diff_key($cfg, array('pass' => 1, 'visitorCookie' => 1, 'urlList' => 1)) + array('visitorCookieSent' => $cfg['visitorCookie'] !== ''),
  'server' => $cfg['serverInfo'] && is_readable($cfg['serverInfo']) ? json_decode(file_get_contents($cfg['serverInfo']), true) : null,
  'generator' => array('php' => PHP_VERSION, 'curl' => curl_version()['version'], 'host' => php_uname('n')),
  'site' => array('name' => $cfg['site'], 'pages' => count($items), 'landHtmlBytes' => strlen($probe['body'])),
  'calibration' => null,
  'steps' => array(),
);
if ($cfg['calibrate'] > 0) {
  say('calibrating: ' . $cfg['calibrate'] . ' serial requests per type, no other load');
  $results['calibration'] = calibrate($cfg, $ctx, $cfg['calibrate']);
}

$loop = new Loop($cfg['timeout']);
$rates = $cfg['rates'];
$auto = $rates === null;
$rate = $cfg['startRate'];
$failures = 0;
$stepNo = 0;
while (true) {
  if (!$auto) {
    if ($stepNo >= count($rates)) {
      break;
    }
    $rate = $rates[$stepNo];
  }
  $stepNo++;
  say(sprintf('step %d: %.2f visits/s for %ds', $stepNo, $rate, $cfg['stepSeconds']));
  $r = runStep($loop, $cfg, $ctx, $rate, $cfg['stepSeconds']);
  $results['steps'][] = $r;
  say(sprintf('  %-7s ready p50 %6.0f p95 %6.0f ms | land p95 %6.0f | ok %6.1f req/s | err %5.2f%% | save p95 %s | cpu %s%% | fpm active %s queue %s | lag %s ms | gen cpu %s%%',
    $r['verdict'], $r['ready']['p50'], $r['ready']['p95'], $r['land']['p95'], $r['okPerSec'], $r['errorRate'] * 100,
    $r['save']['p95'] === null ? '-' : round($r['save']['p95']), $r['serverCpuPct'] === null ? '?' : $r['serverCpuPct'],
    $r['fpm'] ? $r['fpm']['maxActive'] : '?', $r['fpm'] ? $r['fpm']['maxListenQueue'] : '?', round((float) $r['generatorLagP95']), round($r['generatorCpuPct'])));
  @mkdir(dirname($cfg['out']), 0775, true);
  file_put_contents($cfg['out'], json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
  $failures = $r['verdict'] === 'FAILING' ? $failures + 1 : 0;
  if ($auto && ($failures >= 2 || $rate * $cfg['factor'] > $cfg['maxRate'])) {
    break;
  }
  if ($auto) {
    $rate = round($rate * $cfg['factor'], 2);
  }
  sleep(3); // let workers settle between steps
}

// thresholds: the highest offered rate still at each level
$levels = array('OK' => null, 'SLOW' => null, 'PAINFUL' => null);
$rank = array('OK' => 0, 'SLOW' => 1, 'PAINFUL' => 2, 'FAILING' => 3);
foreach ($results['steps'] as $s) {
  foreach ($levels as $lvl => $v) {
    if ($rank[$s['verdict']] <= $rank[$lvl]) {
      $levels[$lvl] = max((float) $v, $s['offeredVisitsPerSec']);
    }
  }
}
$firstFail = null;
foreach ($results['steps'] as $s) {
  if ($s['verdict'] === 'FAILING') {
    $firstFail = $s['offeredVisitsPerSec'];
    break;
  }
}
$results['thresholds'] = array(
  'okUpTo' => $levels['OK'],
  'slowUpTo' => $levels['SLOW'],
  'painfulUpTo' => $levels['PAINFUL'],
  'failingFrom' => $firstFail,
  'unit' => 'visits/s (1 visit = 1 PHP page render + site.json + 3 content files)',
);
file_put_contents($cfg['out'], json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

// markdown report
$md = "# HAXcms PHP load test\n\n";
$md .= '- When: ' . $results['when'] . "\n- Site: " . $cfg['site'] . ' (' . count($items) . " pages)\n";
if ($results['server']) {
  foreach ($results['server'] as $k => $v) {
    $md .= '- Server ' . $k . ': ' . (is_scalar($v) ? $v : json_encode($v)) . "\n";
  }
}
$md .= "- Visit = 1 server-rendered page + site.json + 3 content files; " . $cfg['editors'] . " editors saving every ~" . $cfg['editorThink'] . "s in the background\n";
$md .= '- Levels by page-ready p95: OK ≤ ' . $cfg['slowMs'] . ' ms, SLOW ≤ ' . $cfg['painfulMs'] . ' ms, PAINFUL ≤ ' . $cfg['failMs'] . ' ms; FAILING above that or > ' . ($cfg['failErrors'] * 100) . "% errors\n\n";
if ($results['calibration']) {
  $md .= "## Unloaded (serial) requests\n\n| request | p50 ms | p95 ms | server CPU ms/req |\n|---|---:|---:|---:|\n";
  foreach ($results['calibration'] as $k => $c) {
    $md .= "| $k | {$c['p50']} | {$c['p95']} | " . ($c['cpuMsPerRequest'] === null ? '?' : $c['cpuMsPerRequest']) . " |\n";
  }
  $md .= "\n";
}
$md .= "## Ramp\n\n| visits/s | req/s ok | ready p50 | ready p95 | land p95 (1st/2nd half) | errors | save p95 | CPU % | FPM active / queue | verdict |\n|---:|---:|---:|---:|---|---:|---:|---:|---|---|\n";
foreach ($results['steps'] as $s) {
  $md .= sprintf("| %.2f | %.1f | %s | %s | %s / %s | %.2f%% | %s | %s | %s | %s |\n",
    $s['offeredVisitsPerSec'], $s['okPerSec'], $s['ready']['p50'], $s['ready']['p95'], $s['landP95FirstHalf'], $s['landP95SecondHalf'],
    $s['errorRate'] * 100, $s['save']['p95'] === null ? '-' : $s['save']['p95'], $s['serverCpuPct'] === null ? '?' : $s['serverCpuPct'],
    $s['fpm'] ? $s['fpm']['maxActive'] . ' / ' . $s['fpm']['maxListenQueue'] : '?', $s['verdict']);
}
$th = $results['thresholds'];
$md .= "\n## Thresholds (visits/s)\n\n- OK up to: " . var_export($th['okUpTo'], true) . "\n- SLOW up to: " . var_export($th['slowUpTo'], true)
  . "\n- PAINFUL up to: " . var_export($th['painfulUpTo'], true) . "\n- FAILING from: " . var_export($th['failingFrom'], true) . "\n";
file_put_contents(preg_replace('/\.json$/', '', $cfg['out']) . '.md', $md);
say('results: ' . $cfg['out']);
say(sprintf('OK up to %s visits/s, SLOW up to %s, PAINFUL up to %s, FAILING from %s',
  var_export($th['okUpTo'], true), var_export($th['slowUpTo'], true), var_export($th['painfulUpTo'], true), var_export($th['failingFrom'], true)));
