<?php
/**
 * DRAFT (plugin platform, haxtheweb/issues#3356).
 *
 * The ctx a PHP plugin receives (spec/13 section 4), in the PHP spelling the spec's bridge uses
 * (harness/php/bridge.php): the same property and method names, so a plugin written against the reference harness
 * runs unchanged here. Unlike the bridge, every call takes effect in the engine at once (no replay after the call).
 */

/** A transaction as plugins see it: ['id', 'origin', 'bulk', 'atomic', 'marks']. Shared by every ctx in it. */
class HAXCMSPluginTransaction extends ArrayObject
{
    /** @var array|null snapshot for atomic rollback (engine-private) */
    public $snap = null;
    /** @var array|null the trace (spec/06, Traces), engine-private: only a trace subscriber is handed it */
    public $trace = null;
    public $traceStart = 0.0;
    /** @var array|null where the trace came from (spec/06, Traces): format, haxcms, caller, actor; handed only with the trace */
    public $traceInfo = null;
    /** @var array|null ['waitedMs'] when the request layer holds the site write lock for this transaction */
    public $lock = null;
    /** @var string|null the operation the trace names */
    public $op = null;
    /** @var callable|null the status the request was answered with, for the trace's response */
    public $statusOf = null;
    /** @var array<int, array> mail an atomic transaction hands over once it is kept (ctx->mail) */
    public $mail = [];
    public function toArray()
    {
        return $this->getArrayCopy();
    }
}

class HAXCMSPluginRolledBack extends RuntimeException
{
    public $status;
    public function __construct($message, $status = 500)
    {
        parent::__construct($message, (int) $status);
        $this->status = (int) $status;
    }
}

class HAXCMSPluginCtxStorage
{
    private $e;
    private $p;
    public function __construct($e, $p)
    {
        $this->e = $e;
        $this->p = $p;
    }
    public function read($id)
    {
        // a plugin's own read is traced here, not in readStore, which core also uses
        if ($this->e->tracing() && isset($this->p->stores[$id])) {
            $this->e->trace('read', $this->e->storePlace($this->p, $id));
        }
        return $this->e->readStore($this->p, $id);
    }
    public function write($id, $value)
    {
        $this->e->writeStore($this->p, $id, $value);
        return true;
    }
    /** Read, change and write one store as a single step (spec/04). $fn gets the stored value and returns the new one. */
    public function update($id, callable $fn)
    {
        return $this->e->updateStore($this->p, $id, $fn);
    }
}

class HAXCMSPluginCtxPackage
{
    private $p;
    public function __construct($p)
    {
        $this->p = $p;
    }
    private function inData($path, $allowRoot)
    {
        $data = realpath($this->p->dir . '/data');
        $full = realpath($this->p->dir . '/' . $path);
        if ($data === false || $full === false || !(($allowRoot && $full === $data) || strpos($full, $data . DIRECTORY_SEPARATOR) === 0)) {
            return false;
        }
        return $full;
    }
    public function read($path, $opts = [])
    {
        $full = $this->inData($path, false);
        if ($full === false || !is_file($full)) {
            throw new Exception("package->read is limited to the plugin's data/ folder");
        }
        return file_get_contents($full);
    }
    public function list($path)
    {
        $base = $this->inData($path, true);
        if ($base === false) {
            throw new Exception("package->list is limited to the plugin's data/ folder");
        }
        $out = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile()) {
                $out[] = str_replace(DIRECTORY_SEPARATOR, '/', substr($f->getPathname(), strlen($base) + 1));
            }
        }
        sort($out, SORT_STRING);
        return $out;
    }
}

class HAXCMSPluginCtxLog
{
    private $e;
    private $id;
    public function __construct($e, $id)
    {
        $this->e = $e;
        $this->id = $id;
    }
    private function add($level, $message, $data)
    {
        $entry = ['level' => $level, 'plugin' => $this->id, 'message' => (string) $message];
        if ($data !== null) {
            $entry['data'] = $data;
        }
        $this->e->log[] = $entry;
    }
    public function info($m, $d = null)
    {
        $this->add('info', $m, $d);
    }
    public function warn($m, $d = null)
    {
        $this->add('warn', $m, $d);
    }
    public function error($m, $d = null)
    {
        $this->add('error', $m, $d);
    }
}

class HAXCMSPluginCtxEntities
{
    private $e;
    private $p;
    /** @var array<string, int> revisions seen by this ctx, "type:id" => rev */
    private $readRevs = [];
    public function __construct($e, $p)
    {
        $this->e = $e;
        $this->p = $p;
    }
    public function get($type, $id = null)
    {
        $this->e->requireCap($this->p, $type, 'read');
        $key = $type === 'site' ? ($id ?: $this->e->site['id']) : $id;
        $this->readRevs["$type:$key"] = $this->e->rev($type, $key);
        return $this->e->recordOf($type, $key);
    }
    public function list($type, $query = [])
    {
        $this->e->requireCap($this->p, $type, 'read');
        return $this->e->listRecords($type, $query);
    }
    /** The installed plugin that ships a record, whether or not it is on (spec/04, Shipped records). */
    public function shippedBy($type, $id)
    {
        return $this->e->shippedBy($type, $id);
    }
    /** What active plugins' entities declare a view can use (spec/04, What a view can use). */
    public function views()
    {
        return $this->e->entityViews();
    }
    /** The fields active plugins add to a core record that a view can use (spec/04, What a view can use). */
    public function viewFields($type)
    {
        return $this->e->entityViewFields($type);
    }
    public function delete($type, $id)
    {
        $this->e->requireCap($this->p, $type, 'write');
        return $this->e->deleteEntity($type, $id);
    }
    public function save($type, $record)
    {
        $this->e->requireCap($this->p, $type, 'write');
        $stale = $this->stale($type, $record);
        if ($stale !== null) {
            return $stale;
        }
        $r = $this->e->saveEntity($type, $record);
        $this->savedNow($type, $record);
        return $r;
    }
    /**
     * Many records of one type with one write of the store that holds them (spec/13). Answers what save would for
     * each, in order.
     */
    public function saveMany($type, $records)
    {
        $this->e->requireCap($this->p, $type, 'write');
        if (!is_array($records)) {
            throw new RuntimeException('entities.saveMany takes a list of records');
        }
        $records = array_values($records);
        $r = $this->e->saveEntities($type, $records, function ($record) use ($type) {
            return $this->stale($type, $record);
        }, function ($record) use ($type) {
            $this->savedNow($type, $record);
        });
        foreach ($records as $i => $record) {
            if (empty($r[$i]['conflict'])) {
                $this->savedNow($type, $record);
            }
        }
        return $r;
    }
    private function keyOf($type, $record)
    {
        return $type === 'site' ? ($record['id'] ?? $this->e->site['id']) : ($record['id'] ?? $record['uuid'] ?? null);
    }
    /** A copy read before someone else changed the record is refused rather than overwriting their change. */
    private function stale($type, $record)
    {
        $key = $this->keyOf($type, $record);
        $seen = $this->readRevs["$type:$key"] ?? null;
        if ($seen === null || $seen === $this->e->rev($type, $key)) {
            return null;
        }
        $this->e->log[] = ['level' => 'error', 'plugin' => $this->p->id, 'message' => "stale $type $key: changed since it was read; re-read and try again"];
        return ['record' => $this->e->records[$type][$key] ?? null, 'conflict' => true];
    }
    private function savedNow($type, $record)
    {
        $key = $this->keyOf($type, $record);
        $this->readRevs["$type:$key"] = $this->e->rev($type, $key);
    }
}

class HAXCMSPluginCtxConfig
{
    private $e;
    private $ctx;
    public function __construct($e, $ctx)
    {
        $this->e = $e;
        $this->ctx = $ctx;
    }
    public function save($values, $opts = [])
    {
        $r = $this->e->saveConfig($this->ctx->plugin['id'], $values);
        $p = $this->e->get($this->ctx->plugin['id']);
        if ($p) {
            $this->ctx->settings = $this->e->effectiveSettings($p);
        }
        return $r;
    }
}

class HAXCMSPluginCtxPlugins
{
    private $e;
    public function __construct($e)
    {
        $this->e = $e;
    }
    public function list()
    {
        return $this->e->activeList();
    }
    public function skills($audience)
    {
        return $this->e->pluginSkills($audience);
    }
    public function operations($filter = [])
    {
        return $this->e->pluginOperations($filter);
    }
    public function prompts()
    {
        return $this->e->pluginPrompts();
    }
    public function contract($opts = [])
    {
        return $this->e->unifiedContract($opts);
    }
}

class HAXCMSPluginCtxFiles
{
    private $e;
    private $p;
    public function __construct($e, $p)
    {
        $this->e = $e;
        $this->p = $p;
    }
    public function writeManaged($path, $content)
    {
        return $this->e->writeManaged($this->p, $path, $content);
    }
    public function readManaged($path)
    {
        return isset($this->e->managed[$path]) ? $this->e->managed[$path]['content'] : null;
    }
    /** @param string $data base64 */
    public function put($path, $data)
    {
        return $this->e->putSiteFile($this->p, $path, $data);
    }
    public function remove($path)
    {
        return $this->e->removeSiteFile($this->p, $path);
    }
}

class HAXCMSPluginCtxAssets
{
    private $e;
    private $p;
    public function __construct($e, $p)
    {
        $this->e = $e;
        $this->p = $p;
    }
    public function url($path)
    {
        return $this->e->assetUrl($this->p, $path);
    }
}

// ctx->sites (spec/13 section 4a): this HAXcms's sites, read-only and only the ones the user can open. One per plugin
// call, and it reads a site once, so its pages are all from the same site.json.
class HAXCMSPluginCtxSites
{
    private $e;
    private $p;
    /** @var array<string, array|null> by "n:<name>": a numeric name would become an integer key */
    private $opened = [];
    public function __construct($e, $p)
    {
        $this->e = $e;
        $this->p = $p;
    }
    private function open($name)
    {
        $this->e->requireSites($this->p);
        $key = 'n:' . $name;
        if (!array_key_exists($key, $this->opened)) {
            $s = $this->e->openableSites((string) $name)[0] ?? null;
            $items = [];
            foreach ($s['site']['items'] ?? [] as $i) {
                if (is_array($i) && is_string($i['id'] ?? null) && $i['id'] !== '') {
                    $items[$i['id']] = $i;
                }
            }
            $this->opened[$key] = $s ? ['s' => $s, 'items' => $items] : null;
        }
        return $this->opened[$key];
    }
    public function list()
    {
        $this->e->requireSites($this->p);
        $out = array_map([HAXCMSPluginEngine::class, 'siteSummary'], $this->e->openableSites());
        usort($out, function ($a, $b) {
            return strcmp($a['name'], $b['name']);
        });
        return $out;
    }
    public function get($name)
    {
        $o = $this->open($name);
        return $o ? HAXCMSPluginEngine::siteSummary($o['s']) + ['pages' => HAXCMSPluginEngine::sitePages($o['s']['site'])] : null;
    }
    public function content($name, $pageId)
    {
        $o = $this->open($name);
        // only a page the site lists: an id never reaches a file path on its own
        $item = $o['items'][(string) $pageId] ?? null;
        $html = $item ? $this->e->siteContent($o['s'], $item) : null;
        return is_string($html) ? $html : null;
    }
}

class HAXCMSPluginCtxUpload
{
    // an uploaded file that is no archive, as text: the file entry from input.files, [name, data] or [name, upload]
    // (spec/13, upload.text)
    public function text($source, $opts = [])
    {
        return HAXCMSPluginEngine::readUploadText($source, $opts);
    }
}

class HAXCMSPluginCtxArchive
{
    private $e;
    private $p;
    public function __construct($e = null, $p = null)
    {
        $this->e = $e;
        $this->p = $p;
    }
    // an archive is base64, or a file entry from input.files: [name, data], or [name, upload] for an upload core saved
    // to disk and reads in place (spec/13, haxtheweb/issues#3493)
    public function read($source, $opts = [])
    {
        return $this->open($source, $opts, function ($a) use ($opts) {
            return HAXCMSPluginEngine::readArchive($a, $opts);
        });
    }

    // names and expanded sizes only; a zip is not decompressed for it, a gzipped tar has to be
    public function list($source, $opts = [])
    {
        return $this->open($source, $opts, function ($a) use ($opts) {
            return HAXCMSPluginEngine::listArchive($a, $opts);
        });
    }

    // entries written under opts['to'], a folder of the site's files/: ['files' => [path => bytes], 'skipped' =>
    // [[entry, reason]]]. Needs files:write (spec/13, archive.extract)
    public function extract($source, $opts = [])
    {
        return $this->open($source, $opts, function ($a) use ($opts) {
            return $this->e->extractToSite($this->p, $a, $opts);
        });
    }

    // the archive, or the one kept in it that the source's 'inside' names (spec/13)
    private function open($source, $opts, callable $run)
    {
        return HAXCMSPluginEngine::insideArchive($this->source($source), is_array($source) ? ($source['inside'] ?? null) : null, $opts, $run);
    }

    // ['file' => 'files/<path>']: a zip already in the site (an author's upload), read in place; needs files:read
    // and follows the site file path rules (spec/13)
    private function source($source)
    {
        if ($this->e && is_array($source) && isset($source['file']) && is_string($source['file'])) {
            return $this->e->archiveSource($this->p, $source);
        }
        return $source;
    }
}

class HAXCMSPluginCtxContracts
{
    private $e;
    public function __construct($e)
    {
        $this->e = $e;
    }
    public function call($name, $op, $input, $opts = [])
    {
        try {
            // Security: a contract an administrator picks an implementer for is core's to call, so no plugin mails whom it likes
            if ($this->e->contractDispatch($name) === 'picked') {
                throw new \RuntimeException("$name is called by core only");
            }
            $r = $this->e->callContract($name, $op, $input, ['only' => $opts['plugin'] ?? null]);
            return count($r) ? $r[0]['result'] : ['error' => "no active implementer of $name"];
        } catch (\Throwable $ex) {
            return ['error' => $ex->getMessage()];
        }
    }
}

class HAXCMSPluginCtxHooks
{
    private $e;
    private $p;
    private $tx;
    public function __construct($e, $p, $tx)
    {
        $this->e = $e;
        $this->p = $p;
        $this->tx = $tx;
    }
    public function fire($name, $subject, $opts = [])
    {
        $core = $this->e->coreHook($name);
        if (!isset($this->p->hookDefs[$name]) && !($core && ($core['definedBy'] ?? null) === $this->p->id)) {
            throw new Exception("{$this->p->id} can only fire hooks it defines (not \"$name\")");
        }
        $r = $this->e->fire($name, $subject, array_merge((array) $opts, ['transaction' => $this->tx]));
        unset($r['transaction']);
        return $r;
    }
}

/** ctx->mail (spec/13 section 4b): the rules are the engine's */
class HAXCMSPluginCtxMail
{
    private $e;
    private $p;
    public function __construct($e, $p)
    {
        $this->e = $e;
        $this->p = $p;
    }
    public function available()
    {
        return $this->e->mailAvailableTo($this->p);
    }
    public function link($path = '')
    {
        return $this->e->mailLinkFor($this->p, $path);
    }
    public function text($key, $values = [])
    {
        return $this->e->mailTextFor($this->p, $key, $values);
    }
    public function send($message)
    {
        return $this->e->sendMailFor($this->p, $message);
    }
}

class HAXCMSPluginCtxRegistries
{
    private $e;
    public function __construct($e)
    {
        $this->e = $e;
    }
    public function theme($element)
    {
        return $this->e->themeEntry($element);
    }
}

class HAXCMSPluginCtx
{
    public $entityType = null;
    public $subject;
    public $previous;
    public $request;
    /** @var array effective settings */
    public $settings;
    public $haxcms;
    public $plugin;
    public $site;
    public $user;
    /** @var array|null who is using the site (id, displayName), for an operation that asks (spec/05); null elsewhere */
    public $visitor = null;
    public $archive;
    public $upload;
    public $contracts;
    /** @var HAXCMSPluginTransaction */
    public $transaction;
    public $storage;
    public $package;
    public $log;
    public $hooks;
    public $entities;
    public $config;
    public $plugins;
    public $assets;
    public $files;
    public $registries;
    public $sites;
    public $mail;
    /** @var array<int, array> warnings added with warn() */
    public $warnings = [];
    private $e;
    private $p;

    public function __construct(HAXCMSPluginEngine $e, $p, array $extras = [])
    {
        $this->e = $e;
        $this->p = $p;
        $this->subject = $extras['subject'] ?? null;
        $this->previous = $extras['previous'] ?? null;
        $this->entityType = $extras['entityType'] ?? null;
        $this->request = $extras['request'] ?? null;
        $this->settings = $e->effectiveSettings($p);
        $this->haxcms = (object) $e->haxcms;
        $this->plugin = ['id' => $p->id, 'version' => $p->manifest['version'] ?? null, 'scope' => 'system'];
        $this->site = $e->siteInfo();
        $this->user = $e->userFor($p);
        $this->transaction = $extras['transaction'] ?? $e->currentTx ?? new HAXCMSPluginTransaction(['id' => 't' . (int) (microtime(true) * 1000), 'origin' => 'implicit', 'bulk' => false, 'operations' => [], 'marks' => []]);
        $this->storage = new HAXCMSPluginCtxStorage($e, $p);
        $this->package = new HAXCMSPluginCtxPackage($p);
        $this->log = new HAXCMSPluginCtxLog($e, $p->id);
        $this->hooks = new HAXCMSPluginCtxHooks($e, $p, $this->transaction);
        $this->archive = new HAXCMSPluginCtxArchive($e, $p);
        $this->upload = new HAXCMSPluginCtxUpload();
        $this->contracts = new HAXCMSPluginCtxContracts($e);
        $this->config = new HAXCMSPluginCtxConfig($e, $this);
        $this->plugins = new HAXCMSPluginCtxPlugins($e);
        $this->files = new HAXCMSPluginCtxFiles($e, $p);
        $this->assets = new HAXCMSPluginCtxAssets($e, $p);
        $this->entities = new HAXCMSPluginCtxEntities($e, $p);
        $this->registries = new HAXCMSPluginCtxRegistries($e);
        $this->sites = new HAXCMSPluginCtxSites($e, $p);
        $this->mail = new HAXCMSPluginCtxMail($e, $p);
    }

    public function veto($message, $status = 409)
    {
        return ['__veto' => true, 'message' => $message, 'status' => $status];
    }
    public function warn($message, $severity = 'warning')
    {
        $this->warnings[] = ['message' => $message, 'severity' => $severity];
    }
    /** @param int $status 503 for a page that stands in for the real one for a while; anything else is 200 (spec/06) */
    public function respond($html, $status = 200)
    {
        return ['__respond' => $html] + ($status === 503 ? ['__status' => 503] : []);
    }
    public function now()
    {
        return $this->e->now();
    }
    public function pluginEnabled($id)
    {
        return $this->e->active($id);
    }

    /**
     * PHP spelling of ctx.transaction.run(): opens (or joins) a transaction for the duration of $fn.
     * Atomic: a throw or a returned veto puts back what the transaction wrote and throws.
     */
    public function runTransaction($fn, $opts = [])
    {
        $opts = $opts + ['origin' => 'plugin', 'bulk' => true];
        return $this->e->transaction(function ($tx) use ($fn) {
            return $fn($tx);
        }, $opts);
    }

    /** ctx->fetch: egress and the SSRF guard checked on every hop. Returns ['status', 'headers', 'body', 'json']. */
    public function fetch($url, $init = [])
    {
        $r = $this->e->fetchFor($this->p, $url, (array) $init);
        $body = (string) ($r['body'] ?? '');
        return ['status' => $r['status'], 'headers' => $r['headers'] ?? [], 'body' => $body, 'json' => json_decode($body, true)];
    }

    /** ctx->exec: commands outside the plugin's exec list are refused; no shell. */
    public function exec($cmd, $args = [], $opts = [])
    {
        return $this->e->execFor($this->p, $cmd, $args, $opts);
    }
}
