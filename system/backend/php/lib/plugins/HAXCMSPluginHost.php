<?php
/**
 * DRAFT (plugin platform, haxtheweb/issues#3356; mirrors haxcms-nodejs#138 src/lib/plugins/HaxcmsPluginHost.mjs).
 *
 * The plugin engine for one HAXcms site: HAXCMSPluginEngine with this site's real storage.
 *   - page and site records come from site.json and the page files, and saves write them back;
 *   - plugin stores live where spec/04 puts them (site: <site>/_config/data/<plugin>/, siteData:
 *     <systemConfig>/siteData/<site uuid>/<plugin>/ as the storage resolver gives it, system:
 *     <systemConfig>/systemData/<plugin>/), systemConfig being HAXcms's system config folder;
 *   - saved settings go to the plugin's record on the plugin entity (HAXCMSPluginRecords), never a site folder;
 *   - managed files are written into the site folder;
 *   - ctx->fetch goes to the network through SsrfGuard when liveNetwork is on, with the plugin's egress list checked
 *     again on every redirect hop;
 *   - ctx->exec runs the command when liveExec is on: no shell, files in a private {tmp} folder, a timeout;
 *   - ctx->now() is the real clock unless a test freezes it.
 * Unlike the Node host, an atomic transaction that fails also puts back what it wrote to disk (site.json, page
 * files, store files, managed files, plugin settings), not only the in-memory records.
 */
require_once __DIR__ . '/HAXCMSPluginEngine.php';
require_once __DIR__ . '/HAXCMSPluginRecords.php';
require_once __DIR__ . '/../SanitizeContent.php';
// ctx->fetch goes through it; no page or plugin route loads it otherwise
require_once __DIR__ . '/../SsrfGuard.php';
require_once __DIR__ . '/../EntityRegistry.php';
require_once __DIR__ . '/../JosIndexStorage.php';

class HAXCMSPluginHost extends HAXCMSPluginEngine
{
    /** @var array the constructor options, without the site's manifest, the user and the clock (restart()) */
    public $constructedWith = [];
    /** @var JSONOutlineSchema */
    public $manifest;
    public $siteDirectory;
    public $root;
    /** HAXcms's system config folder: plugin records, secrets, siteData and system stores */
    public $configDir;
    /** what a plugin is told about a file (spec/13, entities.list) */
    private const FILE_FIELDS = ['uuid', 'path', 'name', 'mimetype', 'size', 'dateCreated', 'width', 'height'];
    /** @var array{stamp: string, records: array<string, array<string, mixed>>}|null the file index as last read */
    private $fileIndex = null;
    public $liveNetwork = false;
    public $liveExec = false;
    /** @var array{0: callable, 1: callable}|null what ctx->sites reads (HAXCMSPluginSites): the sites a user can open, and one page's HTML */
    private $sitesSource = null;
    /** @var array{ready: callable, base: callable, send: callable}|null what ctx->mail sends through; null: messages are only recorded (tests) */
    private $mailService = null;
    /**
     * @var array<string, string[]>|null on HAXiam, the settings the instance set for each plugin (HAXCMSPluginInstance):
     * used, never shown, saved or changed here. Null everywhere else.
     */
    private $instanceSettings = null;

    /**
     * @param array $o manifest (a loaded JSONOutlineSchema, or null for the system engine: HAXcms-wide work with no
     *   site, spec/13 section 8b), siteDirectory, root (HAXcms root), configDir (HAXcms's system config folder for
     *   plugin records, secrets, siteData and system stores; default <root>/_config), version, user (omitted: the engine's default admin), hookTimeout, liveNetwork, liveExec, specDir, sites (what
     *   ctx->sites reads, for the system engine: [openable(user, name), content(site, item)]), mail (what ctx->mail
     *   sends through: ready(), base(site name), send(message)), now (null:
     *   the real clock)
     */
    public function __construct(array $o)
    {
        $m = $o['manifest'] ?? null;
        $site = null;
        if ($m) {
            $name = $m->metadata->site->name ?? basename($o['siteDirectory']);
            $site = ['id' => (string) ($m->id ?? ''), 'name' => $name, 'path' => rtrim($o['siteDirectory'], '/')];
        }
        $engine = [
            'haxcmsVersion' => $o['version'] ?? '26.10.1',
            'site' => $site,
            'hookTimeout' => $o['hookTimeout'] ?? 5000,
            'now' => array_key_exists('now', $o) ? $o['now'] : null,
        ];
        if (array_key_exists('user', $o)) {
            $engine['user'] = $o['user'];
        }
        if (!empty($o['target'])) {
            $engine['target'] = $o['target'];
        }
        if (!empty($o['specDir'])) {
            $engine['specDir'] = $o['specDir'];
        }
        parent::__construct($engine);
        // what this engine was built with, so restart() can build the next request's engine the same way
        $this->constructedWith = array_diff_key($o, array_flip(['manifest', 'user', 'now', 'hydrate']));
        $this->manifest = $m;
        $this->siteDirectory = $m ? rtrim($o['siteDirectory'], '/') : null;
        $this->root = rtrim($o['root'], '/');
        $this->configDir = rtrim($o['configDir'] ?? ($this->root . '/_config'), '/');
        // traces (spec/06): this host records the files it and core really write, not the engine's names
        $this->tracesFiles = true;
        $this->liveNetwork = !empty($o['liveNetwork']);
        $this->liveExec = !empty($o['liveExec']);
        $this->sitesSource = $o['sites'] ?? null;
        $this->mailService = $o['mail'] ?? null;
        $this->instanceSettings = $o['instanceSettings'] ?? null;
        // HAXcms reads the site's records only once a plugin is active (HAXCMSPluginSystem::host); test hosts read now
        if (!array_key_exists('hydrate', $o) || $o['hydrate']) {
            $this->hydrate();
        }
    }

    /** Whether any plugin is active: when none is, nothing listens and core's saves need no engine work at all. */
    public function hasActive()
    {
        foreach ($this->plugins as $p) {
            if ($p->status === 'active') {
                return true;
            }
        }
        return false;
    }

    // ---- records: site.json and the page files ----
    public function hydrate()
    {
        $m = $this->manifest;
        if (!$m) {
            return;
        }
        $this->records['site'] = [$this->site['id'] => [
            'id' => (string) $m->id,
            'title' => $m->title,
            'description' => $m->description,
            'license' => $m->license,
            'metadata' => self::json($m->metadata) ?: [],
            'items' => [],
        ]];
        $this->records['page'] = [];
        foreach ($m->items ?: [] as $it) {
            $this->records['page'][$it->id] = self::json(get_object_vars($it)) + ['content' => $this->readPage($it)];
        }
        // region records (spec/13, region records): the site's own, from core's region storage
        $this->records['region'] = [];
        $regions = $this->regionStorage();
        if ($regions) {
            foreach ($regions->readIndex('site') as $item) {
                $r = $regions->get($item['id']);
                if ($r !== null) {
                    $this->records['region'][$r['id']] = self::json($r);
                }
            }
        }
        $this->hydratePluginRecords();
    }
    /**
     * File records (haxcms-plugins spec/13, entities.list): the site's file index as it is, by uuid. Only read: the
     * folder is not looked through and a missing or broken index is an empty one, so listing files never writes.
     * Security (file fields): only what the spec names is handed over, not the addresses and server paths the index
     * may also hold. Mirrors haxcms-nodejs HaxcmsPluginHost.fileRecords.
     *
     * @return array<string, array<string, mixed>>
     */
    private function fileRecords()
    {
        if (!$this->manifest) {
            return [];
        }
        $index = $this->site['path'] . '/files/files.json';
        clearstatcache(true, $index);
        $s = @stat($index);
        if ($s === false) {
            return [];
        }
        $stamp = $s['mtime'] . '-' . $s['size'] . '-' . $s['ino'];
        if ($this->fileIndex !== null && $this->fileIndex['stamp'] === $stamp) {
            return $this->fileIndex['records'];
        }
        $records = [];
        $doc = json_decode((string) @file_get_contents($index), true);
        $files = is_array($doc) ? ($doc['data']['files'] ?? null) : null;
        foreach (is_array($files) ? $files : [] as $f) {
            if (!is_array($f) || !is_string($f['uuid'] ?? null) || $f['uuid'] === '') {
                continue;
            }
            $record = [];
            foreach (self::FILE_FIELDS as $k) {
                if (isset($f[$k])) {
                    $record[$k] = $f[$k];
                }
            }
            $records[$f['uuid']] = $record;
        }
        $this->fileIndex = ['stamp' => $stamp, 'records' => $records];
        return $records;
    }
    /**
     * Template records (haxcms-plugins spec/13, entities.list): the index of the templates saved with this site, never a
     * person's own. Read only, and without their content. Mirrors haxcms-nodejs HaxcmsPluginHost.templateRecords.
     *
     * @return array<string, array<string, mixed>>
     */
    private function templateRecords()
    {
        if (!$this->manifest) {
            return [];
        }
        $site = ['siteDirectory' => $this->siteDirectory, 'id' => $this->site['id']];
        $definition = (new EntityRegistry($site))->getDefinition('template');
        if (!$definition) {
            return [];
        }
        $records = [];
        foreach ((new JosIndexStorage($definition, ['site' => $site]))->readIndex('site') as $item) {
            $records[$item['id']] = ['id' => $item['id'], 'title' => $item['title'], 'metadata' => self::json($item['metadata']) ?: []];
        }
        return $records;
    }
    // core never seeds file or template records; a test case may, and the site's own win
    public function recordsOf($type)
    {
        if ($type === 'template') {
            return $this->templateRecords() + ($this->records['template'] ?? []);
        }
        return $type === 'file' ? $this->fileRecords() + ($this->records['file'] ?? []) : parent::recordsOf($type);
    }
    public function recordOf($type, $id)
    {
        return in_array($type, ['file', 'template'], true) ? $this->recordsOf($type)[$id] ?? null : parent::recordOf($type, $id);
    }
    /**
     * Plugin entity records (spec/04, Plugin entity storage) are what their declared store holds, not what an earlier
     * request left in memory. A store that cannot be read is logged and leaves that plugin's records empty; it never
     * fails the page view. Mirrors haxcms-nodejs HaxcmsPluginHost.hydratePluginRecords.
     */
    public function hydratePluginRecords()
    {
        if (!$this->plugins) {
            return;
        }
        try {
            $this->hydratePluginEntities(true);
        } catch (\Throwable $e) {
            // a log entry, not an API message: it is never sent to a client
            $this->log[] = ['level' => 'warn', 'plugin' => 'core', 'message' => 'plugin entity records could not be read: ' . $e->getMessage()];
        }
    }
    /** @var JosIndexStorage|null|false core's region storage for this site (false: not looked up yet) */
    private $regionStore = false;
    /**
     * Core's region storage for this site (entities.yaml `region`, a jos.index kept in the site's _config), so a
     * plugin's region record is checked, sanitized and stored exactly like one saved by the region editor.
     */
    private function regionStorage()
    {
        if ($this->regionStore === false) {
            $this->regionStore = null;
            if ($this->site !== null) {
                $site = ['siteDirectory' => $this->siteDirectory, 'id' => $this->site['id']];
                $definition = (new EntityRegistry($site))->getDefinition('region');
                if ($definition) {
                    $this->regionStore = new JosIndexStorage($definition, ['site' => $site]);
                }
            }
        }
        return $this->regionStore;
    }
    /** The files a region record lives in (the index and its content), for transaction snapshots and traces. */
    private function regionFiles($id)
    {
        $config = $this->siteDirectory . '/_config';
        return ["$config/entities/regions.json", "$config/regions/$id.html"];
    }
    /** Re-reads site.json and the page files (records are what is on disk, not what was last held in memory). */
    public function reload()
    {
        if (!$this->manifest) {
            // the system engine has no site records, but its plugins' entities live in system stores
            $this->hydratePluginRecords();
            return;
        }
        $m = new JSONOutlineSchema();
        $m->reportMovesLike($this->manifest);
        if ($m->load($this->manifest->file)) {
            $this->manifest = $m;
        }
        $this->hydrate();
    }
    /**
     * The next request's engine for the same site (conformance `restart` step, spec/13 section 9): a new host over the
     * same site folder and store root, loaded with the same plugins and settings, holding nothing this one kept in
     * memory except the in-memory stores a real server would also keep. Its records are read from disk, so a plugin
     * entity comes back only if it was written to its store (spec/04, Plugin entity storage).
     * Mirrors haxcms-nodejs HaxcmsPluginHost.restart.
     */
    public function restart()
    {
        if ($this->loadedWith === null) {
            $this->reload();
            return $this;
        }
        $m = null;
        if ($this->manifest) {
            $m = new JSONOutlineSchema();
            $m->reportMovesLike($this->manifest);
            if (!$m->load($this->manifest->file)) {
                $m = $this->manifest;
            }
        }
        $next = new HAXCMSPluginHost(['manifest' => $m, 'user' => $this->user, 'now' => $this->frozenNow] + $this->constructedWith);
        $this->carryInto($next);
        $next->load($this->loadedWith['dirs'], $this->loadedWith['options']);
        return $next;
    }
    private function readPage($item)
    {
        $body = $item->readLocation($this->siteDirectory . '/');
        return is_string($body) ? $body : '';
    }
    // seeding (tests and conformance cases) goes through the same write path as saves
    public function seed(array $records = [])
    {
        parent::seed($records);
        if (isset($records['site'])) {
            $this->writeToDisk('site', $this->records['site'][$this->site['id']]);
        }
        foreach ($this->records['page'] ?? [] as $r) {
            $this->writeToDisk('page', $r);
        }
    }
    private static function slug($t)
    {
        $s = trim(preg_replace('/[^a-z0-9]+/', '-', preg_replace('/<[^>]+>/', '', strtolower((string) $t))), '-');
        return $s === '' ? 'page' : $s;
    }
    /** Written whole to a temp file beside it and renamed, so a reader never sees half a file (spec/04). */
    private function writeFile($full, $content, $mode = null)
    {
        $this->rememberFile($full);
        if (!is_dir(dirname($full))) {
            mkdir(dirname($full), 0775, true);
        }
        $tmp = $full . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, (string) $content) === false) {
            throw new RuntimeException('could not write ' . basename($full));
        }
        if ($mode !== null) {
            chmod($tmp, $mode);
        }
        if (!rename($tmp, $full)) {
            @unlink($tmp);
            throw new RuntimeException('could not write ' . basename($full));
        }
        $this->traceFile('write', $full);
        // a plugin's stored data can show up in pages: render them fresh
        if (class_exists('HAXCMSPageCache', false)) {
            HAXCMSPageCache::changed();
        }
    }
    /**
     * A file written or removed, as a trace event: its scope and its path relative to that scope's root (spec/06).
     * Only the site folder, the site's siteData folder and the system config folder are named; anything else (and so
     * any absolute path) is left out.
     */
    public function traceFile($kind, $full)
    {
        if (!$this->tracing()) {
            return;
        }
        $abs = self::absolute((string) $full);
        $roots = [];
        if ($this->manifest && $this->site) {
            $data = HAXCMSPluginRecords::siteDataDirectory($this->configDir, ['siteDirectory' => $this->siteDirectory, 'id' => (string) $this->site['id']]);
            if ($data !== null) {
                $roots[] = ['siteData', $data];
            }
            $roots[] = ['site', $this->siteDirectory];
        }
        if ($this->configDir) {
            $roots[] = ['system', $this->configDir];
        }
        foreach ($roots as [$scope, $root]) {
            $base = rtrim(self::absolute($root), '/');
            if (strpos($abs, $base . '/') === 0) {
                $this->trace($kind, ['scope' => $scope, 'path' => substr($abs, strlen($base) + 1)]);
                return;
            }
        }
    }
    /** A path with . and .. resolved, without touching the disk (the file may be gone). */
    private static function absolute($path)
    {
        $real = @realpath($path);
        if ($real !== false) {
            return $real;
        }
        $dir = @realpath(dirname($path));
        return ($dir !== false ? $dir : dirname($path)) . '/' . basename($path);
    }

    /** Run $fn holding an exclusive lock named after $file, so requests in other processes wait their turn. */
    private function withFileLock($file, callable $fn)
    {
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0775, true);
        }
        $lock = fopen($file . '.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('could not lock ' . basename($file));
        }
        try {
            flock($lock, LOCK_EX);
            return $fn();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** ctx.storage.update (spec/04): the read, the change and the write happen under the store file's lock. */
    public function updateStore($p, $id, callable $fn)
    {
        $s = $p->stores[$id] ?? null;
        $file = $s && ($s['scope'] ?? null) !== 'package' && !array_key_exists($id, $p->storeOverrides) ? $this->storeFile($p, $s) : null;
        if (!$file) {
            return parent::updateStore($p, $id, $fn);
        }
        return $this->withFileLock($file, function () use ($p, $id, $fn) {
            return parent::updateStore($p, $id, $fn);
        });
    }

    /** Anonymous calls are counted in one file per HAXcms root, under a lock, so every request sees the same counts. */
    protected function countAnonymousCall($key, $max, $windowMs)
    {
        if (!$this->liveNetwork) {
            // test hosts keep the counts in memory, like the reference
            return parent::countAnonymousCall($key, $max, $windowMs);
        }
        // a dot file, so it is never listed as a plugin record (the records share this folder)
        $file = "{$this->configDir}/plugins/.rate.json";
        return $this->withFileLock($file, function () use ($file, $key, $max, $windowMs) {
            $all = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
            $now = $this->now();
            // forget windows that ended, so the file stays small
            $this->rate = array_filter(is_array($all) ? $all : [], function ($slot) use ($now) {
                return is_array($slot) && $now - (int) ($slot['start'] ?? 0) < self::RATE_WINDOWS['hour'];
            });
            $retry = parent::countAnonymousCall($key, $max, $windowMs);
            $this->writeFile($file, json_encode((object) $this->rate));
            return $retry;
        });
    }
    private function saveManifest()
    {
        $this->rememberFile($this->manifest->file);
        $this->manifest->save(false);
    }
    // called by the engine after the before hooks accepted a save
    protected function writeToDisk($type, $record)
    {
        $m = $this->manifest;
        if (!$m) {
            return;
        }
        if ($type === 'page') {
            $item = $m->getItemById($record['id']);
            if (!$item) {
                $item = new JSONOutlineSchemaItem();
                $item->id = (string) $record['id'];
                $item->location = 'pages/' . self::slug(($record['slug'] ?? '') ?: (($record['title'] ?? '') ?: $record['id'])) . '-' . substr((string) $record['id'], -6) . '/index.html';
                $m->items[] = $item;
            }
            foreach (['title', 'slug', 'parent', 'order', 'indent', 'description'] as $k) {
                if (array_key_exists($k, $record) && $record[$k] !== null) {
                    $item->{$k} = $record[$k];
                }
            }
            if (!$item->slug) {
                $item->slug = self::slug(($record['title'] ?? '') ?: $record['id']);
            }
            $meta = $record['metadata'] ?? [];
            $item->metadata = $meta ? json_decode(json_encode($meta)) : new stdClass();
            // Security (SEC-PATH, SEC-SANITIZE): a plugin's page save keeps the rules of core's own page saves. The
            // file is the page's location proven inside this site's pages/ folder, and the content is sanitized like
            // any other page content. A location that is not is refused, and the engine's records go back to what is
            // on disk.
            $full = $this->pageFile($item->location);
            if ($full === null) {
                $this->hydrate();
                throw new RuntimeException('page ' . $record['id'] . ': its location is not a page file inside this site');
            }
            $content = SanitizeContent::sanitizeHTMLForStorage((string) ($record['content'] ?? ''));
            $this->writeFile($full, $content);
            $this->records['page'][$record['id']] = self::json(get_object_vars($item)) + ['content' => $content];
            $this->saveManifest();
        } elseif ($type === 'site') {
            if (array_key_exists('title', $record)) {
                $m->title = $record['title'];
            }
            if (array_key_exists('description', $record)) {
                $m->description = $record['description'];
            }
            if (isset($record['metadata'])) {
                $m->metadata = json_decode(json_encode($record['metadata'] ?: new stdClass()));
            }
            $this->saveManifest();
        } elseif ($type === 'region') {
            // Security (SEC-SANITIZE): core's region storage checks the record and sanitizes its content like page
            // content; the engine's copy becomes what was stored
            $regions = $this->regionStorage();
            if (!$regions) {
                throw new RuntimeException('this site has no region storage');
            }
            $files = $this->regionFiles($record['id']);
            foreach ($files as $full) {
                $this->rememberFile($full);
            }
            $this->records['region'][$record['id']] = self::json($regions->put($record));
            foreach ($files as $full) {
                $this->traceFile('write', $full);
            }
        }
    }
    protected function removeFromDisk($type, $id, $previous)
    {
        if ($type === 'region' && $this->manifest) {
            $regions = $this->regionStorage();
            if ($regions) {
                $files = $this->regionFiles($id);
                foreach ($files as $full) {
                    $this->rememberFile($full);
                }
                $regions->remove($id);
                $this->traceFile('write', $files[0]);
                $this->traceFile('delete', $files[1]);
            }
            return;
        }
        if ($type !== 'page' || !$this->manifest) {
            return;
        }
        $m = $this->manifest;
        $item = $m->getItemById($id);
        $items = $m->items;
        $m->items = array_values(array_filter($m->items, function ($x) use ($id) {
            return $x->id !== $id;
        }));
        // Security (SEC-PATH): only this page's own files are removed. Its folder goes only when it is a folder of
        // its own inside pages/ that no other page shares (the rule core's page delete keeps, SiteTrash::pageFolder);
        // otherwise the page file alone goes, and a location outside this site's pages/ removes nothing.
        $full = $item ? $this->pageFile($item->location) : null;
        if ($full !== null && is_file($full)) {
            $this->rememberFile($full);
            $folder = $this->pageFolder($item, $items);
            if ($folder !== null) {
                self::removeTree($folder);
            } else {
                @unlink($full);
            }
            $this->traceFile('delete', $full);
        }
        $this->saveManifest();
    }

    // Security (SEC-PATH): the file a page location names, proven inside this site's pages/ folder (no NUL, no ..
    // segment, no link that leaves it), or null. Every page write and delete this host makes goes through it.
    private function pageFile($location)
    {
        if (!$this->siteDirectory || !is_string($location) || $location === '' || strpos($location, "\0") !== false) {
            return null;
        }
        $normalized = str_replace('\\', '/', $location);
        if (in_array('..', explode('/', $normalized), true) || substr($normalized, -5) !== '.html') {
            return null;
        }
        $site = realpath($this->siteDirectory);
        if ($site === false) {
            return null;
        }
        $site = rtrim(str_replace('\\', '/', $site), '/');
        $candidate = $site . '/' . ltrim($normalized, '/');
        if (strpos($candidate, $site . '/pages/') !== 0) {
            return null;
        }
        // the nearest part of the path that exists must really be inside pages/ (or be the site folder, when pages/
        // is still to be made), so a link on the way can not lead out
        $probe = $candidate;
        while (!file_exists($probe) && !is_link($probe)) {
            $parent = dirname($probe);
            if ($parent === $probe) {
                return null;
            }
            $probe = $parent;
        }
        $real = realpath($probe);
        if ($real === false) {
            return null;
        }
        $real = rtrim(str_replace('\\', '/', $real), '/');
        $pages = realpath($site . '/pages');
        $pages = $pages === false ? null : rtrim(str_replace('\\', '/', $pages), '/');
        if ($pages === null) {
            return $real === $site ? $candidate : null;
        }
        if (strpos($pages . '/', $site . '/') !== 0 || ($real !== $pages && strpos($real, $pages . '/') !== 0)) {
            return null;
        }
        return $probe === $candidate ? $real : $candidate;
    }

    // the folder holding a page's files when it is a folder of its own strictly inside pages/ that no other page in
    // $items shares; null otherwise (the same rule as SiteTrash::pageFolder)
    private function pageFolder($item, $items)
    {
        $pages = realpath($this->siteDirectory . '/pages');
        $folder = dirname($this->siteDirectory . '/' . $item->location);
        $resolved = realpath($folder);
        if ($pages === false || $resolved === false || is_link($folder)
            || strpos(str_replace('\\', '/', $resolved), str_replace('\\', '/', $pages) . '/') !== 0) {
            return null;
        }
        foreach ($items as $other) {
            if (is_object($other) && isset($other->id) && (string) $other->id !== (string) $item->id
                && isset($other->location) && is_string($other->location)
                && realpath(dirname($this->siteDirectory . '/' . $other->location)) === $resolved) {
                return null;
            }
        }
        return $resolved;
    }

    // ---- other sites, read-only (ctx->sites, spec/13 section 4a) ----
    public function openableSites($name = null)
    {
        return $this->sitesSource ? ($this->sitesSource[0])($this->user, $name) : parent::openableSites($name);
    }
    public function siteContent(array $site, array $item)
    {
        return $this->sitesSource ? ($this->sitesSource[1])($site, $item) : parent::siteContent($site, $item);
    }

    // ---- ctx->mail (spec/13 section 4b): the install's mail service, when this engine was given one ----
    public function mailIsReady()
    {
        return $this->mailService ? (bool) call_user_func($this->mailService['ready']) : parent::mailIsReady();
    }
    public function mailBase()
    {
        return $this->mailService ? (string) call_user_func($this->mailService['base'], $this->site['name'] ?? null) : parent::mailBase();
    }
    public function localeCode($lang)
    {
        include_once __DIR__ . '/HAXCMSPluginLocales.php';
        return HAXCMSPluginLocales::localeCode($lang);
    }
    public function deliverMail($message)
    {
        if ($this->mailService) {
            call_user_func($this->mailService['send'], $message);
        } else {
            parent::deliverMail($message);
        }
    }

    // ---- the site's public URL: its domain, else HAXCMS_PUBLIC_URL + the sites path ----
    public function siteInfo()
    {
        $info = parent::siteInfo();
        if ($info === null) {
            return null;
        }
        $domain = $this->manifest->metadata->site->domain ?? null;
        $base = getenv('HAXCMS_PUBLIC_URL');
        if (!$domain && $base) {
            $sites = getenv('HAXCMS_SITES_PATH') ?: 'sites';
            // the one site of a HAXcms is at the address itself
            $info['url'] = rtrim($base, '/') . (\SingleSite::is($GLOBALS['HAXCMS'] ?? null, $this->site['name']) ? '/' : "/$sites/{$this->site['name']}/");
        }
        // neither is set: the address is a stand-in, which a plugin must not publish (haxtheweb/issues#3596)
        if ($this->hasUrl === null) {
            $info['hasUrl'] = (bool) ($domain ?: $base);
        }
        return $info;
    }

    // ---- settings (spec/13 sections 1 and 7): what was saved goes to the plugin's record on the plugin entity
    // (HAXCMSPluginRecords), at system scope or, for a plugin whose settingsScope is site or both, the site's siteData
    // scope; secret fields (x-secret) never go in a record: they are kept in their own file
    // (HAXCMSPluginRecords::secretsFile), outside every site folder and its git history, readable by the server's
    // user only.
    /** Whether the instance set this setting, so nobody here can see or change it. */
    public function setByInstance($p, $key)
    {
        return in_array((string) $key, $this->instanceSettings[$p->id] ?? [], true);
    }
    /**
     * Security (SEC-PLUGIN): on HAXiam core's config.json is one file every person's space links to. A plugin's old
     * setting there is not read, and so never moved out of it when one person turns the plugin on.
     */
    public function legacyValue($path)
    {
        return $this->instanceSettings !== null && strpos($path, 'config:') === 0 ? null : parent::legacyValue($path);
    }
    /** The site whose record a plugin's settings are saved in, or null for the system record. */
    public function settingsSite($p)
    {
        $perSite = $this->site !== null && in_array($p->manifest['settingsScope'] ?? 'system', ['site', 'both'], true);
        return $perSite ? ['siteDirectory' => $this->siteDirectory, 'id' => (string) $this->site['id']] : null;
    }
    /** @return array<string, bool> the settings fields marked x-secret */
    public function secretFields($p)
    {
        $out = [];
        foreach ($p->form as $f) {
            if (!empty($f['x-secret'])) {
                $out[$f['property']] = true;
            }
        }
        return $out;
    }
    /**
     * Writes a plugin's saved settings: the engine calls this between config.before.save and config.after.save, so
     * they are on disk before an after hook runs (spec/06: config.after.save fires once configuration was written).
     */
    public function persistConfig($p)
    {
        $secret = $this->secretFields($p);
        $site = $this->settingsSite($p);
        $plain = [];
        $hidden = [];
        foreach (array_keys($p->explicit) as $k) {
            // Security (SEC-PLUGIN): what the instance set is never written into a person's own config
            if ($this->setByInstance($p, $k)) {
                continue;
            }
            if (isset($secret[$k])) {
                $hidden[$k] = $p->settings[$k] ?? null;
            } else {
                $plain[$k] = $p->settings[$k] ?? null;
            }
        }
        // a transaction that fails puts the record back too
        $record = HAXCMSPluginRecords::recordFile($this->configDir, $site, $p->id);
        if ($record !== null) {
            $this->rememberFile($record);
        }
        HAXCMSPluginRecords::saveSettings($this->configDir, $site, $p->id, $plain);
        if ($secret) {
            $file = HAXCMSPluginRecords::secretsFile($this->configDir, $site, $p->id);
            if ($file === null) {
                throw new RuntimeException("{$p->id}: this site's private folder is not available for its secret settings");
            }
            $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
            $this->writeFile($file, json_encode((object) $hidden, $flags) . "\n", 0600);
        }
    }
    /** A plugin's settings for a screen: the form, and the values with every secret replaced by whether it is set. */
    public function settingsView($id)
    {
        $p = $this->get($id);
        if (!$p) {
            return null;
        }
        $secret = $this->secretFields($p);
        $values = [];
        foreach ($this->effectiveSettings($p) as $k => $v) {
            $values[$k] = isset($secret[$k]) ? ['secret' => true, 'set' => $v !== null && $v !== ''] : $v;
        }
        foreach (array_keys($secret) as $k) {
            if (!array_key_exists($k, $values)) {
                $values[$k] = ['secret' => true, 'set' => false];
            }
        }
        $fields = [];
        foreach ($p->form as $f) {
            if ($this->setByInstance($p, $f['property'] ?? '')) {
                unset($values[$f['property']]);
            } else {
                $fields[] = $f;
            }
        }
        return ['id' => $p->id, 'scope' => $p->manifest['settingsScope'] ?? 'system', 'fields' => $fields, 'values' => (object) $values, 'status' => $p->status, 'unmet' => $p->unmet ?: []];
    }

    // ---- plugin stores at the spec/04 locations ----
    public function storeFile($p, $s)
    {
        $file = $s['file'] ?? "{$s['id']}.json";
        if (in_array($s['scope'], self::SITE_SCOPES, true)) {
            $this->requireSite("{$p->id}: store \"{$s['id']}\" ({$s['scope']} scope)");
        }
        switch ($s['scope']) {
            case 'site':
                return "{$this->siteDirectory}/_config/data/{$p->id}/$file";
            case 'siteData':
                // through the storage resolver, so a site id claimed by another site folder reaches nothing
                $dir = HAXCMSPluginRecords::siteDataDirectory($this->configDir, ['siteDirectory' => $this->siteDirectory, 'id' => (string) $this->site['id']]);
                if ($dir === null) {
                    throw new RuntimeException("{$p->id}: store \"{$s['id']}\": this site's private folder is not available");
                }
                return "$dir/{$p->id}/$file";
            case 'system':
                return "{$this->configDir}/systemData/{$p->id}/$file";
        }
        return null;
    }
    public function readStore($p, $id)
    {
        $s = $p->stores[$id] ?? null;
        $file = $s && !array_key_exists($id, $p->storeOverrides) ? $this->storeFile($p, $s) : null;
        if (!$file) {
            return parent::readStore($p, $id);
        }
        if (!is_file($file)) {
            return null;
        }
        return json_decode((string) file_get_contents($file), true);
    }
    public function writeStore($p, $id, $value)
    {
        $s = $p->stores[$id] ?? null;
        // the resolver decides where a site-bound store goes; without a site there is nowhere, and nothing is written
        if ($s && in_array($s['scope'], self::SITE_SCOPES, true) && !$this->site && $this->tracing()) {
            $this->trace('write', $this->storePlace($p, $id) + ['result' => 'refused']);
        }
        $file = $s ? $this->storeFile($p, $s) : null;
        if (!$file) {
            parent::writeStore($p, $id, $value);
            return;
        }
        unset($p->storeOverrides[$id]);
        $this->traceResolve($p, $id);
        $this->writeFile($file, json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION) . "\n");
    }

    // ---- managed files land in the site folder ----
    public function writeManaged($p, $path, $content)
    {
        $this->requireSite("{$p->id}: managed files");
        $r = parent::writeManaged($p, $path, $content);
        $this->writeFile($this->siteDirectory . '/' . $path, $content);
        return $r;
    }

    // ---- atomic transactions put back the disk too ----
    protected function snapshot()
    {
        $snap = parent::snapshot();
        $snap['explicit'] = [];
        $snap['settings'] = [];
        foreach ($this->plugins as $p) {
            $snap['settings'][$p->id] = $p->settings;
            $snap['explicit'][$p->id] = $p->explicit;
        }
        return $snap;
    }
    protected function restore(array $snap)
    {
        parent::restore($snap);
        foreach ($this->plugins as $p) {
            if (isset($snap['settings'][$p->id])) {
                $p->settings = $snap['settings'][$p->id];
                $p->explicit = $snap['explicit'][$p->id];
            }
        }
        // site.json was put back by the file snapshot: reload the outline from it
        $m = new JSONOutlineSchema();
        $m->reportMovesLike($this->manifest);
        if ($this->manifest && $m->load($this->manifest->file)) {
            $this->manifest = $m;
        }
    }

    // ---- network: egress from the manifest, then core's SSRF-guarded fetch, one hop at a time ----
    protected function fetchOnce($p, $url, $init, $host)
    {
        if (!$this->liveNetwork) {
            return parent::fetchOnce($p, $url, $init, $host);
        }
        $body = $init['body'] ?? null;
        if ($body !== null && !is_string($body)) {
            $body = json_encode($body);
        }
        return SsrfGuard::safeFetchOnce($url, $init['method'] ?? 'GET', self::fetchHeaders((array) ($init['headers'] ?? [])), $body, null, self::fetchTimeout($init['timeoutMs'] ?? null));
    }

    /**
     * What ctx->fetch sends: the plugin's headers, and HAXcms as the User-Agent when it names none. Some sites,
     * GitHub's API among them, refuse a request without one. Same as haxcms-nodejs's fetchHeaders.
     */
    public static function fetchHeaders(array $headers)
    {
        foreach (array_keys($headers) as $name) {
            if (strtolower((string) $name) === 'user-agent') {
                return $headers;
            }
        }
        $headers['user-agent'] = 'HAXcms/1.0 (+https://haxtheweb.org)';
        return $headers;
    }

    /**
     * How long one hop of ctx->fetch may take, in milliseconds (spec/13): null for core's own limit (15 s) unless the
     * plugin asks, 2 minutes at most.
     */
    public static function fetchTimeout($ms)
    {
        return is_int($ms) && $ms > 0 ? min($ms, 120000) : null;
    }

    // ---- ctx->exec: the engine has checked the exec list and argument list; this runs the command (spec/13) ----
    /**
     * No shell: proc_open with an argument array. `files` go into a private temp folder, named {tmp} in arguments,
     * removed afterwards. The command runs in the site folder (or a `cwd` inside it) with a minimal environment
     * (PATH, HOME={tmp}, LANG), a timeout (60 s by default, 300 s at most) and a 10 MB cap on each of stdout and
     * stderr; a time-out or an output over the cap kills it and throws. Same rules as haxcms-nodejs's
     * HaxcmsPluginHost.execOnce.
     */
    protected function execOnce($p, $cmd, array $args, array $opts)
    {
        if (!$this->liveExec) {
            return parent::execOnce($p, $cmd, $args, $opts);
        }
        $files = (array) ($opts['files'] ?? []);
        foreach (array_keys($files) as $name) {
            if (!preg_match('/^[A-Za-z0-9._-]+$/', (string) $name) || $name === '.' || $name === '..') {
                throw new RuntimeException("exec file name \"$name\" is not a plain file name");
            }
        }
        // a site engine runs in the site folder (or under it); the system engine has none, so it runs in its temp folder
        $cwd = null;
        if ($this->siteDirectory !== null) {
            $site = realpath($this->siteDirectory);
            $cwd = realpath($site . '/' . (string) ($opts['cwd'] ?? '.'));
            if ($site === false || $cwd === false || ($cwd !== $site && strpos($cwd, $site . DIRECTORY_SEPARATOR) !== 0)) {
                throw new RuntimeException('exec cwd must be inside the site folder');
            }
        } elseif (isset($opts['cwd']) && $opts['cwd'] !== '.' && $opts['cwd'] !== '') {
            $this->requireSite('exec cwd');
        }
        $timeout = isset($opts['timeout']) && is_int($opts['timeout']) && $opts['timeout'] > 0 ? $opts['timeout'] : 60000;
        $timeout = min($timeout, 300000);
        $cap = 10 * 1024 * 1024;
        $tmp = self::tempDir('hax-exec-');
        chmod($tmp, 0700);
        if ($cwd === null) {
            $cwd = $tmp;
        }
        try {
            foreach ($files as $name => $f) {
                file_put_contents("$tmp/$name", (string) ($f['content'] ?? ''));
                chmod("$tmp/$name", isset($f['mode']) && is_int($f['mode']) ? $f['mode'] : 0600);
            }
            // an argv array (Security SEC-EXEC: no shell); {tmp} names the private folder
            $argv = array($cmd);
            foreach ($args as $a) {
                $argv[] = str_replace('{tmp}', $tmp, $a);
            }
            $env = ['PATH' => getenv('PATH') ?: '/usr/bin:/bin', 'HOME' => $tmp, 'LANG' => 'C.UTF-8'];
            $proc = @proc_open($argv, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $env);
            if (!is_resource($proc)) {
                throw new RuntimeException("exec \"$cmd\" could not start");
            }
            $input = array_key_exists('input', $opts) && $opts['input'] !== null ? (string) $opts['input'] : '';
            if ($input !== '') {
                @fwrite($pipes[0], $input);
            }
            fclose($pipes[0]);
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $out = [1 => '', 2 => ''];
            $deadline = microtime(true) + $timeout / 1000;
            $failure = null;
            $open = [1 => $pipes[1], 2 => $pipes[2]];
            while ($open) {
                $left = $deadline - microtime(true);
                if ($left <= 0) {
                    $failure = "exec \"$cmd\" timed out after $timeout ms";
                    break;
                }
                $read = array_values($open);
                $w = null;
                $e = null;
                if (@stream_select($read, $w, $e, (int) floor($left), (int) (($left - floor($left)) * 1000000)) === false) {
                    break;
                }
                foreach ($open as $n => $pipe) {
                    if (!in_array($pipe, $read, true)) {
                        continue;
                    }
                    $chunk = fread($pipe, 65536);
                    if ($chunk === '' || $chunk === false) {
                        if (feof($pipe)) {
                            unset($open[$n]);
                        }
                        continue;
                    }
                    $out[$n] .= $chunk;
                    if (strlen($out[$n]) > $cap) {
                        $failure = "exec \"$cmd\" " . ($n === 1 ? 'stdout' : 'stderr') . ' exceeded 10 MB';
                        break 2;
                    }
                }
            }
            if ($failure !== null) {
                proc_terminate($proc, 9);
            }
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($proc);
            if ($failure !== null) {
                throw new RuntimeException($failure);
            }
            return ['code' => $code < 0 ? 1 : $code, 'stdout' => $out[1], 'stderr' => $out[2]];
        } finally {
            self::removeTree($tmp);
        }
    }

    private static function removeTree($dir)
    {
        if (!is_dir($dir) || is_link($dir)) {
            @unlink($dir);
            return;
        }
        foreach (scandir($dir) ?: [] as $n) {
            if ($n !== '.' && $n !== '..') {
                self::removeTree("$dir/$n");
            }
        }
        @rmdir($dir);
    }
}
