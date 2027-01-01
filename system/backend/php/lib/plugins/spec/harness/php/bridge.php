<?php
require_once __DIR__ . '/Tar.php';
// PHP side of the reference harness (harness/memory-backend.mjs). Reads one call as a JSON line on stdin, runs the
// plugin's PHP method with a ctx that follows spec/13, and prints the result plus any state the call changed.
// Calls whose effects other plugins must see at once go back to the harness as RPC lines while the method runs
// (entity saves and deletes, so vetoes come back; store writes; hooks the plugin fires; bulk transactions): the
// bridge writes {"rpc": method, "args": [...]} and reads the reply line, so PHP plugins behave like Node ones.

function harness_rpc($method, $args = []) {
  fwrite(STDOUT, json_encode(['rpc' => $method, 'args' => $args], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
  fflush(STDOUT);
  $line = fgets(STDIN);
  $r = json_decode((string) $line, true);
  if (!is_array($r)) { throw new Exception("harness rpc $method: no reply"); }
  if (array_key_exists('error', $r)) { throw new Exception($r['error']); }
  return $r['result'] ?? null;
}

class HarnessStorage {
  public $state; public $written = []; private $pluginDir; private $packageStores; private $overrides; private $refused;
  public function __construct($state, $pluginDir, $packageStores, $overrides, $refused = []) { $this->state = $state; $this->pluginDir = $pluginDir; $this->packageStores = $packageStores; $this->overrides = $overrides; $this->refused = $refused; }
  public function read($id) {
    if (isset($this->refused[$id])) { throw new Exception($this->refused[$id]); }
    // the engine records the read on the open trace (spec/06, Traces), as it does for a Node plugin
    harness_rpc('storage.read', [$id]);
    return $this->stored($id);
  }
  private function stored($id) {
    if (array_key_exists($id, $this->overrides)) { return $this->overrides[$id]; }
    if (isset($this->packageStores[$id])) { return json_decode(file_get_contents($this->pluginDir . '/data/' . $this->packageStores[$id]), true); }
    return $this->state[$id] ?? null;
  }
  public function write($id, $value) {
    if (isset($this->refused[$id])) { throw new Exception($this->refused[$id]); }
    if (isset($this->packageStores[$id])) { throw new Exception("store \"$id\" is read-only (package scope)"); }
    $this->state[$id] = $value; $this->written[$id] = $value;
    unset($this->overrides[$id]);
    harness_rpc('storage.write', [$id, $value]);
  }
  /** Read, change and write one store as a single step (spec/04). $fn gets the stored value and returns the new one. */
  public function update($id, callable $fn) {
    if (isset($this->refused[$id])) { throw new Exception($this->refused[$id]); }
    if (isset($this->packageStores[$id])) { throw new Exception("store \"$id\" is read-only (package scope)"); }
    // the engine holds the store's update lock (spec/04) while this runs, and hands back the value as stored now
    $this->state[$id] = harness_rpc('storage.lock', [$id, 'acquire']);
    // that value is the store as it is now, a case's seeded one included, so the seed no longer stands in for it
    unset($this->overrides[$id]);
    try {
      $next = $fn($this->stored($id));
      if ($next !== null) { $this->write($id, $next); }
    } finally {
      harness_rpc('storage.lock', [$id, 'release']);
    }
    return $next === null ? $this->stored($id) : $next;
  }
}

class HarnessPackage {
  private $dir;
  public function __construct($dir) { $this->dir = realpath($dir . '/data'); }
  public function list($path) {
    $base = realpath(dirname($this->dir) . '/' . $path);
    if ($base === false || ($base !== $this->dir && strpos($base, $this->dir . DIRECTORY_SEPARATOR) !== 0)) { throw new Exception("package->list is limited to the plugin's data/ folder"); }
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) { if ($f->isFile()) { $out[] = str_replace(DIRECTORY_SEPARATOR, '/', substr($f->getPathname(), strlen($base) + 1)); } }
    sort($out);
    return $out;
  }
  public function read($path, $opts = []) {
    $full = realpath(dirname($this->dir) . '/' . $path);
    if ($full === false || strpos($full, $this->dir . DIRECTORY_SEPARATOR) !== 0) { throw new Exception("package->read is limited to the plugin's data/ folder"); }
    return file_get_contents($full);
  }
}

class HarnessLog {
  public $entries = [];
  public function info($m, $d = null) { $this->entries[] = ['level' => 'info', 'message' => $m]; }
  public function warn($m, $d = null) { $this->entries[] = ['level' => 'warn', 'message' => $m]; }
  public function error($m, $d = null) { $this->entries[] = ['level' => 'error', 'message' => $m]; }
}

class HarnessEntities {
  public $saves = []; private $records; private $caps; private $site; private $pluginId;
  public function __construct($records, $caps, $site, $pluginId) { $this->records = $records; $this->caps = $caps; $this->site = $site; $this->pluginId = $pluginId; }
  private function need($type, $action) {
    $area = ['site' => 'site', 'region' => 'site', 'template' => 'site', 'page' => 'items', 'file' => 'files', 'config' => 'settings'][$type] ?? null;
    if (!$area) { return; }
    // the system engine has no site (spec/13 section 8b)
    if ($this->site === null && $type !== 'config') { throw new Exception("$type records: needs a site; this is the system engine"); }
    if (!in_array("$area:$action", $this->caps, true) && !($action === 'read' && in_array("$area:write", $this->caps, true))) {
      throw new Exception("{$this->pluginId} needs the $area:$action capability to $action $type records");
    }
  }
  public function get($type, $id = null) { $this->need($type, 'read'); $id = $type === 'site' ? ($id ?: $this->site) : $id; return $this->records[$type][$id] ?? null; }
  public $listed = [];
  public function list($type, $query = []) {
    $this->need($type, 'read');
    $listed = $this->listed;
    return array_values(array_filter($this->records[$type] ?? [], function ($r) use ($query, $type, $listed) {
      foreach ($query as $k => $v) {
        if ($k === 'listed') { if ($type !== 'page' || in_array($r['id'] ?? null, $listed, true) !== $v) { return false; } continue; }
        if (($r[$k] ?? null) !== $v) { return false; }
      }
      return true;
    }));
  }
  public function shippedBy($type, $id) { return harness_rpc('entities.shippedBy', [$type, $id]); }
  public function views() { return harness_rpc('entities.views', []); }
  public function viewFields($type) { return harness_rpc('entities.viewFields', [$type]); }
  public $deletes = [];
  // deletes and saves run in the harness right away (entity hooks, vetoes, stale checks) and report back
  public function delete($type, $id) {
    $this->need($type, 'write');
    $r = harness_rpc('entities.delete', [$type, $id]);
    if (!empty($r['deleted'])) { unset($this->records[$type][$id]); }
    return $r;
  }
  public function save($type, $record) {
    $this->need($type, 'write');
    $r = harness_rpc('entities.save', [$type, $record]);
    if (empty($r['veto']) && empty($r['conflict']) && isset($r['record'])) {
      $id = $type === 'site' ? ($r['record']['id'] ?? $this->site) : ($r['record']['id'] ?? $r['record']['uuid'] ?? null);
      if ($id !== null) { $this->records[$type][$id] = $r['record']; }
    }
    return $r;
  }
  public function saveMany($type, $records) {
    $this->need($type, 'write');
    $all = harness_rpc('entities.saveMany', [$type, array_values($records)]);
    foreach ($all as $r) {
      if (!empty($r['veto']) || !empty($r['conflict']) || !isset($r['record'])) { continue; }
      $id = $type === 'site' ? ($r['record']['id'] ?? $this->site) : ($r['record']['id'] ?? $r['record']['uuid'] ?? null);
      if ($id !== null) { $this->records[$type][$id] = $r['record']; }
    }
    return $all;
  }
}

class HarnessConfig {
  public $saves = []; private $ctx;
  public function __construct($ctx) { $this->ctx = $ctx; }
  // applied by the harness after the call, through the config hooks
  public function save($values, $opts = []) { $this->saves[] = $values; $this->ctx->settings = array_merge($this->ctx->settings, $values); return ['status' => 200]; }
}
class HarnessPlugins {
  private $list; private $skills; private $ops; private $prompts;
  public function __construct($list, $skills, $ops = [], $prompts = []) { $this->list = $list; $this->skills = $skills; $this->ops = $ops; $this->prompts = $prompts; }
  public function operations($filter = []) { return array_values(array_filter($this->ops, function ($o) use ($filter) { return empty($filter['mcp']) || !empty($o['mcp']); })); }
  public function prompts() { return $this->prompts; }
  public function list() { return $this->list; }
  public function skills($audience) { return $this->skills[$audience] ?? []; }
}
// Files a plugin writes: the harness checks the path and capability, as for a Node plugin.
class HarnessFiles {
  private $existing;
  public function __construct($existing) { $this->existing = $existing; }
  // written during the call, as for a Node plugin, so a trace has it in its place
  public function writeManaged($path, $content) { $done = harness_rpc('files.writeManaged', [$path, (string) $content]); $this->existing[$path] = (string) $content; return $done; }
  public function readManaged($path) { return $this->existing[$path] ?? null; }
  public $puts = []; public $removes = [];
  // site files (base64 strings); the harness checks the path and capability when it applies them
  public function put($path, $data) { $this->puts[$path] = $data; return ['path' => $path]; }
  public function remove($path) { $this->removes[] = $path; return ['removed' => true]; }
}
class HarnessAssets {
  private $id;
  public function __construct($id) { $this->id = $id; }
  public function url($path) {
    if (!preg_match('#^frontend/dist/[A-Za-z0-9._/-]+$#', $path) || strpos($path, '..') !== false) { throw new Exception("assets->url only serves files under frontend/dist"); }
    return "x/api/v1/plugins/{$this->id}/assets/" . substr($path, strlen('frontend/dist/'));
  }
}

// ctx->archive->read: the same bounded archive reader in PHP (ZipArchive)
class HarnessArchive {
  const MAX_ENTRY_BYTES = 1073741824;
  const MAX_RATIO = 200;
  const RATIO_FLOOR = 1048576;
  // an archive is base64, a file entry from input.files ([name, data] or [name, upload]), a site file ([file]), or a
  // path on disk
  private function open($source, $opts) {
    $tmp = null;
    if (is_array($source) && isset($source['file']) && is_string($source['file'])) {
      // the engine checks files:read and the site file path rules, then hands back where the file is
      $path = (string) harness_rpc('archive.file', [$source['file']]);
    } elseif (is_array($source) && isset($source['upload']) && is_string($source['upload']) && $source['upload'] !== '') {
      $path = (string) harness_rpc('upload.path', [$source['upload']]);
    } elseif (is_array($source) && isset($source['path']) && is_string($source['path'])) {
      $path = $source['path'];
    } else {
      $bin = base64_decode((string) (is_array($source) ? ($source['data'] ?? '') : $source), true);
      if ($bin === false) { throw new Exception('not a zip archive'); }
      $tmp = tempnam(sys_get_temp_dir(), 'hxz'); file_put_contents($tmp, $bin);
      $path = $tmp;
    }
    // an archive kept in the archive: a temporary copy of it is what is read
    list($path, $copied) = $this->within($path, $tmp, is_array($source) ? ($source['inside'] ?? null) : null, $opts);
    if ($copied) { $tmp = $path; }
    $h = @fopen($path, 'rb');
    $sig = $h ? fread($h, 4) : '';
    if ($h) { fclose($h); }
    if (strncmp((string) $sig, "\x1f\x8b", 2) === 0) { return [null, $tmp, $path]; }
    if ($sig !== "PK\x03\x04") { if ($tmp) { @unlink($tmp); } throw new Exception('not a zip archive'); }
    $z = new ZipArchive();
    if ($z->open($path) !== true) { if ($tmp) { @unlink($tmp); } throw new Exception('zip archive has no central directory'); }
    $max = $opts['maxEntries'] ?? 5000;
    if ($z->numFiles > $max) { $z->close(); if ($tmp) { @unlink($tmp); } throw new Exception("zip archive has {$z->numFiles} entries (limit $max)"); }
    return [$z, $tmp];
  }
  private function within($path, $tmp, $inside, $opts) {
    try { $found = HarnessTar::inside($path, $inside, $opts); } catch (\Throwable $e) { if ($tmp) { @unlink($tmp); } throw $e; }
    if ($found[1] && $tmp) { @unlink($tmp); }
    return $found;
  }
  private static function guard($st, $opts) {
    $maxEntry = $opts['maxEntryBytes'] ?? self::MAX_ENTRY_BYTES; $ratio = $opts['maxRatio'] ?? self::MAX_RATIO;
    if ($st['size'] > $maxEntry) { throw new Exception("zip entry {$st['name']} expands beyond $maxEntry bytes"); }
    if ($st['size'] > self::RATIO_FLOOR && $st['size'] > $st['comp_size'] * $ratio) { throw new Exception("zip entry {$st['name']} expands more than $ratio times; refused as a zip bomb"); }
  }
  public function read($source, $opts = []) {
    list($z, $tmp, $path) = $this->open($source, $opts) + [2 => null];
    if ($z === null) { try { return HarnessTar::read($path, $opts); } finally { if ($tmp) { @unlink($tmp); } } }
    $maxBytes = $opts['maxBytes'] ?? 100 * 1024 * 1024; $match = '/' . str_replace('/', '\/', $opts['match'] ?? '.*') . '/';
    try {
      $out = []; $total = 0;
      for ($i = 0; $i < $z->numFiles; $i++) {
        $st = $z->statIndex($i); $name = $st['name'];
        if (substr($name, -1) === '/' || !preg_match($match, $name)) { continue; }
        self::guard($st, $opts);
        $total += $st['size'];
        if ($total > $maxBytes) { throw new Exception("zip archive expands beyond $maxBytes bytes"); }
        $data = $z->getFromIndex($i);
        $out[$name] = !empty($opts['binary']) ? base64_encode($data) : $data;
      }
      return $out;
    } finally { $z->close(); if ($tmp) { @unlink($tmp); } }
  }
  // the engine writes the site files (capability, path rules, per-entry guards), as it does for a Node plugin
  public function extract($source, $opts = []) { return harness_rpc('archive.extract', [$source, $opts]); }
  // names and expanded sizes only; nothing is decompressed
  public function list($source, $opts = []) {
    list($z, $tmp, $path) = $this->open($source, $opts) + [2 => null];
    if ($z === null) { try { return HarnessTar::read($path, $opts, true); } finally { if ($tmp) { @unlink($tmp); } } }
    $match = '/' . str_replace('/', '\/', $opts['match'] ?? '.*') . '/';
    try {
      $out = [];
      for ($i = 0; $i < $z->numFiles; $i++) {
        $st = $z->statIndex($i); $name = $st['name'];
        if (substr($name, -1) === '/' || !preg_match($match, $name)) { continue; }
        $out[$name] = $st['size'];
      }
      return $out;
    } finally { $z->close(); if ($tmp) { @unlink($tmp); } }
  }
}

// ctx->upload->text (spec/13): an uploaded file that is no archive, as text
class HarnessUpload {
  // the file entry from input.files, [name, data] or [name, upload], as UTF-8 text; the same rules as the engine's
  public function text($source, $opts = []) {
    if (!is_array($source) || (!is_string($source['upload'] ?? null) && !is_string($source['data'] ?? null))) { throw new Exception('upload.text takes a file from input.files'); }
    $max = $opts['maxBytes'] ?? 100 * 1024 * 1024;
    if (is_string($source['upload'] ?? null) && $source['upload'] !== '') {
      $path = (string) harness_rpc('upload.path', [$source['upload']]);
      if (@filesize($path) > $max) { throw new Exception("the uploaded file is larger than $max bytes"); }
      $text = (string) file_get_contents($path);
    } else {
      $text = (string) base64_decode((string) ($source['data'] ?? ''));
      if (strlen($text) > $max) { throw new Exception("the uploaded file is larger than $max bytes"); }
    }
    if (preg_match('//u', $text) !== 1) { throw new Exception('the uploaded file is not UTF-8 text'); }
    return strncmp($text, "\xEF\xBB\xBF", 3) === 0 ? substr($text, 3) : $text;
  }
}

// ctx->contracts->call: runs another active plugin's PHP implementation of a core contract in this process
class HarnessContracts {
  // runs in the harness, so the callee gets its own ctx and capabilities (and may be a Node or PHP plugin)
  public function call($name, $op, $input, $opts = []) { return harness_rpc('contracts.call', [$name, $op, $input, (object) $opts]); }
}

class HarnessHooks {
  // every subscriber runs (in the harness, in either runtime); returns ['subject', 'veto'?, 'warnings']
  public function fire($name, $subject, $opts = []) { return harness_rpc('hooks.fire', [$name, $subject, (object) $opts]); }
}

// ctx->sites (spec/13 section 4a): answered by the engine, which checks the capability and who is asking
class HarnessSites {
  public function list() { return harness_rpc('sites.list', []); }
  public function get($name) { return harness_rpc('sites.get', [$name]); }
  public function content($name, $pageId) { return harness_rpc('sites.content', [$name, $pageId]); }
}

// ctx->mail (spec/13): answered by the engine, which checks the capability and reads the addresses from the settings
class HarnessMail {
  public function available() { return harness_rpc('mail.available', []); }
  public function link($path = '') { return harness_rpc('mail.link', [$path]); }
  public function text($key, $values = []) { return harness_rpc('mail.text', [$key, (object) $values]); }
  public function send($message) { return harness_rpc('mail.send', [$message]); }
}

class HarnessCtx {
  public $entityType = null; public $subject; public $previous; public $request; public $settings; public $haxcms; public $plugin; public $site; public $user; public $visitor = null;
  public $archive; public $upload; public $contracts; public $sites; public $mail; public $transaction; public $storage; public $package; public $log; public $hooks; public $entities; public $config; public $plugins; public $assets; public $files; public $warnings = []; private $enabled;
  public function __construct($in) {
    $c = $in['ctx'];
    $this->subject = $c['subject'] ?? null;
    $this->previous = $c['previous'] ?? null;
    $this->entityType = $c['entityType'] ?? null;
    $this->settings = $c['settings'] ?? [];
    $this->haxcms = (object) $c['haxcms'];
    $this->haxcms->runtime = 'php';
    $this->plugin = $c['plugin'];
    $this->site = $c['site'];
    $this->user = $c['user'];
    $this->visitor = $c['visitor'] ?? null;
    $this->transaction = $c['transaction'] ?? ['marks' => []];
    if (!isset($this->transaction['marks']) || !is_array($this->transaction['marks'])) { $this->transaction['marks'] = []; }
    $this->enabled = $c['enabled'] ?? [];
    $this->nowMs = $c['now'] ?? 0;
    $this->storage = new HarnessStorage($c['stores'] ?? [], $in['pluginDir'], $in['packageStores'] ?? [], $in['overrides'] ?? [], $in['refusedStores'] ?? []);
    $this->package = new HarnessPackage($in['pluginDir']);
    $this->log = new HarnessLog();
    $this->hooks = new HarnessHooks();
    $this->archive = new HarnessArchive();
    $this->upload = new HarnessUpload();
    $this->contracts = new HarnessContracts();
    $this->sites = new HarnessSites();
    $this->mail = new HarnessMail();
    $this->config = new HarnessConfig($this);
    $this->plugins = new HarnessPlugins($in['activePlugins'] ?? [], $in['skillsByAudience'] ?? [], $in['operations'] ?? [], $in['prompts'] ?? []);
    $this->files = new HarnessFiles($in['managedFiles'] ?? []);
    $this->assets = new HarnessAssets($in['pluginId'] ?? '');
    $this->entities = new HarnessEntities($in['records'] ?? [], $in['capabilities'] ?? [], $in['currentSite'] ?? null, $in['pluginId'] ?? '');
    $this->entities->listed = $in['listedPages'] ?? [];
  }
  public $bulk = null;
  // PHP spelling of ctx.transaction.run(): the harness applies this call's saves inside one bulk transaction
  // PHP spelling of ctx.transaction.run(): opens (or joins) a transaction in the harness for the duration of $fn
  public function runTransaction($fn, $opts = []) {
    harness_rpc('tx.begin', [(object) ($opts + ['origin' => 'plugin', 'bulk' => true])]);
    // atomic: a throw or a returned veto tells the engine to put back what the transaction wrote
    if (empty($opts['atomic'])) { try { return $fn($this->transaction); } finally { harness_rpc('tx.end', []); } }
    try { $r = $fn($this->transaction); } catch (\Throwable $e) { harness_rpc('tx.end', [['failed' => $e->getMessage(), 'status' => 500]]); throw $e; }
    if (is_array($r) && !empty($r['__veto'])) { harness_rpc('tx.end', [['failed' => $r['message'], 'status' => $r['status'] ?? 409]]); throw new \RuntimeException($r['message'], $r['status'] ?? 409); }
    $end = harness_rpc('tx.end', []);
    if (is_array($end) && !empty($end['rolledBack'])) { throw new \RuntimeException($end['error'], 409); }
    return $r;
  }
  public function veto($message, $status = 409) { return ['__veto' => true, 'message' => $message, 'status' => $status]; }
  public function warn($message, $severity = 'warning') { $this->warnings[] = ['message' => $message, 'severity' => $severity]; }
  public function respond($html, $status = 200) { return ['__respond' => $html] + ($status === 503 ? ['__status' => 503] : []); }
  private $nowMs = 0;
  public function now() { return $this->nowMs; }
  public function pluginEnabled($id) { return in_array($id, $this->enabled, true); }
  // ctx->fetch: egress checked, call recorded, answered from the case's fakes by host (spec/13 PHP shape)
  public $fetchCalls = []; public $fetchSpec = ['egress' => [], 'fakes' => []];
  // the harness does the fetch (egress, redirects and the SSRF guard checked on every hop), as for Node plugins
  public function fetch($url, $init = []) {
    $r = harness_rpc('fetch', [$url, (object) $init]);
    $body = (string) ($r['body'] ?? '');
    return ['status' => $r['status'], 'headers' => $r['headers'] ?? [], 'body' => $body, 'json' => json_decode($body, true)];
  }

  // PHP spelling of ctx.exec(): commands outside the exec list are refused; the harness answers from fakes
  public $execCalls = []; public $execSpec = ['allowed' => [], 'fakes' => []];
  public function exec($cmd, $args = [], $opts = []) {
    if (!in_array($cmd, $this->execSpec['allowed'], true)) { throw new Exception("{$this->plugin['id']} may not run \"$cmd\" (not in its exec list)"); }
    $files = array_keys($opts['files'] ?? []); sort($files);
    $this->execCalls[] = ['cmd' => $cmd, 'args' => array_map(function ($a) { return str_replace('{tmp}', '<tmp>', $a); }, $args), 'files' => $files];
    $fake = $this->execSpec['fakes'][$cmd] ?? null;
    if (!$fake) { throw new Exception("exec \"$cmd\" has no fake in this case (run.exec)"); }
    return ['code' => $fake['code'] ?? 0, 'stdout' => $fake['stdout'] ?? '', 'stderr' => $fake['stderr'] ?? ''];
  }
}

$in = json_decode(fgets(STDIN), true);
require_once $in['entry'];
$class = $in['class'];
$plugin = new $class();
if ($in['method'] === '__list_upgrades') {
  echo json_encode(['result' => array_values(array_filter(get_class_methods($plugin), function ($m) { return strpos($m, 'upgrade_') === 0; }))]);
  exit(0);
}
if (!method_exists($plugin, $in['method'])) { echo json_encode(['missing' => true]); exit(0); }
$ctx = new HarnessCtx($in);
$ctx->execSpec = $in['exec'] ?? ['allowed' => [], 'fakes' => []];
$ctx->fetchSpec = $in['fetch'] ?? ['egress' => [], 'fakes' => []];
// a throw is the plugin's error, not the bridge's: report its message so the engine logs it as Node would
try {
  $result = call_user_func_array([$plugin, $in['method']], array_merge([$ctx], $in['args'] ?? []));
} catch (\Throwable $e) {
  echo json_encode(['thrown' => $e->getMessage(), 'logs' => $ctx->log->entries, 'execCalls' => $ctx->execCalls], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  exit(0);
}
echo json_encode([
  'result' => $result,
  'logs' => $ctx->log->entries,
  'warnings' => $ctx->warnings,
  'transaction' => ['marks' => (object) $ctx->transaction['marks']],
  'configSaves' => $ctx->config->saves,
  'sitePuts' => (object) $ctx->files->puts,
  'siteRemoves' => $ctx->files->removes,
  'execCalls' => $ctx->execCalls,
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
