<?php
/**
 * DRAFT (plugin platform, haxtheweb/issues#3356; spec: haxtheweb/haxcms-plugins#4).
 *
 * A native PHP implementation of the HAX backend platform contract (spec/13). It is a line-by-line port of the
 * spec's reference engine (harness/memory-backend.mjs), which haxcms-nodejs runs (haxcms-nodejs#138), so both
 * backends implement the same contract twice, in two languages, and the spec's conformance cases and every
 * plugin's own test cases run against each. A difference between the two is a bug in one of them or a gap in the
 * spec; HAXCMSPluginEngine never "fixes" one silently.
 *
 * It loads plugin folders (tiers, manifest validation, deployment config, dependencies, conflicts, requirements),
 * enforces route security from each plugin's OpenAPI document, dispatches hooks (priority, stages, cascade, entity
 * inheritance, aliases, config scope, veto, timeouts, discard on error or invalid return, overwrite warnings), runs
 * the render pipeline and transactions, and builds the ctx (HAXCMSPluginCtx). Records live in memory; a host
 * (HAXCMSPluginHost) overrides the storage methods to put them in a real HAXcms site.
 *
 * Plugin code runs in-process: entry.php is required once and its class (studly(id) . "Plugin") is instantiated once
 * per engine. Methods: hooks camelCase ("page.after.save" -> pageAfterSave), contracts name+op ("import.file" +
 * "convert" -> importFileConvert), operations by operationId, upgrades upgrade_1_2_0, schedules by handler name.
 */
require_once __DIR__ . '/HAXCMSPluginSchema.php';
require_once __DIR__ . '/HAXCMSPluginCtx.php';
require_once __DIR__ . '/HAXCMSPluginTrace.php';
require_once __DIR__ . '/HAXCMSPluginTar.php';
require_once dirname(__DIR__) . '/OpenApiSpecCache.php';
// core's Markdown import, which answers import.file for the extensions the contract lists as core
require_once dirname(__DIR__) . '/MarkdownImport.php';

use Symfony\Component\Yaml\Yaml;

class HAXCMSPluginRecord
{
    public $id;
    public $dir;
    /** @var array */
    public $manifest = [];
    public $tier = 'system-core';
    public $ops = [];
    public $stores = [];
    public $hookDefs = [];
    public $entities = [];
    public $entityMeta = [];
    public $settings = [];
    /** @var array<string, bool> settings someone saved (a default does not count) */
    public $explicit = [];
    public $form = [];
    /** config/admin.yaml as the registry serves it (panel, screen), or null */
    public $admin = null;
    public $storeOverrides = [];
    /** @var object|null the plugin's PHP class instance */
    public $instance = null;
    public $status = 'enabled';
    public $reason = null;
    public $unmet = [];
    /** @var array<int, string> what it needs from a backend (spec/14) */
    public $needs = [];
    /** @var array<int, array{key: string, message: string}> what this backend's target only half gives it */
    public $limited = [];
    /** @var array<int, array{key: string, message: string}> what this backend's target cannot give it at all */
    public $targetUnmet = [];
    public $inputHost = null;
}

class HAXCMSPluginEngine
{
    const TIERS = ['haxiam-core' => 1, 'haxiam-contrib' => 2, 'system-optional' => 3, 'system-core' => 4, 'system-contrib' => 5, 'site' => 6];
    const LIMITED_USER = ['id', 'name', 'displayName', 'roles', 'avatar'];
    /** What the assets route serves, by extension (spec/07): scripts, styles, images, fonts and data a page loads. */
    const ASSET_TYPES = ['.js' => 'text/javascript', '.mjs' => 'text/javascript', '.css' => 'text/css', '.json' => 'application/json', '.svg' => 'image/svg+xml', '.png' => 'image/png', '.jpg' => 'image/jpeg', '.jpeg' => 'image/jpeg', '.gif' => 'image/gif', '.webp' => 'image/webp', '.avif' => 'image/avif', '.woff2' => 'font/woff2', '.woff' => 'font/woff', '.txt' => 'text/plain', '.map' => 'application/json'];
    /** Anonymous calls to one operation from one client (spec/05): the default, and the windows x-hax-rate-limit may name. */
    const RATE_DEFAULT = ['requests' => 60, 'per' => 'minute'];
    const RATE_WINDOWS = ['second' => 1000, 'minute' => 60000, 'hour' => 3600000];
    /** What a new site's site.json carries besides its id and title (boilerplate/site/site.json); the same in haxcms-nodejs. */
    const NEW_SITE = ['author' => '', 'description' => '', 'license' => 'by-sa'];
    const USER_TOKEN_REQUIRED = 'X-HAXCMS-User-Token header is required for this endpoint';
    /**
     * Security (SEC-UPLOAD): file extensions a server may run. ctx files never writes or removes a name that carries
     * one, in any position (shell.php, shell.php.jpg). The reference engine's list, which is the one core's own
     * uploads strip (HAXCMSFile).
     */
    const EXECUTABLE_FILE_EXTENSIONS = ['php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'phpt', 'phps', 'pht', 'cgi', 'pl', 'py', 'rb', 'sh', 'bash', 'zsh', 'ksh', 'csh', 'tcsh', 'asp', 'aspx', 'jsp', 'exe', 'dll', 'com', 'bat', 'cmd', 'msi'];

    public $specDir;
    public $specVersion;
    public $haxcms;
    public $runtime = 'php';
    /** @var array{id: string, name: string, path: string} */
    public $site;
    /** @var int|null fixed clock in ms (tests); null is the real clock */
    public $frozenNow = null;
    public $user;
    public $hookTimeout;
    /** @var array<int, HAXCMSPluginRecord> cascade order */
    public $plugins = [];
    public $memory = [];
    public $installed = [];
    public $entityParents = [];
    public $log = [];
    /** @var array<string, bool> shipped records already warned about (spec/04, Shipped records) */
    private $shippedWarned = [];
    /** @var array<string, array> what each plugin ships, by "<plugin folder>|<entity>" */
    private $shippedCache = [];
    public $revs = [];
    /** @var array<string, array{plugin: string, content: string}> */
    public $managed = [];
    public $execCalls = [];
    public $fetchCalls = [];
    public $fetchFakes = [];
    public $execFakes = [];
    public $urlAliases = [];
    /** @var array the sites of this HAXcms, for ctx->sites (a case's run.sites) */
    public $otherSites = [];
    public $records;
    /** @var HAXCMSPluginTransaction|null */
    public $currentTx = null;
    /** a host with real files records each file it writes in a trace instead of the names the engine gives (spec/06) */
    public $tracesFiles = false;
    public $fragments = [];
    public $lastRuns = [];
    public $flushed = 0;
    /** @var array<string, array{start: int, count: int}> anonymous calls per "<operation>|<client>" (spec/05) */
    public $rate = [];
    private $running = [];
    private $collectingPrompts = null;
    private $coreHooks;
    private $coreContracts;
    private $manifestSchema;
    private $manifestSchemaHash = '';
    /** @var array schema/targets.json of the spec: needs and what each deployment target provides */
    private $targets;
    public $target = 'server';
    /** @var bool whether the deployment signs this site's visitors in (spec/05, Who is visiting) */
    public $knowsVisitors = false;
    /** whether ctx->site url is an address the public can reach: said by a test, else worked out by the host */
    public $hasUrl = null;
    /** @var bool whether mail can be sent (ctx->mail); a host with a mail service answers for itself */
    public $mailReady = false;
    /** @var array<int, array> messages handed over where there is no mail service: { plugin, to, subject, text, replyTo, language? } */
    public $mailSent = [];
    private static $specCache = [];

    /**
     * @param array $o specDir (the @haxtheweb/haxcms-plugin-spec folder), haxcmsVersion, site, user, hookTimeout, now
     */
    public function __construct(array $o = [])
    {
        $this->specDir = rtrim($o['specDir'] ?? self::defaultSpecDir(), '/');
        $spec = self::spec($this->specDir);
        $this->specVersion = $spec['version'];
        $this->coreHooks = $spec['hooks'];
        $this->coreContracts = $spec['contracts'];
        $this->manifestSchema = $spec['schema'];
        $this->manifestSchemaHash = $spec['schemaHash'];
        $this->targets = $spec['targets'];
        // where this backend runs (spec/14): server, desktop or browser. haxcms-php is only ever a server; the
        // option exists so the same conformance cases run here
        $this->target = $o['target'] ?? 'server';
        if (!isset($this->targets['targets'][$this->target])) {
            throw new RuntimeException("unknown target \"{$this->target}\"; known: " . implode(', ', array_keys($this->targets['targets'])));
        }
        $this->haxcms = ['version' => $o['haxcmsVersion'] ?? '26.10.1', 'runtime' => 'php', 'target' => $this->target];
        // site null is the system engine (spec/13 section 8b): HAXcms-wide work with no site; anything that needs a
        // site refuses through requireSite()
        $site = array_key_exists('site', $o) ? $o['site'] : ['id' => '00000000-0000-4000-8000-000000000001', 'name' => 'test-site', 'path' => ''];
        if ($site !== null && empty($site['path'])) {
            // a real, empty folder stands in for the site directory, so plugins that work with files can be tested
            $site['path'] = self::tempDir('hax-site-');
        }
        $this->site = $site;
        $this->frozenNow = array_key_exists('now', $o) ? $o['now'] : self::parseTime('2026-01-01T00:00:00Z');
        $this->user = array_key_exists('user', $o) ? $o['user'] : ['id' => 'u1', 'name' => 'admin', 'displayName' => 'Admin', 'roles' => ['admin'], 'avatar' => null, 'email' => 'admin@example.invalid', 'passwordHash' => 'never-exposed'];
        // whether this site's visitors are people the deployment has signed in (ctx->site knowsVisitors, spec/05)
        $this->knowsVisitors = ($o['knowsVisitors'] ?? false) === true;
        $this->hasUrl = is_bool($o['hasUrl'] ?? null) ? $o['hasUrl'] : null;
        $this->hookTimeout = $o['hookTimeout'] ?? 5000;
        $this->records = ['config' => ['core' => ['appStore' => ['apiKeys' => []]]], 'site' => $site !== null ? [$site['id'] => ['id' => $site['id'], 'title' => $site['name']] + self::NEW_SITE + ['metadata' => ['plugins' => []], 'items' => []]] : [], 'page' => [], 'file' => []];
    }
    /** Store scopes that live with one site; the system engine has none of them. */
    const SITE_SCOPES = ['site', 'siteData', 'manifest'];
    /** The system engine has no site: site records, site stores, site files, rendering and rebuilds refuse there. */
    public function requireSite($what)
    {
        if ($this->site === null) {
            throw new RuntimeException("$what: needs a site; this is the system engine");
        }
    }

    // ---- other sites, read-only (ctx->sites, spec/13 section 4a) ----
    // The host replaces these two. openableSites: the sites the person asking ($this->user) can open, all of them or
    // the one named, as [name, path, url, site (its site.json), remixedFrom?]; none without a user. It is the only
    // place access is decided. siteContent: the stored HTML of one page (its entry in site.json), or null.
    public function openableSites($name = null)
    {
        $id = $this->user['id'] ?? null;
        if (!$id) {
            return [];
        }
        return array_values(array_filter($this->otherSites, function ($s) use ($name, $id) {
            return ($name === null || $s['name'] === $name) && (!isset($s['access']) || in_array($id, $s['access'], true));
        }));
    }
    public function siteContent(array $site, array $item)
    {
        return $site['content'][$item['id']] ?? null;
    }
    public function requireSites($p)
    {
        if (!in_array('sites:read', $p->manifest['capabilities'] ?? [], true)) {
            throw new RuntimeException("{$p->id} needs the sites:read capability to read this HAXcms's sites");
        }
        if ($this->site !== null) {
            throw new RuntimeException("ctx.sites: only the system engine reads across sites; a site's engine reads its own site");
        }
    }
    // what ctx->sites tells a plugin about a site and its pages: these fields and no others, so the rest of site.json
    // (settings, git details, authors) stays with core. Times are ISO dates, null when not recorded.
    private static function isoOf($t)
    {
        $n = is_string($t) && preg_match('/^\d{1,12}$/D', $t) ? (int) $t : $t;
        if (is_float($n) && $n > 0 && $n < 1e11 && floor($n) === $n) {
            $n = (int) $n;
        }
        return is_int($n) && $n > 0 && $n < 100000000000 ? gmdate('Y-m-d\TH:i:s', $n) . '.000Z' : null;
    }
    private static function textOr($v, $other = null)
    {
        return is_string($v) && $v !== '' ? $v : $other;
    }
    public static function siteSummary(array $s)
    {
        $m = $s['site'] ?? [];
        $meta = is_array($m['metadata']['site'] ?? null) ? $m['metadata']['site'] : [];
        $remix = $s['remixedFrom'] ?? null;
        return [
            'name' => $s['name'],
            'id' => self::textOr($m['id'] ?? null),
            'title' => self::textOr($m['title'] ?? null, $s['name']),
            'path' => self::textOr($s['path'] ?? null),
            'url' => self::textOr($s['url'] ?? null),
            'domain' => self::textOr($meta['domain'] ?? null),
            'created' => self::isoOf($meta['created'] ?? null),
            'updated' => self::isoOf($meta['updated'] ?? null),
            'pageCount' => is_array($m['items'] ?? null) ? count($m['items']) : 0,
            'remixedFrom' => $remix ? ['title' => self::textOr($remix['title'] ?? null), 'source' => self::textOr($remix['source'] ?? null)] : null,
        ];
    }
    public static function sitePages(array $site)
    {
        $out = [];
        foreach (is_array($site['items'] ?? null) ? $site['items'] : [] as $i) {
            if (!is_array($i) || self::textOr($i['id'] ?? null) === null) {
                continue;
            }
            $meta = is_array($i['metadata'] ?? null) ? $i['metadata'] : [];
            $order = $i['order'] ?? 0;
            $out[] = [
                'id' => $i['id'],
                'title' => self::textOr($i['title'] ?? null, $i['id']),
                'slug' => self::textOr($i['slug'] ?? null),
                'parent' => self::textOr($i['parent'] ?? null),
                'order' => is_numeric($order) ? $order + 0 : 0,
                'created' => self::isoOf($meta['created'] ?? null),
                'updated' => self::isoOf($meta['updated'] ?? null),
                'published' => ($meta['published'] ?? true) !== false,
            ];
        }
        return $out;
    }

    // ---- spec files ----
    /**
     * The plugin spec this backend carries: lib/plugins/spec, a copy of haxtheweb/haxcms-plugins made by the ubiquity
     * release and checked by CI (haxtheweb/issues#3450). HAXCMS_PLUGIN_SPEC_DIR points somewhere else, for working
     * on the spec itself.
     */
    public static function defaultSpecDir()
    {
        $env = getenv('HAXCMS_PLUGIN_SPEC_DIR');
        if ($env) {
            return $env;
        }
        return __DIR__ . '/spec';
    }
    private static function spec($dir)
    {
        if (!isset(self::$specCache[$dir])) {
            if (!is_file("$dir/schema/plugin.schema.json")) {
                throw new RuntimeException("plugin spec not found at $dir (set HAXCMS_PLUGIN_SPEC_DIR)");
            }
            self::$specCache[$dir] = [
                'version' => json_decode(file_get_contents("$dir/package.json"), true)['version'],
                'hooks' => json_decode(file_get_contents("$dir/schema/hook-contracts.json"), true),
                'contracts' => self::readAny("$dir/schema/core-contracts.yaml")['contracts'] ?? [],
                'schema' => new HAXCMSPluginSchema(json_decode(file_get_contents("$dir/schema/plugin.schema.json"))),
                // what a cached manifest validation depends on besides the manifest itself
                'schemaHash' => (string) @sha1_file("$dir/schema/plugin.schema.json"),
                'targets' => json_decode(file_get_contents("$dir/schema/targets.json"), true),
            ];
        }
        return self::$specCache[$dir];
    }
    /**
     * A plugin's config/admin.yaml as the registry serves it (schema/admin.schema.json): panel title and group,
     * screen operation or element, nothing else; null when it has none.
     */
    public static function adminOf($a)
    {
        if (!is_array($a)) {
            return null;
        }
        $out = [];
        if (isset($a['panel']) && is_array($a['panel']) && is_string($a['panel']['title'] ?? null)) {
            $out['panel'] = ['title' => $a['panel']['title']];
            if (is_string($a['panel']['group'] ?? null)) {
                $out['panel']['group'] = $a['panel']['group'];
            }
        }
        if (isset($a['screen']) && is_array($a['screen']) && is_string($a['screen']['operation'] ?? null)) {
            $out['screen'] = ['operation' => $a['screen']['operation']];
        } elseif (isset($a['screen']) && is_array($a['screen']) && is_string($a['screen']['element'] ?? null)) {
            $out['screen'] = ['element' => $a['screen']['element']];
        }
        return $out ? $out : null;
    }
    public static function readAny($path)
    {
        if (substr($path, -5) === '.json') {
            $v = json_decode(file_get_contents($path), true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new RuntimeException(json_last_error_msg());
            }
            return $v;
        }
        // Performance: plugin YAML is read on every request (the engine loads
        // for every page view), so an existing file comes from the same
        // hash-checked parse cache as the API specs; a missing one still
        // throws Symfony's ParseException.
        if (!is_file($path)) {
            return Yaml::parseFile($path);
        }
        return \OpenApiSpecCache::load($path);
    }
    public static function tempDir($prefix)
    {
        $d = sys_get_temp_dir() . '/' . $prefix . bin2hex(random_bytes(6));
        mkdir($d, 0775, true);
        return $d;
    }
    public static function parseTime($iso)
    {
        $d = new DateTimeImmutable($iso);
        return (int) $d->format('U') * 1000 + (int) $d->format('v');
    }
    public function now()
    {
        return $this->frozenNow !== null ? $this->frozenNow : (int) floor(microtime(true) * 1000);
    }

    // ---- small helpers shared with the reference engine ----
    public static function studly($id)
    {
        return implode('', array_map('ucfirst', explode('-', $id))) . 'Plugin';
    }
    /** camel case across "." and "-": fx-definer.after.ping -> fxDefinerAfterPing (spec/13) */
    public static function camelHook($name)
    {
        $parts = preg_split('/[.-]/', $name);
        return $parts[0] . implode('', array_map('ucfirst', array_slice($parts, 1)));
    }
    public static function contractMethod($name, $op)
    {
        return self::camelHook($name) . ucfirst($op);
    }
    public static function getPath($obj, $path)
    {
        foreach (explode('.', $path) as $k) {
            if (!is_array($obj) || !array_key_exists($k, $obj)) {
                return null;
            }
            $obj = $obj[$k];
        }
        return $obj;
    }
    public static function cmpVersion($a, $b)
    {
        $x = array_map('intval', explode('.', (string) $a));
        $y = array_map('intval', explode('.', (string) $b));
        for ($i = 0; $i < 3; $i++) {
            if (($x[$i] ?? 0) !== ($y[$i] ?? 0)) {
                return ($x[$i] ?? 0) < ($y[$i] ?? 0) ? -1 : 1;
            }
        }
        return 0;
    }
    public static function implEntry($m, $name)
    {
        foreach ($m['implements'] ?? [] as $e) {
            $e = is_string($e) ? ['name' => $e] : $e;
            if (($e['name'] ?? null) === $name) {
                return $e;
            }
        }
        return null;
    }
    /**
     * Values that cross the plugin boundary (store writes, saved records, hook results) are JSON data, as they are
     * in Node and through the reference bridge: a stdClass a plugin hands over becomes an array here, so the next
     * plugin (in PHP or Node) sees the same shape.
     */
    public static function json($v)
    {
        if ($v === null || is_scalar($v)) {
            return $v;
        }
        return json_decode(json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR), true);
    }

    /**
     * Does a hook's value build on what an earlier plugin left, rather than replace it? Page content passes through
     * every plugin of a render stage in turn, each changing what it was given, and head and body are lists plugins
     * add to: a warning there would be one for every page view of a site that runs two such plugins. The reference
     * engine has the same rule (haxcms-plugins harness/memory-backend.mjs, buildsOn).
     */
    private static function buildsOn($hook, $key, $before, $after)
    {
        if (strpos((string) $hook, 'render.') !== 0) {
            return false;
        }
        return $key === 'content' || self::keeps($before, $after);
    }

    private static function keeps($before, $after)
    {
        if (is_array($before) && is_array($after)) {
            if (self::isAssoc($before)) {
                foreach ($before as $k => $v) {
                    if (!array_key_exists($k, $after) || !self::keeps($v, $after[$k])) {
                        return false;
                    }
                }
                return true;
            }
            foreach ($before as $v) {
                $there = false;
                foreach ($after as $w) {
                    if (self::jsonEq($v, $w)) {
                        $there = true;
                        break;
                    }
                }
                if (!$there) {
                    return false;
                }
            }
            return true;
        }
        return self::jsonEq($before, $after);
    }
    public static function isAssoc($v)
    {
        return is_array($v) && $v !== [] && !array_is_list($v);
    }
    private static function jsonEq($a, $b)
    {
        return json_encode($a) === json_encode($b);
    }
    private static function falsy($v)
    {
        return $v === null || $v === false || $v === 0 || $v === '' || $v === [];
    }

    public function get($id)
    {
        foreach ($this->plugins as $p) {
            if ($p->id === $id) {
                return $p;
            }
        }
        return null;
    }
    public function active($id)
    {
        $p = $this->get($id);
        return $p !== null && $p->status === 'active';
    }
    public function status()
    {
        return array_map(function ($p) {
            return ['id' => $p->id, 'status' => $p->status, 'reason' => $p->reason, 'unmet' => $p->unmet, 'limited' => $p->status === 'active' ? $p->limited : []];
        }, $this->plugins);
    }
    public function coreHook($name)
    {
        foreach ($this->coreHooks as $c) {
            if ($c['name'] === $name) {
                return $c;
            }
        }
        return null;
    }
    public function hookContract($name)
    {
        $c = $this->coreHook($name);
        if ($c) {
            return $c;
        }
        foreach ($this->plugins as $p) {
            if (isset($p->hookDefs[$name])) {
                return $p->hookDefs[$name];
            }
        }
        return null;
    }
    private function activePlugins()
    {
        return array_values(array_filter($this->plugins, function ($x) {
            return $x->status === 'active';
        }));
    }

    /** @var array|null what load() was called with (dirs, options), for restart() */
    public $loadedWith = null;

    /** @var array|null the deployment's sitePlugins enabled list (spec/03): ids (allow list), id => bool, or null */
    public $sitePlugins = null;

    /**
     * What is stored, not what was last held in memory (conformance `reload` step, spec/13 section 9): plugin entity
     * records are read back from their stores. A host with real files re-reads its core records too.
     */
    public function reload()
    {
        $this->hydratePluginEntities(true);
    }

    /**
     * A fresh engine for the same site, as the next request gets (conformance `restart` step): it shares only what
     * this one stored, and is loaded with the same plugins and settings but no seeded stores or records. A host with
     * real files builds its own (HAXCMSPluginHost::restart); anything else re-reads in place through reload().
     */
    public function restart()
    {
        if (get_class($this) !== self::class || $this->loadedWith === null) {
            $this->reload();
            return $this;
        }
        $next = new self(['haxcmsVersion' => $this->haxcms['version'], 'site' => $this->site, 'user' => $this->user, 'hookTimeout' => $this->hookTimeout, 'target' => $this->target, 'knowsVisitors' => $this->knowsVisitors, 'hasUrl' => $this->hasUrl, 'now' => $this->frozenNow, 'specDir' => $this->specDir]);
        $this->carryInto($next);
        $next->load($this->loadedWith['dirs'], $this->loadedWith['options']);
        return $next;
    }

    /** What the next request's engine keeps from this one: in-memory stores, the clock and the test fakes. */
    protected function carryInto($next)
    {
        $next->memory = $this->memory;
        $next->frozenNow = $this->frozenNow;
        $next->execFakes = $this->execFakes;
        $next->fetchFakes = $this->fetchFakes;
        $next->urlAliases = $this->urlAliases;
    }

    public function seed(array $records = [])
    {
        if (isset($records['site'])) {
            $this->requireSite('site records');
            $this->records['site'][$this->site['id']] = array_merge(['id' => $this->site['id']] + self::NEW_SITE + ['metadata' => ['plugins' => []], 'items' => []], $records['site']);
        }
        foreach ($records as $type => $list) {
            if ($type === 'site') {
                continue;
            }
            foreach ($list as $r) {
                $this->records[$type][$r['id'] ?? $r['uuid']] = $r;
            }
        }
    }

    // ---- loading (spec/13 section 2) ----
    /**
     * @param array $dirs paths, or ['path' => ..., 'tier' => ...]
     * @param array $o settings, stores (by plugin id), enabled, disabled, blocked, required, records. `enabled`,
     *   when given, is the scope's list of enabled plugin ids (the registry, spec/03): a plugin that is not on it,
     *   not required and not locked is `available` and none of its code is loaded. Left out, every plugin found is
     *   enabled, which is what test cases over a few fixtures want.
     */
    public function load(array $dirs, array $o = [])
    {
        // what this engine was loaded with, so restart() can load the next request's engine the same way
        $this->loadedWith = ['dirs' => $dirs, 'options' => array_intersect_key($o, array_flip(['settings', 'enabled', 'disabled', 'blocked', 'required', 'sitePlugins', 'lacks']))];
        // the deployment's sitePlugins enabled list: which plugins site owners are offered (spec/03); null offers all
        $this->sitePlugins = array_key_exists('sitePlugins', $o) ? $o['sitePlugins'] : null;
        $settings = $o['settings'] ?? [];
        $stores = $o['stores'] ?? [];
        $disabled = $o['disabled'] ?? [];
        $blocked = $o['blocked'] ?? [];
        $required = $o['required'] ?? [];
        $enabled = array_key_exists('enabled', $o) && is_array($o['enabled']) ? $o['enabled'] : null;
        if (!empty($o['records'])) {
            $this->seed($o['records']);
        }
        $found = [];
        foreach ($dirs as $d) {
            $spec = is_string($d) ? ['path' => $d, 'tier' => 'system-core'] : $d;
            $dir = realpath($spec['path']) ?: $spec['path'];
            try {
                $m = self::readAny("$dir/plugin.yaml");
            } catch (\Throwable $e) {
                $this->log[] = ['level' => 'error', 'plugin' => $spec['path'], 'message' => 'cannot read plugin.yaml: ' . $e->getMessage()];
                continue;
            }
            $p = new HAXCMSPluginRecord();
            $p->id = is_array($m) ? ($m['id'] ?? null) : null;
            $p->dir = $dir;
            $p->manifest = is_array($m) ? $m : [];
            $p->tier = $spec['tier'] ?? 'system-core';
            $found[] = $p;
        }
        // higher tier wins a name collision
        usort($found, function ($a, $b) {
            return self::TIERS[$a->tier] - self::TIERS[$b->tier];
        });
        $byId = [];
        foreach ($found as $p) {
            if (isset($byId[$p->id])) {
                $o2 = $byId[$p->id];
                $this->log[] = ['level' => 'warn', 'plugin' => $p->id, 'message' => "{$p->tier} copy ({$p->manifest['version']}) overrides {$o2->tier} copy ({$o2->manifest['version']})"];
            }
            $byId[$p->id] = $p;
        }
        foreach ($byId as $p) {
            $m = $p->manifest;
            $refuse = function ($reason) use ($p) {
                $p->status = 'refused';
                $p->reason = $reason;
                $this->log[] = ['level' => 'error', 'plugin' => $p->id, 'message' => $reason];
            };
            // Performance: the engine loads on every PHP request, and the same manifest checked against the same
            // schema by the same validator and YAML parser always gives the same errors, so the result is kept under
            // the SHA-1s of all four (composer's installed.php changes with the parser's version). Change the
            // variant if the way the manifest is parsed here changes.
            $schema = $this->manifestSchema;
            $errors = \OpenApiSpecCache::derived("{$p->dir}/plugin.yaml", 'manifest-errors:object-for-map:' . $this->manifestSchemaHash, function ($path) use ($schema) {
                return $schema->validate(Yaml::parseFile($path, Yaml::PARSE_OBJECT_FOR_MAP));
            }, [__DIR__ . '/HAXCMSPluginSchema.php', dirname(__DIR__, 2) . '/vendor/composer/installed.php']);
            if ($errors) {
                $refuse('invalid manifest: ' . implode('; ', $errors));
            } elseif (self::cmpVersion($m['specVersion'], $this->specVersion) > 0) {
                $refuse("specVersion {$m['specVersion']} is newer than this backend supports ({$this->specVersion})");
            } elseif (($m['kind'] ?? null) !== 'pack' && isset($m['runtimes']) && is_array($m['runtimes']) && !in_array($this->runtime, $m['runtimes'], true)) {
                // code for another runtime only: refused with the reason, rather than active with every operation
                // answering 501 and every hook silently skipped (spec/13 section 2)
                $refuse("no {$this->runtime} implementation: this plugin ships " . implode(', ', $m['runtimes']) . ' only');
            } elseif (in_array($p->id, $blocked, true)) {
                $refuse('blocked by deployment config');
            } elseif (in_array($p->id, $disabled, true) && empty($m['required']) && !in_array($p->id, $required, true)) {
                $p->status = 'disabled';
                $p->reason = 'disabled';
            } elseif ($enabled !== null && !in_array($p->id, $enabled, true) && empty($m['required']) && !in_array($p->id, $required, true)) {
                $p->status = 'available';
                $p->reason = 'not enabled';
            }
            if ($p->status === 'refused') {
                $this->plugins[] = $p;
                continue;
            }
            $api = !empty($m['openapi']) ? self::readAny("{$p->dir}/{$m['openapi']}") : null;
            // what it needs from a backend, and how this backend's target fits (spec/14)
            $p->needs = $this->backendNeeds($m, $api);
            $fit = $this->targetFit($m, $p->needs, $this->target);
            $p->targetUnmet = $fit['unmet'];
            $p->limited = $fit['limited'];
            // `lacks`: what this deployment does not have though its target provides it (spec/14): a HAXiam deployment
            // has no fresh sign-in check. Counted like a need the target itself lacks.
            $lacks = is_array($o['lacks'] ?? null) ? $o['lacks'] : [];
            foreach ($p->needs as $n) {
                $need = $this->targets['needs'][$n] ?? null;
                if (!in_array($n, $lacks, true) || $need === null || in_array("backend.$n", array_column(array_merge($p->targetUnmet, $p->limited), 'key'), true)) {
                    continue;
                }
                $lack = ['key' => "backend.$n", 'message' => 'Needs ' . $need['title'] . ', which this deployment does not have'];
                if (!empty($need['hard'])) {
                    $p->targetUnmet[] = $lack;
                } else {
                    $p->limited[] = $lack;
                }
            }
            // traces are for core and system plugins (spec/06, Traces): a site plugin that asks runs without one
            if ($p->tier === 'site') {
                foreach ($m['hooks'] ?? [] as $h) {
                    if (is_array($h) && ($h['trace'] ?? null) === true) {
                        $p->limited[] = ['key' => 'hook.trace', 'message' => 'Traces are for core and system plugins; this site plugin gets no trace.'];
                        break;
                    }
                }
            }
            if ($api !== null) {
                foreach ($api['paths'] ?? [] as $path => $verbs) {
                    foreach ($verbs as $verb => $op) {
                        if (!is_array($op) || empty($op['operationId'])) {
                            continue;
                        }
                        $p->ops[$op['operationId']] = [
                            'operationId' => $op['operationId'], 'path' => $path, 'verb' => $verb,
                            'scope' => $op['x-hax-scope'] ?? $api['x-hax-scope'] ?? 'site',
                            'public' => ($op['x-hax-public'] ?? null) === true,
                            'atomic' => ($op['x-hax-transaction'] ?? $api['x-hax-transaction'] ?? null) === 'atomic',
                            'security' => $op['security'] ?? $api['security'] ?? [],
                            'proxy' => $op['x-hax-proxy'] ?? null,
                            'rateLimit' => $op['x-hax-rate-limit'] ?? null,
                            'reauth' => is_string($op['x-hax-reauth'] ?? null) && $op['x-hax-reauth'] !== '' ? ($m['id'] ?? '') . '.' . $op['x-hax-reauth'] : null,
                            'visitor' => in_array($op['x-hax-visitor'] ?? null, ['required', 'optional'], true) ? $op['x-hax-visitor'] : null,
                        ];
                    }
                }
            }
            if (!empty($m['datastores'])) {
                foreach (self::readAny("{$p->dir}/{$m['datastores']}")['stores'] as $s) {
                    $p->stores[$s['id']] = $s;
                }
            }
            if (!empty($m['entities'])) {
                $e = self::readAny("{$p->dir}/{$m['entities']}");
                $p->entities = $e['entities'] ?? [];
                $p->entityMeta = $e['metadata'] ?? [];
                foreach ($p->entities as $name => $def) {
                    if (!empty($def['extends'])) {
                        $this->entityParents[$name] = $def['extends'];
                    }
                }
            }
            if (!empty($m['hookDefinitions'])) {
                foreach (self::readAny("{$p->dir}/{$m['hookDefinitions']}") as $h) {
                    $p->hookDefs[$h['name']] = $h;
                }
            }
            // defaults: config/settings.defaults.json next to the settings form
            if (!empty($m['settings'])) {
                $dp = $p->dir . '/' . dirname($m['settings']) . '/settings.defaults.json';
                if (is_file($dp)) {
                    $p->settings = array_merge($p->settings, self::readAny($dp));
                }
            }
            $p->settings = array_merge($p->settings, $settings[$p->id] ?? []);
            $p->explicit = array_fill_keys(array_keys($settings[$p->id] ?? []), true);
            $p->form = !empty($m['settings']) && is_file("{$p->dir}/{$m['settings']}") ? (self::readAny("{$p->dir}/{$m['settings']}")['configure'] ?? []) : [];
            // where it appears in the workbench's Plugins area (spec/07 7.1a): config/admin.yaml's panel and screen, only those keys
            $p->admin = self::adminOf(!empty($m['admin']) && is_file("{$p->dir}/{$m['admin']}") ? self::readAny("{$p->dir}/{$m['admin']}") : null);
            $p->storeOverrides = $stores[$p->id] ?? [];
            // code of a plugin that is not enabled is never loaded; enable() loads it then
            if ($p->status !== 'available') {
                $this->loadEntry($p);
            }
            $this->plugins[] = $p;
        }
        // dependencies: a missing or unusable dependency keeps the plugin disabled
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($this->plugins as $p) {
                if ($p->status !== 'enabled') {
                    continue;
                }
                foreach ($p->manifest['dependencies'] ?? [] as $dep) {
                    $d = $this->get(explode('@', $dep)[0]);
                    if (!$d || $d->status !== 'enabled') {
                        $p->status = 'disabled';
                        $p->reason = "missing dependency $dep";
                        $this->log[] = ['level' => 'warn', 'plugin' => $p->id, 'message' => $p->reason];
                        $changed = true;
                        break;
                    }
                }
            }
        }
        foreach ($this->plugins as $p) {
            if ($p->status === 'enabled') {
                foreach ($p->manifest['conflicts'] ?? [] as $c) {
                    if ($this->get($c) && $this->get($c)->status === 'enabled') {
                        $this->log[] = ['level' => 'warn', 'plugin' => $p->id, 'message' => "conflicts with $c; both are enabled"];
                    }
                }
            }
        }
        // cascade order: dependencies before dependents, then required, then tier, then id
        $depth = function ($p, $seen = []) use (&$depth) {
            if (isset($seen[$p->id])) {
                return 0;
            }
            $seen[$p->id] = true;
            $max = 0;
            foreach ($p->manifest['dependencies'] ?? [] as $dep) {
                $d = $this->get(explode('@', $dep)[0]);
                if ($d) {
                    $max = max($max, $depth($d, $seen));
                }
            }
            return 1 + $max;
        };
        usort($this->plugins, function ($a, $b) use ($depth) {
            return ($depth($a) - $depth($b))
                ?: ((empty($a->manifest['required']) ? 1 : 0) - (empty($b->manifest['required']) ? 1 : 0))
                ?: (self::TIERS[$a->tier] - self::TIERS[$b->tier])
                ?: strcmp((string) $a->id, (string) $b->id);
        });
        foreach ($this->plugins as $p) {
            if ($p->status === 'enabled') {
                $this->refreshStatus($p);
            }
        }
        // records of a plugin's own entities are read back from the store they declare (spec/04, Plugin entity storage)
        $this->hydratePluginEntities();
        return $this;
    }

    /**
     * One instance per plugin per engine. PHP has one class table per process: two copies of the same plugin (two
     * versions, or a fixture and its original) cannot both be loaded in one request, so the class is checked to come
     * from this plugin's own entry file.
     */
    private function loadEntry(HAXCMSPluginRecord $p)
    {
        $m = $p->manifest;
        if ($p->instance !== null || ($m['kind'] ?? null) === 'pack' || empty($m['entry']['php'])) {
            return;
        }
        try {
            $p->instance = $this->instantiate($p);
        } catch (\Throwable $e) {
            $p->status = 'failed';
            $p->reason = 'entry failed to load: ' . $e->getMessage();
            $this->log[] = ['level' => 'error', 'plugin' => $p->id, 'message' => $p->reason];
        }
    }

    /**
     * Count one anonymous call. Returns null when it is within the limit, else the seconds to wait. The engine keeps
     * the counts in memory; a host whose requests are separate processes keeps them where they all see them.
     */
    protected function countAnonymousCall($key, $max, $windowMs)
    {
        $now = $this->now();
        $slot = $this->rate[$key] ?? null;
        if (!$slot || $now - $slot['start'] >= $windowMs) {
            $this->rate[$key] = ['start' => $now, 'count' => 1];
            return null;
        }
        if ($slot['count'] >= $max) {
            return max(1, (int) ceil(($slot['start'] + $windowMs - $now) / 1000));
        }
        $this->rate[$key]['count']++;
        return null;
    }

    /**
     * ctx.storage.update (spec/04): read, change and write one store as a single step. One PHP process runs one step at
     * a time, so here it is read, $fn, write; a host with store files holds a lock on the file for the same span.
     */
    public function updateStore($p, $id, callable $fn)
    {
        if (($p->stores[$id]['scope'] ?? null) === 'package') {
            throw new RuntimeException("{$p->id}: store \"$id\" is read-only (package scope)");
        }
        $place = $this->tracing() ? $this->storePlace($p, $id) : null;
        if ($place) {
            // one PHP process runs one step at a time: a host with store files waited for the file lock before here
            $this->trace('lock', ['lock' => 'acquired', 'scope' => $place['scope'], 'path' => $place['path'], 'waitedMs' => 0]);
        }
        try {
            $next = $fn($this->readStore($p, $id));
            if ($next !== null) {
                $this->writeStore($p, $id, self::json($next));
            }
            return $next === null ? $this->readStore($p, $id) : self::json($next);
        } finally {
            if ($place) {
                $this->trace('lock', ['lock' => 'released', 'scope' => $place['scope'], 'path' => $place['path']]);
            }
        }
    }

    /**
     * A front-end file of a plugin, for GET .../plugins/<id>/assets/<path> (spec/07, assets). Only files under
     * frontend/dist of a plugin that is on, with an extension from the list, and (once the manifest has `assets`)
     * only the files it lists whose hash still matches. Every refusal is the same 404.
     * @return array{status: int, file?: string, type?: string}
     */
    public function asset($pluginId, $path)
    {
        $none = ['status' => 404];
        $p = is_string($pluginId) ? $this->get($pluginId) : null;
        if (!$p || !($p->status === 'active' || $p->status === 'inactive')) {
            return $none;
        }
        $rel = (string) $path;
        if ($rel === '' || strpos($rel, '\\') !== false || strpos($rel, "\0") !== false) {
            return $none;
        }
        foreach (explode('/', $rel) as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..' || $seg[0] === '.') {
                return $none;
            }
        }
        $dot = strrpos($rel, '.');
        $type = $dot === false ? null : (self::ASSET_TYPES[strtolower(substr($rel, $dot))] ?? null);
        if (!$type) {
            return $none;
        }
        $base = realpath($p->dir . '/frontend/dist');
        $file = $base === false ? false : realpath("$base/$rel");
        // a link that leaves frontend/dist is not served
        if ($base === false || $file === false || !is_file($file) || strpos($file, $base . DIRECTORY_SEPARATOR) !== 0) {
            return $none;
        }
        if (isset($p->manifest['assets']) && is_array($p->manifest['assets'])) {
            $entry = null;
            foreach ($p->manifest['assets'] as $a) {
                if (is_array($a) && ($a['id'] ?? null) === $rel) {
                    $entry = $a;
                }
            }
            // a file changed since the build is not what was packaged, reviewed or signed
            if (!$entry || ($entry['hash'] ?? '') !== 'sha256-' . base64_encode(hash_file('sha256', $file, true))) {
                return $none;
            }
        }
        return ['status' => 200, 'file' => $file, 'type' => $type];
    }

    // ---- deployment targets (spec/14); the same rules as the spec's scripts/backend-needs.mjs ----
    /** What a plugin needs from a backend, in the order of schema/targets.json. */
    public function backendNeeds($m, $api = null)
    {
        $caps = $m['capabilities'] ?? [];
        $visitors = false;
        foreach (($api['paths'] ?? []) as $verbs) {
            foreach ((is_array($verbs) ? $verbs : []) as $op) {
                if (!is_array($op) || empty($op['operationId'])) {
                    continue;
                }
                $security = $op['security'] ?? $api['security'] ?? [];
                $optional = false;
                foreach ($security as $req) {
                    if (is_array($req) && count($req) === 0) {
                        $optional = true;
                    }
                }
                if (($op['x-hax-public'] ?? null) === true || $optional) {
                    $visitors = true;
                }
            }
        }
        $has = [
            'backend' => ($m['kind'] ?? null) !== 'pack' && (!empty($m['entry']) || !empty($m['openapi'])),
            'process' => in_array('exec:run', $caps, true),
            'visitors' => $visitors,
            'schedule' => !empty($m['schedules']) && is_array($m['schedules']),
            'network' => in_array('network:egress', $caps, true),
            'secrets' => in_array('settings:secret', $caps, true),
            'reauthentication' => !empty($m['reauthentication']) && is_array($m['reauthentication']),
        ];
        $out = [];
        foreach (array_keys($this->targets['needs']) as $n) {
            if (!empty($has[$n])) {
                $out[] = $n;
            }
        }
        return $out;
    }
    /** How a plugin fits one target: `unmet` keeps it inactive there, `limited` is a caveat while it runs. */
    public function targetFit($m, array $needs, $target)
    {
        $t = $this->targets['targets'][$target];
        $unmet = [];
        $limited = [];
        $declared = $m['targets'] ?? null;
        if (is_array($declared) && !in_array($target, $declared, true)) {
            return ['unmet' => [['key' => "target.$target", 'message' => "Not made for the {$t['title']}: this plugin lists " . implode(', ', $declared)]], 'limited' => []];
        }
        foreach ($needs as $n) {
            $need = $this->targets['needs'][$n];
            if (in_array($n, $t['provides'], true)) {
                continue;
            }
            if (isset($t['partial'][$n])) {
                $limited[] = ['key' => "backend.$n", 'message' => "On the {$t['title']}, {$t['partial'][$n]}"];
            } elseif (!empty($need['hard'])) {
                $unmet[] = ['key' => "backend.$n", 'message' => "Needs {$need['title']}, which the {$t['title']} does not have"];
            } else {
                $limited[] = ['key' => "backend.$n", 'message' => "Needs {$need['title']}, which the {$t['title']} does not have"];
            }
        }
        return ['unmet' => $unmet, 'limited' => $limited];
    }
    /** Per target: full, limited or no. */
    public function targetSummary($m, array $needs)
    {
        $out = [];
        foreach ($this->targets['targets'] as $name => $t) {
            $runtimes = ($m['kind'] ?? null) !== 'pack' && isset($m['runtimes']) && is_array($m['runtimes']) ? $m['runtimes'] : null;
            if ($runtimes !== null && !array_intersect($runtimes, $t['runtimes'])) {
                $out[$name] = 'no';
                continue;
            }
            $fit = $this->targetFit($m, $needs, $name);
            $out[$name] = $fit['unmet'] ? 'no' : ($fit['limited'] ? 'limited' : 'full');
        }
        return $out;
    }
    /** The plugin registry (spec/03): one entry per installed plugin with what the system keeps track of. */
    public function registry()
    {
        $on = function ($x) {
            return $x->status === 'active' || $x->status === 'inactive';
        };
        $out = [];
        foreach ($this->plugins as $p) {
            $m = $p->manifest;
            $dependents = [];
            foreach ($this->plugins as $x) {
                if (!$on($x)) {
                    continue;
                }
                foreach ($x->manifest['dependencies'] ?? [] as $d) {
                    if (explode('@', $d)[0] === $p->id) {
                        $dependents[] = $x->id;
                        break;
                    }
                }
            }
            $out[] = [
                'id' => $p->id, 'title' => $m['title'] ?? $p->id, 'description' => $m['description'] ?? null, 'version' => $m['version'] ?? null, 'tier' => $p->tier, 'kind' => $m['kind'] ?? 'plugin',
                'status' => $p->status, 'reason' => $p->reason, 'enabled' => $on($p), 'required' => ($m['required'] ?? null) === true,
                // the manifest's category, for grouping a list
                'category' => isset($m['category']) && is_string($m['category']) ? $m['category'] : null,
                // a helper other plugins depend on (spec/03): a plugin list leaves it out, a confirmation names it
                'hidden' => ($m['hidden'] ?? null) === true,
                'unmet' => $p->unmet ?: [], 'limited' => $p->status === 'refused' ? [] : $p->limited,
                // what this backend's target cannot give it (spec/14): not empty means it cannot be turned on here
                'unfit' => $p->status === 'refused' ? [] : $p->targetUnmet,
                'needs' => $p->needs, 'targets' => $p->status === 'refused' ? [] : $this->targetSummary($m, $p->needs),
                'staticCapable' => array_key_exists('staticCapable', $m) ? $m['staticCapable'] === true : !in_array('backend', $p->needs, true),
                'dependencies' => array_map(function ($d) {
                    return explode('@', $d)[0];
                }, $m['dependencies'] ?? []),
                // works better with these (spec/02): a screen offers them, never turns them on
                'suggests' => array_map(function ($d) {
                    return explode('@', $d)[0];
                }, $m['suggests'] ?? []),
                // the enable choices asked in this scope, without their scopes, and whether its work is per site (spec/03)
                'enableOptions' => array_values(array_map(function ($f) {
                    unset($f['scopes']);
                    return $f;
                }, $this->enableFields($p))),
                'everySite' => ($m['everySite'] ?? null) === true,
                // where it can be turned on, and whether site owners are offered it (spec/03)
                'enableScopes' => self::enableScopesOf($m),
                'offered' => in_array('site', self::enableScopesOf($m), true) && ($p->tier === 'site' || self::offeredBySitePlugins($this->sitePlugins, $p->id)),
                // the fresh sign-in check turning it on asks for (spec/03), so a screen asks before it sends the enable
                'enableReauth' => self::enableReauthOf($m),
                // what the workbench offers under Configure (spec/07 7.1a): a settings form, and admin.yaml's panel and screen
                'settingsForm' => count($p->form ?: []) > 0,
                'admin' => $p->admin,
                // last, as in the reference engine: the parity run compares the answers as text
                'dependents' => $dependents,
            ];
        }
        return $out;
    }
    private function instantiate(HAXCMSPluginRecord $p)
    {
        $file = realpath($p->dir . '/' . $p->manifest['entry']['php']);
        if ($file === false) {
            throw new RuntimeException("{$p->manifest['entry']['php']} not found");
        }
        $class = self::studly($p->id);
        if (class_exists($class, false)) {
            $declared = (new ReflectionClass($class))->getFileName();
            if ($declared !== $file) {
                throw new RuntimeException("class $class is already declared by $declared");
            }
        } else {
            require_once $file;
        }
        if (!class_exists($class, false)) {
            throw new RuntimeException("$file does not declare class $class");
        }
        return new $class();
    }

    // ---- scheduled jobs (spec/13) ----
    public function runSchedule($pluginId, $jobId)
    {
        $p = $this->get($pluginId);
        $job = null;
        foreach ($p ? ($p->manifest['schedules'] ?? []) : [] as $j) {
            if ($j['id'] === $jobId) {
                $job = $j;
            }
        }
        if (!$job) {
            return ['status' => 404, 'body' => ['error' => "no schedule $jobId in $pluginId"]];
        }
        if ($p->status !== 'active') {
            return ['status' => 409, 'body' => ['error' => "$pluginId is {$p->status}"]];
        }
        $scope = $job['scope'] ?? 'site';
        $subject = ['job' => $jobId, 'plugin' => $pluginId, 'scope' => $scope, 'siteId' => $this->site['id'] ?? null, 'lastRun' => $this->lastRuns["$pluginId:$jobId"] ?? null];
        $before = $this->fire('schedule.before.run', $subject);
        if (!empty($before['veto'])) {
            return ['status' => 200, 'body' => ['ran' => false, 'skipped' => $before['veto']['message']]];
        }
        $started = $this->now();
        $ok = true;
        $error = null;
        $value = null;
        try {
            $r = $this->transaction(function () use ($p, $job) {
                return $this->invoke($p, 'schedule', $job['handler'], $this->makeCtx($p, []), []);
            }, ['bulk' => true, 'origin' => "schedule:$pluginId:$jobId"]);
            if (!empty($r['missing'])) {
                throw new RuntimeException("handler {$job['handler']} is not implemented in {$this->runtime}");
            }
            $value = $r['value'] ?? null;
        } catch (\Throwable $e) {
            $ok = false;
            $error = $e->getMessage();
            $this->log[] = ['level' => 'error', 'plugin' => $pluginId, 'message' => "schedule $jobId: $error"];
        }
        $this->lastRuns["$pluginId:$jobId"] = $this->now();
        $this->fire('schedule.after.run', ['job' => $jobId, 'plugin' => $pluginId, 'scope' => $scope, 'siteId' => $this->site['id'] ?? null, 'ok' => $ok, 'durationMs' => $this->now() - $started] + ($error !== null ? ['error' => $error] : []));
        return ['status' => $ok ? 200 : 500, 'body' => ['ran' => true, 'ok' => $ok] + ($value !== null ? ['result' => $value] : []) + ($error !== null ? ['error' => $error] : [])];
    }

    // metadata.plugins.<id> on core records (spec/04): only declared fields, with the declared type
    public function checkPluginMetadata($type, &$record)
    {
        $warnings = [];
        if (!is_array($record) || !isset($record['metadata']['plugins']) || !is_array($record['metadata']['plugins'])) {
            return $warnings;
        }
        $typeOk = function ($t, $v) {
            switch ($t) {
                case 'any':
                    return true;
                case 'integer':
                    return is_int($v);
                case 'number':
                    return is_int($v) || is_float($v);
                case 'array':
                    return is_array($v) && array_is_list($v);
                case 'object':
                    return is_array($v) && ($v === [] || !array_is_list($v));
                case 'string':
                    return is_string($v);
                case 'boolean':
                    return is_bool($v);
            }
            return false;
        };
        foreach ($record['metadata']['plugins'] as $pid => $fields) {
            $p = $this->get($pid);
            if (!$p || !is_array($fields)) {
                continue;
            }
            $decl = $p->entityMeta[$type]['fields'] ?? [];
            if ($type === 'site') {
                foreach ($p->stores as $st) {
                    if (($st['scope'] ?? null) === 'manifest') {
                        $decl[$st['id']] = ['type' => 'any'];
                    }
                }
            }
            foreach ($fields as $k => $v) {
                if (!isset($decl[$k])) {
                    unset($record['metadata']['plugins'][$pid][$k]);
                    $warnings[] = ['message' => "metadata.plugins.$pid.$k is not declared by $pid for $type; dropped", 'severity' => 'warning', 'plugin' => $pid];
                } elseif ($v !== null && !$typeOk($decl[$k]['type'], $v)) {
                    unset($record['metadata']['plugins'][$pid][$k]);
                    $warnings[] = ['message' => "metadata.plugins.$pid.$k must be {$decl[$k]['type']}; dropped", 'severity' => 'warning', 'plugin' => $pid];
                }
            }
        }
        foreach ($warnings as $w) {
            $this->log[] = ['level' => 'warn', 'plugin' => $w['plugin'], 'message' => $w['message']];
        }
        return $warnings;
    }

    // the unified contract (spec/05): x-hax-proxy never leaves the server
    public function unifiedContract($opts = [])
    {
        $scope = $opts['scope'] ?? null;
        // plugin: only that plugin's operations, the document served at .../plugins/<id>/openapi.json
        $only = $opts['plugin'] ?? null;
        $paths = [];
        foreach ($this->activePlugins() as $p) {
            if (empty($p->manifest['openapi']) || ($only && $p->id !== $only)) {
                continue;
            }
            $api = self::readAny("{$p->dir}/{$p->manifest['openapi']}");
            foreach ($api['paths'] ?? [] as $path => $verbs) {
                foreach ($verbs as $verb => $op) {
                    if (!is_array($op) || empty($op['operationId'])) {
                        continue;
                    }
                    $sc = $op['x-hax-scope'] ?? $api['x-hax-scope'] ?? 'site';
                    if ($scope && $sc !== $scope) {
                        continue;
                    }
                    unset($op['x-hax-proxy']);
                    $full = ($sc === 'system' ? '/system/api' : '/x/api') . "/v1/plugins/{$p->id}$path";
                    $paths[$full][$verb] = array_merge($op, ['security' => $op['security'] ?? $api['security'] ?? [], 'tags' => [$p->id]]);
                }
            }
        }
        ksort($paths, SORT_STRING);
        return ['openapi' => '3.1.0', 'info' => ['title' => $only ? "HAXcms plugin $only" : 'HAXcms plugins', 'version' => $this->haxcms['version']], 'paths' => $paths];
    }

    // the merged theme registry
    public function themeEntry($element)
    {
        $core = ['clean-one' => ['element' => 'clean-one', 'name' => 'Clean one', 'colorSchemes' => ['light', 'dark']], 'clean-two' => ['element' => 'clean-two', 'name' => 'Clean two', 'colorSchemes' => ['light']]];
        foreach ($this->activePlugins() as $p) {
            $d = "{$p->dir}/registries/themes";
            if (!is_dir($d)) {
                continue;
            }
            foreach (self::listDir($d, '/\.(json|ya?ml)$/') as $f) {
                $t = self::readAny("$d/$f");
                if (($t['element'] ?? null) === $element) {
                    return array_merge(['colorSchemes' => ['light']], $t, ['plugin' => $p->id]);
                }
            }
        }
        return isset($core[$element]) ? $core[$element] + ['plugin' => null] : null;
    }
    private static function listDir($d, $re)
    {
        $out = array_values(array_filter(scandir($d) ?: [], function ($f) use ($re) {
            return $f[0] !== '.' && preg_match($re, $f);
        }));
        sort($out, SORT_STRING);
        return $out;
    }

    /**
     * Core's own answer to import.file for the extensions the contract lists as `core` (Markdown): the same steps as
     * the importMd route (MarkdownImport: bytes as UTF-8 or Windows-1252, BOM dropped, a leading front matter title
     * taken off, markdown-it 14 with html on, linkify off and footnotes), matching the spec's reference engine and
     * haxcms-nodejs. Core sanitizes page HTML when it saves, as for every import.
     * @return array ['html' => string, 'title' => string?] or ['error' => string]
     */
    public function coreImportFile($input)
    {
        $bytes = base64_decode((string) ($input['data'] ?? ''), true);
        if ($bytes === false || $bytes === '') {
            return ['error' => 'Uploaded file is empty'];
        }
        if (strpos($bytes, "\0") !== false) {
            return ['error' => 'Uploaded file is not a valid text file.'];
        }
        $split = MarkdownImport::splitFrontMatter(MarkdownImport::decodeText($bytes));
        $out = ['html' => MarkdownImport::render($split['body'])];
        if ($split['title'] !== '') {
            $out['title'] = $split['title'];
        }
        return $out;
    }

    // import.file: the implementer for the file's extension converts; core turns HTML into pages
    public function importFile($input)
    {
        try {
            $results = $this->callContract('import.file', 'convert', $input);
        } catch (\Throwable $e) {
            return ['status' => 400, 'body' => ['error' => $e->getMessage()]];
        }
        $r = $results[0] ?? null;
        if (!$r || empty($r['result'])) {
            return ['status' => 500, 'body' => ['error' => 'the importer returned nothing']];
        }
        if (!empty($r['result']['error'])) {
            return ['status' => 422, 'body' => ['error' => $r['result']['error'], 'plugin' => $r['plugin']]];
        }
        $title = $r['result']['title'] ?? preg_replace('/\.[^.]+$/', '', (string) ($input['name'] ?? 'import'));
        $items = $r['result']['items'] ?? self::outlineFromHtml($r['result']['html'] ?? '', ['method' => $input['method'] ?? 'site', 'parentId' => $input['parentId'] ?? null, 'titleValue' => $title]);
        $body = ['plugin' => $r['plugin'], 'title' => $title, 'items' => $items];
        if (!empty($r['result']['files'])) {
            $body['files'] = array_map(function ($f) {
                return $f['path'];
            }, $r['result']['files']);
        }
        return ['status' => 200, 'body' => $body];
    }

    /** How core calls a contract of its own (spec/06), or null for another. */
    public function contractDispatch($name)
    {
        return $this->coreContracts[$name]['dispatch'] ?? null;
    }

    // what an import screen (or any chooser) lists for a contract. $opts['surface'] (admin, cli, mcp) keeps the
    // implementers offered there; a hidden plugin is never offered for a contract the caller chooses (spec/07, Choices)
    public function contractImplementers($name, $opts = [])
    {
        $chosen = in_array($this->contractDispatch($name), ['chosen', 'picked'], true);
        $surface = is_array($opts) ? ($opts['surface'] ?? null) : null;
        $out = [];
        foreach ($this->activePlugins() as $x) {
            $e = self::implEntry($x->manifest, $name);
            if (!$e || ($chosen && ($x->manifest['hidden'] ?? false) === true)) {
                continue;
            }
            if ($surface && !in_array($surface, $e['surfaces'] ?? ['admin', 'cli', 'mcp'], true)) {
                continue;
            }
            $row = ['id' => $x->id, 'title' => $x->manifest['title'] ?? null, 'description' => $x->manifest['description'] ?? null];
            foreach (['accepts', 'provides', 'input', 'uploads', 'surfaces'] as $k) {
                if (!empty($e[$k])) {
                    $row[$k] = $e[$k];
                }
            }
            $out[] = $row;
        }
        return $out;
    }
    // choices (spec/07): for every core contract the caller chooses one implementer for, what one surface offers
    public function contractChoices($surface)
    {
        $out = [];
        foreach ($this->coreContracts as $name => $def) {
            if (($def['dispatch'] ?? null) !== 'chosen') {
                continue;
            }
            $impl = array_map(function ($row) {
                unset($row['surfaces']);
                return $row;
            }, $this->contractImplementers($name, ['surface' => $surface]));
            if ($impl) {
                $out[$name] = $impl;
            }
        }
        return $out;
    }
    public function advertisedContracts()
    {
        $out = [];
        foreach ($this->coreContracts as $name => $def) {
            if (empty($def['advertise'])) {
                continue;
            }
            $impl = $this->contractImplementers($name);
            if (!$impl) {
                continue;
            }
            $provides = [];
            foreach ($impl as $x) {
                foreach ($x['provides'] ?? [] as $v) {
                    $provides[$v] = true;
                }
            }
            $provides = array_keys($provides);
            sort($provides, SORT_STRING);
            $out[$name] = ['provides' => $provides, 'providers' => array_map(function ($x) {
                return ['title' => $x['title'], 'provides' => $x['provides'] ?? []];
            }, $impl)];
        }
        return $out;
    }

    public function isListed($pg)
    {
        $m = $pg['metadata'] ?? [];
        $str = function ($v) {
            return is_bool($v) ? ($v ? 'true' : 'false') : strtolower((string) $v);
        };
        $no = function ($v) use ($str) {
            return $v === false || $v === 0 || in_array($str($v), ['false', '0', 'no', 'off'], true);
        };
        $yes = function ($v) use ($str) {
            return $v === true || $v === 1 || in_array($str($v), ['true', '1', 'yes', 'on'], true);
        };
        return !(array_key_exists('published', $m) && $no($m['published']))
            && !(array_key_exists('hideInMenu', $m) && $yes($m['hideInMenu']))
            && !in_array($pg['id'] ?? null, $this->fragments, true);
    }
    public function listRecords($type, $query = [])
    {
        $listed = array_key_exists('listed', $query) ? $query['listed'] : null;
        unset($query['listed']);
        $out = [];
        foreach ($this->recordsOf($type) as $r) {
            if ($listed !== null && !($type === 'page' && $this->isListed($r) === $listed)) {
                continue;
            }
            foreach ($query as $k => $v) {
                if (($r[$k] ?? null) !== $v) {
                    continue 2;
                }
            }
            $out[] = $r;
        }
        return $out;
    }

    // ---- shipped records (spec/04): registries/records/<entity>/*.yaml, records of another plugin's entity ----
    /** The primary key of a shipped record. */
    const RECORD_UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';
    /** The plugin that defines an entity type and lets others ship records of it, or null. */
    private function shippableBy($type)
    {
        foreach ($this->plugins as $p) {
            if ($p->status !== 'refused' && ($p->entities[$type]['shippable'] ?? null) === true) {
                return $p;
            }
        }
        return null;
    }
    private function shipWarn($p, $message)
    {
        if (isset($this->shippedWarned["{$p->id}|$message"])) {
            return;
        }
        $this->shippedWarned["{$p->id}|$message"] = true;
        $this->log[] = ['level' => 'warn', 'plugin' => $p->id, 'message' => $message];
    }
    /**
     * The records one installed plugin ships for a type: only for an entity it defines, depends on or suggests.
     * Reads its registry files; loads none of its code.
     */
    private function shippedFiles($p, $type)
    {
        $definer = $this->shippableBy($type);
        if ($definer === null || $p->status === 'refused') {
            return [];
        }
        $related = array_map(function ($d) {
            return explode('@', $d)[0];
        }, array_merge($p->manifest['dependencies'] ?? [], $p->manifest['suggests'] ?? []));
        if ($p !== $definer && !in_array($definer->id, $related, true)) {
            return [];
        }
        $key = "{$p->dir}|$type";
        if (isset($this->shippedCache[$key])) {
            return $this->shippedCache[$key];
        }
        $dir = "{$p->dir}/registries/records/$type";
        $out = [];
        foreach (is_dir($dir) ? self::listDir($dir, '/\.(ya?ml|json)$/') : [] as $f) {
            try {
                $r = self::readAny("$dir/$f");
            } catch (\Throwable $e) {
                $r = null; // reported below
            }
            $missing = is_array($r) ? array_filter($definer->entities[$type]['requiredFields'] ?? [], function ($k) use ($r) {
                return !isset($r[$k]) || $r[$k] === '';
            }) : [];
            if (!is_array($r) || !is_string($r['uuid'] ?? null) || !preg_match(self::RECORD_UUID, $r['uuid'])) {
                $this->shipWarn($p, "registries/records/$type/$f: not a record with a uuid; left out");
            } elseif ($missing) {
                $this->shipWarn($p, "registries/records/$type/$f: missing " . implode(', ', $missing) . '; left out');
            } else {
                $out[] = array_merge($r, ['shipped' => ['plugin' => $p->id, 'title' => $p->manifest['title'] ?? $p->id]]);
            }
        }
        return $this->shippedCache[$key] = $out;
    }
    /** What active plugins ship for a type now, by uuid. A stored record with the same uuid is the site's own and wins. */
    private function shippedRecords($type)
    {
        $out = [];
        $definer = $this->shippableBy($type);
        if ($definer === null || $definer->status !== 'active') {
            return $out;
        }
        foreach ($this->activePlugins() as $p) {
            foreach ($this->shippedFiles($p, $type) as $r) {
                if (isset($this->records[$type][$r['uuid']])) {
                    $this->shipWarn($p, "$type {$r['uuid']}: a stored record has this uuid and is used instead");
                } elseif (isset($out[$r['uuid']])) {
                    $this->shipWarn($p, "$type {$r['uuid']}: already shipped by {$out[$r['uuid']]['shipped']['plugin']}; left out");
                } else {
                    $out[$r['uuid']] = $r;
                }
            }
        }
        return $out;
    }
    /** Stored and shipped records of a type, by key; core's own types are never shipped and are answered as held. */
    public function recordsOf($type)
    {
        return ($this->records[$type] ?? []) + $this->shippedRecords($type);
    }
    public function recordOf($type, $id)
    {
        return $this->records[$type][$id] ?? $this->shippedRecords($type)[$id] ?? null;
    }
    /** Which installed plugin ships a record, on or off, so an editor can be told what to turn back on; or null. */
    public function shippedBy($type, $id)
    {
        foreach ($this->plugins as $p) {
            foreach ($this->shippedFiles($p, $type) as $r) {
                if ($r['uuid'] === $id) {
                    return ['plugin' => $p->id, 'title' => $p->manifest['title'] ?? $p->id, 'status' => $p->status];
                }
            }
        }
        return null;
    }
    /**
     * What active plugins say a view can use of their entities (spec/04, What a view can use), in load order. An
     * entity is private unless its records are in the site's public folder and it holds no personal data, whatever it
     * says. Mirrors the reference engine's entityViews.
     *
     * @return array<int, array<string, mixed>>
     */
    public function entityViews()
    {
        $out = [];
        foreach ($this->activePlugins() as $p) {
            foreach ($p->entities as $type => $def) {
                if (empty($def['views']['fields'])) {
                    continue;
                }
                $store = $p->stores[$def['store'] ?? ''] ?? null;
                $open = $store !== null && in_array($store['scope'], ['site', 'manifest'], true)
                    && ($store['personalData'] ?? false) !== true && ($def['personalData'] ?? false) !== true
                    && ($def['views']['private'] ?? false) !== true;
                $fields = [];
                foreach ($def['views']['fields'] as $name => $f) {
                    $fields[] = ['name' => $name, 'title' => $f['title'], 'type' => $f['type'], 'from' => $f['from'] ?? $name]
                        + (($f['show'] ?? null) === false ? ['show' => false] : [])
                        + (($f['private'] ?? null) === true ? ['private' => true] : []);
                }
                $out[] = [
                    'type' => $type,
                    'plugin' => ['id' => $p->id, 'title' => $p->manifest['title'] ?? $p->id],
                    'primaryKey' => $def['primaryKey'] ?? 'uuid',
                    'title' => $def['views']['title'],
                    'private' => !$open,
                    'fields' => $fields,
                ];
            }
        }
        return $out;
    }
    /**
     * The fields active plugins keep on a core record (`metadata.<type>.fields`) that say what a view can use of them
     * (spec/04, What a view can use), in load order. Each is named after its plugin, so two never clash. Mirrors the
     * reference engine's entityViewFields.
     *
     * @return array<int, array<string, mixed>>
     */
    public function entityViewFields($type)
    {
        $out = [];
        foreach ($this->activePlugins() as $p) {
            foreach ($p->entityMeta[$type]['fields'] ?? [] as $field => $def) {
                if (empty($def['view'])) {
                    continue;
                }
                $out[] = [
                    'name' => preg_replace_callback('/-([A-Za-z0-9])/', function ($m) {
                        return strtoupper($m[1]);
                    }, "{$p->id}-$field"),
                    'title' => $def['view']['title'],
                    'type' => $def['view']['type'],
                    'plugin' => ['id' => $p->id, 'title' => $p->manifest['title'] ?? $p->id],
                    'field' => $field,
                    'private' => ($def['view']['private'] ?? null) === true,
                ];
            }
        }
        return $out;
    }
    private function shippedVeto($type, $id)
    {
        $r = $this->shippedRecords($type)[$id] ?? null;
        return $r === null ? null : ['status' => 409, 'message' => "$type $id comes with {$r['shipped']['title']} and is read-only; make a copy to change it"];
    }
    public function siteInfo()
    {
        if ($this->site === null) {
            return null;
        }
        $rec = $this->records['site'][$this->site['id']] ?? [];
        $domain = $rec['metadata']['site']['domain'] ?? null;
        $url = rtrim((string) ($domain ?: "https://haxcms.example.invalid/sites/{$this->site['name']}/"), '/') . '/';
        // the stand-in address above is for tests; a host that has no address to give says so (spec/13, site)
        return $this->site + ['url' => $url, 'hasUrl' => $this->hasUrl !== false, 'knowsVisitors' => $this->knowsVisitors === true];
    }
    public function elements($p)
    {
        $d = "{$p->dir}/registries/elements";
        return is_dir($d) ? array_map(function ($f) use ($d) {
            return self::readAny("$d/$f");
        }, self::listDir($d, '/\.(ya?ml|json)$/')) : [];
    }

    // legacy.settings (spec/02): `config:a.b` is the core config; anything else is a path in site.json
    public function legacyLocation($path)
    {
        if (strpos($path, 'config:') === 0) {
            return ['type' => 'config', 'id' => 'core', 'keys' => explode('.', substr($path, 7))];
        }
        return ['type' => 'site', 'id' => $this->site['id'], 'keys' => explode('.', $path)];
    }
    public function legacyValue($path)
    {
        if ($this->site === null && strpos($path, 'config:') !== 0) {
            return null;
        }
        $l = $this->legacyLocation($path);
        return self::getPath($this->records[$l['type']][$l['id']] ?? null, implode('.', $l['keys']));
    }
    public function effectiveSettings($p)
    {
        $out = $p->settings;
        foreach ($p->manifest['legacy']['settings'] ?? [] as $key => $path) {
            if (isset($p->explicit[$key])) {
                continue;
            }
            $v = $this->legacyValue($path);
            if ($v !== null && $v !== '') {
                $out[$key] = $this->coerceSetting($p, $key, $v);
            }
        }
        return $out;
    }
    public function coerceSetting($p, $key, $v)
    {
        foreach ($p->form as $f) {
            if (($f['property'] ?? null) !== $key) {
                continue;
            }
            if (($f['inputMethod'] ?? null) === 'boolean') {
                if (is_bool($v)) {
                    return $v;
                }
                return $v === 1 || in_array(strtolower((string) $v), ['1', 'true', 'yes', 'on'], true);
            }
            if (($f['inputMethod'] ?? null) === 'number') {
                return $v + 0;
            }
            return $v;
        }
        return $v;
    }
    public function moveLegacySettings($p)
    {
        $moved = [];
        foreach ($p->manifest['legacy']['settings'] ?? [] as $key => $path) {
            $v = $this->legacyValue($path);
            if ($v === null || $v === '') {
                continue;
            }
            if (!isset($p->explicit[$key])) {
                $moved[$key] = $this->coerceSetting($p, $key, $v);
            }
            $l = $this->legacyLocation($path);
            $rec = $this->records[$l['type']][$l['id']];
            self::removePath($rec, $l['keys']);
            $this->saveEntity($l['type'], $rec);
        }
        if ($moved) {
            $r = $this->saveConfig($p->id, $moved);
            if ($r['status'] !== 200) {
                throw new RuntimeException('moving legacy settings failed: ' . $r['body']['error']);
            }
            $this->log[] = ['level' => 'info', 'plugin' => $p->id, 'message' => 'moved ' . implode(', ', array_keys($moved)) . ' from the core location into plugin settings'];
        }
    }
    // remove the key, then any parent it leaves empty
    private static function removePath(array &$rec, array $keys)
    {
        $k = array_shift($keys);
        if (!$keys) {
            unset($rec[$k]);
            return;
        }
        if (!isset($rec[$k]) || !is_array($rec[$k])) {
            return;
        }
        self::removePath($rec[$k], $keys);
        if ($rec[$k] === []) {
            unset($rec[$k]);
        }
    }

    // ---- network ----
    public static function isPrivateHost($host)
    {
        return (bool) (preg_match('/^(localhost|127\.|10\.|192\.168\.|169\.254\.|0\.|\[?::1\]?$)/', $host) || preg_match('/^172\.(1[6-9]|2\d|3[01])\./', $host) || substr($host, -9) === '.internal' || substr($host, -6) === '.local');
    }
    private static function hostOf($url)
    {
        $h = parse_url((string) $url, PHP_URL_HOST);
        if (!is_string($h) || $h === '') {
            throw new RuntimeException("Invalid URL: $url");
        }
        return strtolower($h);
    }
    /**
     * ctx->fetch: redirects are followed (up to 5) and every hop is checked again: egress list, then the SSRF guard.
     * In this engine the answer comes from fetch fakes (exact URL, URL without query, host); a host turns live
     * network on by overriding fetchLive().
     * @return array{status: int, url: string, headers: array, body: string}
     */
    public function fetchFor($p, $url, $init = [])
    {
        $current = (string) $url;
        for ($hop = 0; $hop < 6; $hop++) {
            $host = self::hostOf($current);
            $hosts = $this->egressHosts($p);
            if (self::isPrivateHost($host)) {
                throw new RuntimeException("fetch to $host not allowed (private address)");
            }
            if (!in_array('network:egress', $p->manifest['capabilities'] ?? [], true) || !(in_array('*', $hosts, true) || in_array($host, $hosts, true))) {
                throw new RuntimeException("fetch to $host not allowed" . ($hop ? ' (redirected)' : ''));
            }
            $this->secretGuard($p, $host, $current, $init, $hop);
            // header names are recorded so cases can see where a key travelled; values never are
            $headerNames = array_map('strtolower', array_map('strval', array_keys((array) ($init['headers'] ?? []))));
            sort($headerNames);
            $this->fetchCalls[] = ['plugin' => $p->id, 'method' => strtoupper($init['method'] ?? 'GET'), 'url' => $current, 'headers' => $headerNames];
            $res = $this->fetchOnce($p, $current, $init, $host);
            $status = $res['status'];
            if (in_array($status, [301, 302, 303, 307, 308], true) && !empty($res['headers']['location'])) {
                $current = self::resolveUrl($current, $res['headers']['location']);
                continue;
            }
            $res['url'] = $current;
            return $res;
        }
        throw new RuntimeException('too many redirects');
    }
    /** One hop, no redirects followed. Fakes here; HAXCMSPluginHost goes to the network when live. */
    protected function fetchOnce($p, $url, $init, $host)
    {
        $fakes = $this->fetchFakes;
        $fake = $fakes[$url] ?? $fakes[explode('?', $url)[0]] ?? $fakes[$host] ?? null;
        if (!$fake) {
            throw new RuntimeException('network is disabled in the harness');
        }
        $headers = [];
        foreach ($fake['headers'] ?? [] as $k => $v) {
            $headers[strtolower($k)] = $v;
        }
        $body = is_string($fake['body'] ?? null) ? $fake['body'] : json_encode($fake['body'] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return ['status' => $fake['status'] ?? 200, 'headers' => $headers, 'body' => $body];
    }
    public static function resolveUrl($base, $location)
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $location)) {
            return $location;
        }
        $b = parse_url($base);
        $origin = $b['scheme'] . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
        if (strpos($location, '//') === 0) {
            return $b['scheme'] . ':' . $location;
        }
        if (strpos($location, '/') === 0) {
            return $origin . $location;
        }
        $dir = preg_replace('#/[^/]*$#', '/', $b['path'] ?? '/');
        return $origin . $dir . $location;
    }
    // egress: fixed hosts, plus hosts of the URLs in any setting named by { setting } (spec/08)
    public function egressHosts($p)
    {
        return $this->hostsFrom($p, $p->manifest['egress'] ?? []);
    }
    /**
     * x-secret-egress (spec/07): a secret setting's value may only travel (URL, header or body; plain, URL-encoded or
     * base64) to the hosts its field names. A secret field without x-secret-egress may go to any egress host.
     */
    public function secretGuard($p, $host, $url, $init, $hop)
    {
        $eff = $this->effectiveSettings($p);
        $carriers = [(string) $url];
        foreach ((array) ($init['headers'] ?? []) as $v) {
            $carriers[] = (string) $v;
        }
        $carriers[] = is_string($init['body'] ?? null) ? $init['body'] : '';
        foreach ($p->form as $f) {
            if (empty($f['x-secret']) || !isset($f['x-secret-egress']) || !is_array($f['x-secret-egress'])) {
                continue;
            }
            $v = $eff[$f['property']] ?? null;
            if (!is_string($v) || strlen($v) < 4) {
                continue;
            }
            $forms = [$v, rawurlencode($v), base64_encode($v)];
            $carried = false;
            foreach ($carriers as $c) {
                foreach ($forms as $x) {
                    if ($x !== '' && strpos($c, $x) !== false) {
                        $carried = true;
                    }
                }
            }
            if (!$carried) {
                continue;
            }
            $allowed = $this->hostsFrom($p, $f['x-secret-egress']);
            if (!(in_array('*', $allowed, true) || in_array($host, $allowed, true))) {
                throw new RuntimeException("secret setting \"{$f['property']}\" may not be sent to $host" . ($hop ? ' (redirected)' : ''));
            }
        }
    }
    /** Hosts named by a list of egress-shaped entries (egress itself, or a secret field's x-secret-egress). */
    public function hostsFrom($p, array $entries)
    {
        $eff = $this->effectiveSettings($p);
        $out = [];
        foreach ($entries as $e) {
            if (is_string($e)) {
                $out[] = $e;
            } elseif (!empty($e['any'])) {
                $out[] = '*';
            } elseif (!empty($e['input'])) {
                if ($p->inputHost) {
                    $out[] = $p->inputHost;
                }
            } else {
                foreach (explode("\n", (string) ($eff[$e['setting']] ?? '')) as $u) {
                    $h = parse_url(trim($u), PHP_URL_HOST);
                    if (is_string($h) && $h !== '' && preg_match('#^[a-z][a-z0-9+.-]*://#i', trim($u))) {
                        $out[] = strtolower($h);
                    }
                }
            }
        }
        return $out;
    }
    // x-hax-proxy (spec/05): a GET answered by core from the declaration, with no plugin code
    public function proxy($p, $op, $req)
    {
        $d = $op['proxy'];
        $eff = $this->effectiveSettings($p);
        $fill = function ($v) use ($eff) {
            return preg_replace_callback('/\{\{settings\.(\w+)\}\}/', function ($m) use ($eff) {
                return (string) ($eff[$m[1]] ?? '');
            }, (string) $v);
        };
        $url = $fill($d['url']);
        $parts = explode('?', $url, 2);
        parse_str($parts[1] ?? '', $q);
        foreach ($d['query'] ?? [] as $k => $v) {
            $q[$k] = $fill($v);
        }
        foreach ($d['pass'] ?? [] as $k) {
            if (isset($req['query'][$k])) {
                $q[$k] = (string) $req['query'][$k];
            }
        }
        $url = $parts[0] . ($q ? '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986) : '');
        try {
            $res = $this->fetchFor($p, $url);
            $body = json_decode($res['body'], true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $body = $res['body'];
            }
            return ['status' => $res['status'], 'body' => $body];
        } catch (\Throwable $e) {
            $this->log[] = ['level' => 'warn', 'plugin' => $p->id, 'message' => ($op['operationId'] ?: 'proxy') . ': ' . $e->getMessage()];
            return ['status' => 502, 'body' => ['error' => parse_url($url, PHP_URL_HOST) . ' could not be reached']];
        }
    }
    // ctx->exec: checks the exec list, records the call (file names only), answers from exec fakes
    public function execFor($p, $cmd, $args, $opts = [])
    {
        if (!in_array('exec:run', $p->manifest['capabilities'] ?? [], true) || !in_array($cmd, $p->manifest['exec'] ?? [], true)) {
            throw new RuntimeException("{$p->id} may not run \"$cmd\" (not in its exec list)");
        }
        if (!is_array($args) || array_filter($args, function ($a) {
            return !is_string($a);
        })) {
            throw new RuntimeException('exec args must be a list of strings (no shell)');
        }
        $files = array_keys($opts['files'] ?? []);
        sort($files, SORT_STRING);
        $this->execCalls[] = ['plugin' => $p->id, 'cmd' => $cmd, 'args' => array_map(function ($a) {
            return str_replace('{tmp}', '<tmp>', $a);
        }, $args), 'files' => $files];
        return $this->execOnce($p, $cmd, $args, (array) $opts);
    }
    /**
     * Runs one checked command. Here the answer comes from the case's exec fakes; HAXCMSPluginHost runs the command
     * for real (no shell, a private {tmp} folder for files, a timeout).
     */
    protected function execOnce($p, $cmd, array $args, array $opts)
    {
        $fake = $this->execFakes[$cmd] ?? null;
        if (!$fake) {
            throw new RuntimeException("exec \"$cmd\" has no fake in this case (run.exec)");
        }
        return ['code' => $fake['code'] ?? 0, 'stdout' => $fake['stdout'] ?? '', 'stderr' => $fake['stderr'] ?? ''];
    }
    public function effectivePrivacy($p)
    {
        $pr = $p->manifest['privacy'] ?? null;
        if (!$pr) {
            return null;
        }
        if (empty($pr['consentSetting']) || ($p->settings[$pr['consentSetting']] ?? null) === true) {
            return $pr;
        }
        return array_merge($pr, ['requiresConsent' => []]);
    }

    // a required settings field without a value is an unmet requirement on its own (spec/03)
    public function requiredUnmet($p)
    {
        $eff = $this->effectiveSettings($p);
        // what this backend's target cannot give the plugin comes first (spec/14): no setting fixes that
        $out = $p->targetUnmet;
        foreach ($p->form as $f) {
            $v = $eff[$f['property']] ?? null;
            if (!empty($f['required']) && ($v === null || $v === '')) {
                $out[] = ['key' => "settings.{$f['property']}", 'message' => 'Set ' . ($f['title'] ?? $f['property'])];
            }
        }
        return $out;
    }
    public function refreshStatus($p)
    {
        $before = $this->fire('plugin.before.requirements', $this->requiredUnmet($p), ['only' => $p->id, 'includeInactive' => true]);
        $p->unmet = $before['subject'] ?: [];
        $prev = $p->status;
        $p->status = $p->unmet ? 'inactive' : 'active';
        $this->fire('plugin.after.requirements', ['id' => $p->id, 'scope' => 'system', 'status' => $p->status, 'unmet' => $p->unmet], ['only' => $p->id, 'includeInactive' => true, 'previous' => $prev]);
    }

    // ---- enable / disable (spec/03) ----
    /** Where a plugin can be turned on (spec/03): the manifest's enableScopes, both scopes when it says nothing. */
    public static function enableScopesOf($m)
    {
        $s = is_array($m) && isset($m['enableScopes']) && is_array($m['enableScopes']) ? array_values($m['enableScopes']) : [];
        return count($s) ? $s : ['site', 'system'];
    }
    /**
     * Whether the deployment's sitePlugins enabled list offers a plugin to sites (spec/03, Plugins offered to sites):
     * a list is an allow list, a map works like the enabled themes (false is not offered, an id it does not name is),
     * and null (no file) offers everything. Mirrors offeredBySitePlugins in the reference engine.
     */
    public static function offeredBySitePlugins($list, $id)
    {
        if ($list === null) {
            return true;
        }
        if (is_array($list) && array_key_exists('sitePlugins', $list)) {
            $list = $list['sitePlugins'];
        }
        if (is_array($list) && array_is_list($list)) {
            return in_array($id, $list, true);
        }
        if (is_array($list)) {
            return !(array_key_exists($id, $list) && $list[$id] === false);
        }
        return true;
    }
    /** Where this engine runs: one site's engine, or the system's (spec/06, Scopes). */
    public function scopeName()
    {
        return $this->site !== null ? 'site' : 'system';
    }
    /** The subject of plugin.* lifecycle hooks: which plugin, where, and the enable choices it was given. */
    public function lifecycleSubject($p, $options = null)
    {
        $subject = ['id' => $p->id, 'version' => $p->manifest['version'], 'scope' => $this->scopeName()];
        if ($this->site !== null) {
            $subject['siteId'] = $this->site['id'];
        }
        if ($options) {
            $subject['options'] = $options;
        }
        return $subject;
    }
    /** The enable choices a plugin declares for this engine's scope (spec/03, Enable choices). */
    public function enableFields($p)
    {
        $scope = $this->scopeName();
        return array_values(array_filter($p->manifest['enableOptions'] ?? [], function ($f) use ($scope) {
            return !isset($f['scopes']) || in_array($scope, (array) $f['scopes'], true);
        }));
    }
    /**
     * Check the enable choices given against the ones the plugin declares for this scope: unknown keys and values of
     * the wrong kind are refused, a choice left out takes its default. Mirrors the reference engine's enableChoices.
     * @return array ['options' => array|null] or ['error' => string]
     */
    public function enableChoices($p, $given)
    {
        $fields = $this->enableFields($p);
        $given = is_array($given) ? $given : [];
        if (!$fields) {
            return $given ? ['error' => 'this plugin has no enable choices here'] : ['options' => null];
        }
        // a list is not a set of choices (JSON [] and {} decode alike here)
        $values = array_is_list($given) ? [] : $given;
        foreach (array_keys($values) as $k) {
            $known = false;
            foreach ($fields as $f) {
                if (($f['property'] ?? null) === (string) $k) {
                    $known = true;
                    break;
                }
            }
            if (!$known) {
                return ['error' => "unknown enable choice: $k"];
            }
        }
        $options = [];
        foreach ($fields as $f) {
            $prop = $f['property'];
            if (array_key_exists($prop, $values)) {
                $v = $values[$prop];
            } elseif (array_key_exists('default', $f)) {
                $v = $f['default'];
            } else {
                continue;
            }
            $method = $f['inputMethod'] ?? 'textfield';
            if ($method === 'boolean') {
                $ok = is_bool($v);
            } elseif ($method === 'select') {
                $key = is_bool($v) ? ($v ? 'true' : 'false') : (is_scalar($v) ? (string) $v : null);
                $ok = $key !== null && is_array($f['options'] ?? null) && array_key_exists($key, $f['options']);
            } else {
                // up to 1000 characters, counted as JavaScript counts them (UTF-16 code units), like the reference
                $ok = is_string($v) && strlen((string) mb_convert_encoding($v, 'UTF-16LE', 'UTF-8')) / 2 <= 1000;
            }
            if (!$ok) {
                return ['error' => "enable choice $prop has the wrong kind of value"];
            }
            $options[$prop] = $v;
        }
        return ['options' => $options];
    }
    /** @param array $opts options: the plugin's enable choices (spec/03), checked here */
    /** The scope turning this plugin on asks for (spec/03, spec/05), or null. */
    public static function enableReauthOf($m)
    {
        $declared = is_array($m) ? ($m['reauthentication'] ?? null) : null;
        return is_array($declared) && !empty($declared['enable']) ? ($m['id'] ?? '') . '.enable' : null;
    }

    /** What refuses an operation or an enable that asks for a fresh sign-in check the caller has not just passed. */
    public static function reauthRefusal($scope)
    {
        return ['status' => 403, 'body' => ['error' => 'A fresh sign-in check is required', 'code' => 'REAUTH_REQUIRED', 'scope' => $scope]];
    }

    public function enable($id, $opts = [])
    {
        $p = $this->get($id);
        if (!$p) {
            return ['status' => 404, 'body' => ['error' => 'not installed']];
        }
        if ($p->status === 'refused') {
            return ['status' => 409, 'body' => ['error' => $p->reason]];
        }
        // only where the manifest says it can be turned on, and on a site only when the deployment offers it
        // (spec/03); refused before any hook runs. A site's own copy (tier site) is not the deployment's to offer.
        $scopes = self::enableScopesOf($p->manifest);
        if (!in_array($this->scopeName(), $scopes, true)) {
            return ['status' => 409, 'body' => ['error' => 'this plugin is not turned on in this scope', 'enableScopes' => $scopes]];
        }
        if ($this->site !== null && $p->tier !== 'site' && !self::offeredBySitePlugins($this->sitePlugins, $id)) {
            return ['status' => 409, 'body' => ['error' => 'not offered to sites by this deployment']];
        }
        // it could never do its job on this target (spec/14), so it is not turned on; one already on (a site that moved
        // here) stays on, inactive, and can be turned off
        if ($p->targetUnmet) {
            $why = implode('; ', array_column($p->targetUnmet, 'message'));
            return ['status' => 409, 'body' => ['error' => "this plugin cannot run here: $why", 'unmet' => $p->targetUnmet]];
        }
        // Security (SEC-REAUTH): a plugin whose manifest says reauthentication.enable is turned on only by a caller who has just
        // passed the fresh sign-in check for <id>.enable (spec/03); a Kit, an import or a script carries none, so it
        // stays off
        $enableScope = self::enableReauthOf($p->manifest);
        if ($enableScope !== null && (is_array($opts) ? ($opts['reauth'] ?? null) : null) !== $enableScope) {
            return self::reauthRefusal($enableScope);
        }
        $choices = $this->enableChoices($p, is_array($opts) ? ($opts['options'] ?? null) : null);
        if (isset($choices['error'])) {
            return ['status' => 400, 'body' => ['error' => $choices['error']]];
        }
        $subject = $this->lifecycleSubject($p, $choices['options']);
        $was = $p->status;
        $this->loadEntry($p);
        if ($p->status === 'failed' && $p->instance === null && is_string($p->reason) && strpos($p->reason, 'entry failed') === 0) {
            return ['status' => 409, 'body' => ['error' => $p->reason, 'status' => 'failed', 'previous' => $was]];
        }
        // a dependency that is off keeps it off; the caller enables the dependency first (after confirmation, spec/03)
        $missing = [];
        foreach ($p->manifest['dependencies'] ?? [] as $dep) {
            $d = $this->get(explode('@', $dep)[0]);
            if (!$d || !($d->status === 'active' || $d->status === 'inactive')) {
                $missing[] = explode('@', $dep)[0];
            }
        }
        if ($missing) {
            return ['status' => 409, 'body' => ['error' => 'enable its dependencies first', 'dependencies' => $missing]];
        }
        $p->reason = null;
        $p->status = 'active';
        try {
            // install hooks run once per scope: once for the system, once for each site
            $installKey = $id . ':' . ($this->site !== null ? $this->site['id'] : 'system');
            $first = !isset($this->installed[$installKey]);
            foreach (array_merge($first ? ['plugin.before.install'] : [], ['plugin.before.enable']) as $name) {
                $r = $this->fire($name, $subject, ['strict' => true]);
                if (!empty($r['veto'])) {
                    throw new RuntimeException($r['veto']['message']);
                }
            }
            if ($first) {
                $this->installed[$installKey] = true;
                $this->markInstalled($p);
                $this->moveLegacySettings($p);
                $this->fire('plugin.after.install', $subject, ['strict' => true]);
            }
            $this->fire('plugin.after.enable', $subject, ['strict' => true]);
            $this->refreshStatus($p);
            return ['status' => 200, 'body' => ['id' => $id, 'status' => $p->status] + ($choices['options'] ? ['options' => $choices['options']] : [])];
        } catch (\Throwable $e) {
            $p->status = 'failed';
            $p->reason = $e->getMessage();
            $this->log[] = ['level' => 'error', 'plugin' => $id, 'message' => 'enable failed: ' . $e->getMessage()];
            return ['status' => 409, 'body' => ['error' => $e->getMessage(), 'status' => 'failed', 'previous' => $was]];
        }
    }
    /** A host records first installs so they survive requests. */
    protected function markInstalled($p)
    {
    }

    /** @param array $opts options: the choices it was enabled with (its record keeps them), for its disable hooks */
    public function disable($id, $opts = [])
    {
        $p = $this->get($id);
        if (!$p) {
            return ['status' => 404, 'body' => ['error' => 'not installed']];
        }
        if (!empty($p->manifest['required'])) {
            return ['status' => 409, 'body' => ['error' => 'required plugins cannot be disabled']];
        }
        $dependents = [];
        foreach ($this->plugins as $x) {
            if ($x->status !== 'active' && $x->status !== 'inactive') {
                continue;
            }
            foreach ($x->manifest['dependencies'] ?? [] as $d) {
                if (explode('@', $d)[0] === $id) {
                    $dependents[] = $x->id;
                    break;
                }
            }
        }
        if ($dependents) {
            return ['status' => 409, 'body' => ['error' => 'other plugins depend on it', 'dependents' => $dependents]];
        }
        $given = is_array($opts) && is_array($opts['options'] ?? null) && $opts['options'] ? $opts['options'] : null;
        $subject = $this->lifecycleSubject($p, $given);
        $r = $this->fire('plugin.before.disable', $subject);
        if (!empty($r['veto'])) {
            return ['status' => $r['veto']['status'] ?: 409, 'body' => ['error' => $r['veto']['message']]];
        }
        $this->fire('plugin.after.disable', $subject);
        $p->status = 'disabled';
        $p->reason = 'disabled';
        // blocks already placed keep rendering; the owner is told where they are (spec/07)
        $tags = [];
        foreach ($this->elements($p) as $e) {
            if (($e['role'] ?? null) === 'block') {
                $tags[] = $e['tag'];
            }
        }
        $inUse = [];
        foreach ($this->records['page'] ?? [] as $pg) {
            $hit = array_values(array_filter($tags, function ($t) use ($pg) {
                return (bool) preg_match('/<' . preg_quote($t, '/') . '[\s>\/]/', (string) ($pg['content'] ?? ''));
            }));
            if ($hit) {
                $inUse[] = ['page' => $pg['id'], 'tags' => $hit];
            }
        }
        return ['status' => 200, 'body' => ['id' => $id, 'status' => 'disabled'] + ($inUse ? ['inUse' => $inUse] : [])];
    }

    // ---- ctx->mail (spec/13 section 4b): core sends; a plugin says what, and which setting holds the addresses ----
    const MAIL_ADDRESS = '/^[A-Za-z0-9.!#$%&\'*+\/=?^_`{|}~-]{1,64}@(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,63}$/D';
    const MAIL_RECIPIENTS = 10;
    const MAIL_SUBJECT = 300;
    const MAIL_TEXT = 50000;
    private static function isMailAddress($v)
    {
        return is_string($v) && strlen($v) <= 254 && preg_match(self::MAIL_ADDRESS, $v) === 1;
    }
    /** The addresses in a settings value, each once, and the first that is none. Mirrors the reference engine. */
    public static function mailAddresses($value)
    {
        $list = array_values(array_unique(preg_split('/[ \t\r\n,;]+/', is_string($value) ? $value : '', -1, PREG_SPLIT_NO_EMPTY)));
        $wrong = null;
        foreach ($list as $one) {
            if (!self::isMailAddress($one)) {
                $wrong = $one;
                break;
            }
        }
        return ['list' => $list, 'wrong' => $wrong, 'many' => count($list) > self::MAIL_RECIPIENTS];
    }
    /** Whether mail can go out here at all. A host answers for its own mail service. */
    public function mailIsReady()
    {
        return $this->mailReady === true;
    }
    /** This site's address on the install that sends (never the request's), with a trailing slash. A host answers. */
    public function mailBase()
    {
        return 'https://haxcms.example.invalid/' . ($this->site ? "sites/{$this->site['name']}/" : '');
    }
    /** One message handed over. It is sent after the response, never during it. */
    public function deliverMail($message)
    {
        $this->mailSent[] = $message;
    }
    public function mailAvailableTo($p)
    {
        return in_array('mail:send', $p->manifest['capabilities'] ?? [], true) && $this->mailIsReady();
    }
    public function mailLinkFor($p, $path)
    {
        if (!$this->mailAvailableTo($p)) {
            return '';
        }
        $rest = ltrim(is_scalar($path) ? (string) $path : '', '/');
        return $this->mailBase() . (preg_match('/^[A-Za-z0-9\/_-]*$/D', $rest) === 1 ? $rest : '');
    }
    /** The suffix of a language's files in registries/locales, "" for English and anything unknown. A host asks its registry. */
    public function localeCode($lang)
    {
        $code = strtolower(preg_split('/[-_]/', is_string($lang) ? $lang : '')[0]);
        return $code !== 'en' && preg_match('/^[a-z]{2,3}$/D', $code) === 1 ? $code : '';
    }
    /** What this plugin's mail says in the site's language: ['language' => code, 'words' => [key => text]]; English when it has no such words. */
    private function mailWords($p)
    {
        $lang = $this->site ? self::getPath($this->records['site'][$this->site['id']] ?? null, 'metadata.site.settings.lang') : null;
        $code = $this->localeCode($lang);
        $words = [];
        foreach ($code === '' ? [] : ['json', 'yaml', 'yml'] as $ext) {
            $file = "{$p->dir}/registries/locales/$code.$ext";
            if (is_file($file)) {
                $all = $ext === 'json' ? json_decode((string) file_get_contents($file), true) : \Symfony\Component\Yaml\Yaml::parseFile($file);
                foreach (is_array($all) ? $all : [] as $key => $text) {
                    if (strpos((string) $key, 'mail.') === 0 && is_string($text) && $text !== '') {
                        $words[substr((string) $key, 5)] = $text;
                    }
                }
                break;
            }
        }
        return ['language' => $words ? $code : 'en', 'words' => $words];
    }
    /** One of the manifest's mailText in the site's language, its {names} filled in. */
    public function mailTextFor($p, $key, $values)
    {
        $english = $p->manifest['mailText'] ?? [];
        if (!is_string($key) || !isset($english[$key])) {
            throw new RuntimeException("{$p->id} has no mailText \"" . (is_scalar($key) ? $key : '') . '"');
        }
        $values = is_object($values) ? (array) $values : (is_array($values) ? $values : []);
        return preg_replace_callback('/\{(\w+)\}/', function ($m) use ($values) {
            return isset($values[$m[1]]) && is_scalar($values[$m[1]]) ? (string) $values[$m[1]] : $m[0];
        }, $this->mailWords($p)['words'][$key] ?? $english[$key]);
    }
    /**
     * Security: recipients are named by a setting an admin saved (a field with x-mail-recipients), never given as
     * addresses, so nothing a visitor sends can choose where the install's mail goes. From belongs to the install.
     * Answers queued and, when nothing was, a reason: off | recipient | refused.
     */
    public function sendMailFor($p, $message)
    {
        if (!in_array('mail:send', $p->manifest['capabilities'] ?? [], true)) {
            throw new RuntimeException("{$p->id} needs the mail:send capability to send mail");
        }
        $m = is_object($message) ? (array) $message : (is_array($message) ? $message : []);
        $to = is_object($m['to'] ?? null) ? (array) $m['to'] : ($m['to'] ?? null);
        $setting = is_array($to) && is_string($to['setting'] ?? null) ? $to['setting'] : null;
        $marked = false;
        foreach ($p->form as $f) {
            $marked = $marked || ($setting !== null && ($f['property'] ?? null) === $setting && ($f['x-mail-recipients'] ?? null) === true);
        }
        if (!$marked) {
            throw new RuntimeException("{$p->id}: mail goes to { setting }, a settings field with x-mail-recipients");
        }
        if (!$this->mailIsReady()) {
            return ['queued' => 0, 'reason' => 'off'];
        }
        $given = self::mailAddresses($this->effectiveSettings($p)[$setting] ?? '');
        if (!$given['list'] || $given['wrong'] !== null || $given['many']) {
            return ['queued' => 0, 'reason' => 'recipient'];
        }
        $subject = is_string($m['subject'] ?? null) ? $m['subject'] : '';
        $text = is_string($m['text'] ?? null) ? str_replace("\r", "\n", str_replace("\r\n", "\n", $m['text'])) : '';
        $replyTo = $m['replyTo'] ?? '';
        // a line break in a subject or address could add a header, so it is refused, never cleaned
        if (
            preg_match('//u', $subject) !== 1 || preg_match('//u', $text) !== 1 ||
            preg_match('/[^ ]/', $subject) !== 1 || preg_match('/[\x00-\x1f\x7f]|\xe2\x80[\xa8\xa9]/', $subject) === 1 || strlen($subject) > self::MAIL_SUBJECT ||
            preg_match('/[^ \t\n]/', $text) !== 1 || preg_match('/[\x00-\x08\x0b-\x1f\x7f]/', $text) === 1 || strlen($text) > self::MAIL_TEXT ||
            ($replyTo !== '' && !self::isMailAddress($replyTo))
        ) {
            return ['queued' => 0, 'reason' => 'refused'];
        }
        $language = $this->mailWords($p)['language'];
        foreach ($given['list'] as $address) {
            $one = ['plugin' => $p->id, 'to' => $address, 'subject' => $subject, 'text' => $text, 'replyTo' => $replyTo] + ($language === 'en' ? [] : ['language' => $language]);
            // what an atomic operation says is only true once it is kept
            if ($this->currentTx && !empty($this->currentTx['atomic'])) {
                $this->currentTx->mail[] = $one;
            } else {
                $this->deliverMail($one);
            }
        }
        return ['queued' => count($given['list'])];
    }

    // ---- settings (spec/13 section 7) ----
    /**
     * Where a backend writes a plugin's saved settings (its record, and any secrets); this engine keeps them in memory
     * and names the file. Called between config.before.save and config.after.save. Mirrors the reference engine.
     */
    public function persistConfig($p)
    {
        // the plugin's record (spec/03): one JSON document per plugin in the system config folder
        if (!$this->tracesFiles) {
            $this->trace('write', ['scope' => 'system', 'path' => "plugins/{$p->id}.json"]);
        }
    }
    public function saveConfig($id, $values)
    {
        $p = $this->get($id);
        $values = (array) $values;
        // an address with a typo would only show as mail that never comes
        foreach ($p->form as $f) {
            if (($f['x-mail-recipients'] ?? null) !== true || !array_key_exists($f['property'], $values)) {
                continue;
            }
            $given = self::mailAddresses($values[$f['property']]);
            $wrong = mb_substr((string) $given['wrong'], 0, 60, 'UTF-8');
            if ($given['wrong'] !== null) {
                return ['status' => 422, 'body' => ['error' => "$wrong is not an email address"]];
            }
            if ($given['many']) {
                return ['status' => 422, 'body' => ['error' => 'Use at most ' . self::MAIL_RECIPIENTS . ' email addresses']];
            }
        }
        $subject = ['plugin' => $id, 'scope' => 'system', 'values' => array_merge($p->settings, $values)];
        $before = $this->fire('config.before.save', $subject, ['previous' => $p->settings, 'configOf' => $id]);
        if (!empty($before['veto'])) {
            return ['status' => $before['veto']['status'] ?: 409, 'body' => ['error' => $before['veto']['message']]];
        }
        $prev = $p->settings;
        $p->settings = (array) ($before['subject']['values'] ?? []);
        foreach (array_keys($values) as $k) {
            $p->explicit[$k] = true;
        }
        // the settings are written before config.after.save fires, so an after hook finds them saved (spec/06)
        $this->persistConfig($p);
        $this->fire('config.after.save', $before['subject'], ['previous' => $prev, 'configOf' => $id]);
        if ($p->status === 'active' || $p->status === 'inactive') {
            $this->refreshStatus($p);
        }
        return ['status' => 200, 'body' => ['status' => $p->status], 'warnings' => $before['warnings'] ?? []];
    }

    // ---- stores ----
    public function storeKey($p, $id)
    {
        $s = $p->stores[$id] ?? null;
        if (!$s) {
            throw new RuntimeException("{$p->id}: unknown store \"$id\"");
        }
        if (in_array($s['scope'], self::SITE_SCOPES, true)) {
            $this->requireSite("{$p->id}: store \"$id\" ({$s['scope']} scope)");
        }
        return "{$p->id}:{$s['scope']}:" . (in_array($s['scope'], self::SITE_SCOPES, true) ? $this->site['id'] : '-') . ":$id";
    }
    public function readStore($p, $id)
    {
        $s = $p->stores[$id] ?? null;
        if (!$s) {
            throw new RuntimeException("{$p->id}: unknown store \"$id\"");
        }
        if (array_key_exists($id, $p->storeOverrides)) {
            return $p->storeOverrides[$id];
        }
        if ($s['scope'] === 'package') {
            return self::readAny("{$p->dir}/data/{$s['file']}");
        }
        if ($s['scope'] === 'manifest') {
            $this->requireSite("{$p->id}: store \"$id\" (manifest scope)");
            return self::getPath($this->records['site'][$this->site['id']] ?? null, "metadata.plugins.{$p->id}.$id");
        }
        return $this->memory[$this->storeKey($p, $id)] ?? null;
    }
    public function writeStore($p, $id, $value)
    {
        if (isset($p->stores[$id]) && $p->stores[$id]['scope'] === 'package') {
            throw new RuntimeException("{$p->id}: store \"$id\" is read-only (package scope)");
        }
        unset($p->storeOverrides[$id]);
        $value = self::json($value);
        if ($this->tracing() && isset($p->stores[$id])) {
            $place = $this->storePlace($p, $id);
            // the resolver decides where a site-bound store goes; without a site there is nowhere, and nothing is written
            if (in_array($p->stores[$id]['scope'], self::SITE_SCOPES, true) && !$this->site) {
                $this->trace('write', $place + ['result' => 'refused']);
            } else {
                $this->traceResolve($p, $id);
                if (!$this->tracesFiles) {
                    $this->trace('write', $place);
                }
            }
        }
        if (isset($p->stores[$id]) && $p->stores[$id]['scope'] === 'manifest') {
            $this->requireSite("{$p->id}: store \"$id\" (manifest scope)");
            $this->bump('site', $this->site['id']);
            $this->records['site'][$this->site['id']]['metadata']['plugins'][$p->id][$id] = $value;
            return;
        }
        $this->memory[$this->storeKey($p, $id)] = $value;
    }

    // ---- ctx (spec/13 section 4) ----
    public function userFor($p)
    {
        if (!$this->user) {
            return null;
        }
        $full = in_array('users:full', $p->manifest['capabilities'] ?? [], true);
        $out = [];
        foreach ($this->user as $k => $v) {
            if ($k !== 'passwordHash' && $k !== 'tokens' && ($full || in_array($k, self::LIMITED_USER, true))) {
                $out[$k] = $v;
            }
        }
        return $out;
    }
    const VISITOR_HEADERS = ['cache-control' => 'private, no-store'];

    /** The visitor an operation gets: the person signed in to edit, else who the deployment says it is. Never a role. */
    private function visitorOf($visitor, $credentials)
    {
        $from = $credentials !== 'none' && $this->user ? $this->user : $visitor;
        $id = is_array($from) && is_string($from['id'] ?? null) ? trim($from['id']) : '';
        if ($id === '') {
            return null;
        }
        $name = $from['displayName'] ?? null;
        return ['id' => $id, 'displayName' => is_string($name) && trim($name) !== '' ? $name : $id];
    }
    public function makeCtx($p, array $extras = [])
    {
        return new HAXCMSPluginCtx($this, $p, $extras);
    }

    public function pluginSkills($audience)
    {
        $out = [];
        foreach ($this->activePlugins() as $x) {
            foreach ($x->manifest['skills'] ?? [] as $sk) {
                if (($sk['audience'] ?? null) !== $audience) {
                    continue;
                }
                $dir = "{$x->dir}/skills/{$sk['name']}";
                if (!is_file("$dir/SKILL.md")) {
                    continue;
                }
                $md = file_get_contents("$dir/SKILL.md");
                $meta = preg_match('/^---\n([\s\S]*?)\n---/', $md, $fm) ? (Yaml::parse($fm[1]) ?: []) : [];
                $files = array_values(array_filter(self::walk($dir), function ($f) {
                    return (bool) preg_match('/\.(md|json|txt)$/', $f);
                }));
                usort($files, function ($a, $b) {
                    return $a === 'SKILL.md' ? -1 : ($b === 'SKILL.md' ? 1 : strcmp($a, $b));
                });
                $out[] = ['plugin' => $x->id, 'name' => $sk['name'], 'description' => $meta['description'] ?? '', 'files' => array_map(function ($f) use ($dir) {
                    return ['path' => $f, 'content' => file_get_contents("$dir/$f")];
                }, $files)];
            }
        }
        return $out;
    }
    private static function walk($d, $pre = '')
    {
        $out = [];
        foreach (self::listDir($d, '/./') as $f) {
            if (is_dir("$d/$f")) {
                $out = array_merge($out, self::walk("$d/$f", "$pre$f/"));
            } else {
                $out[] = "$pre$f";
            }
        }
        return $out;
    }
    public static function globToRegex($pat)
    {
        $q = preg_quote($pat, '#');
        $q = str_replace(['\*\*', '\*'], ["\0", '[^/]*'], $q);
        return '#^' . str_replace("\0", '.*', $q) . '$#';
    }
    // managed files: only with output:managedFiles and only paths matching the manifest's managedFiles patterns
    public function writeManaged($p, $path, $content)
    {
        if (!in_array('output:managedFiles', $p->manifest['capabilities'] ?? [], true)) {
            throw new RuntimeException("{$p->id} needs output:managedFiles to write $path");
        }
        $ok = false;
        foreach ($p->manifest['managedFiles'] ?? [] as $x) {
            if (preg_match(self::globToRegex(is_string($x) ? $x : $x['path']), $path)) {
                $ok = true;
            }
        }
        if (!$ok || strpos($path, '..') !== false) {
            throw new RuntimeException("{$p->id} may not write $path: not in its managedFiles");
        }
        $owner = $this->managed[$path] ?? null;
        if ($owner && $owner['plugin'] !== $p->id) {
            throw new RuntimeException("$path is managed by {$owner['plugin']}");
        }
        $this->managed[$path] = ['plugin' => $p->id, 'content' => (string) $content];
        return ['path' => $path];
    }
    public function sitePath($p, $path)
    {
        $clean = ltrim((string) $path, '/');
        if (!preg_match('#^files/[A-Za-z0-9._/-]+$#', $clean) || strpos($clean, '..') !== false) {
            throw new RuntimeException("{$p->id}: site files live under files/ ($path)");
        }
        // Security (SEC-UPLOAD): files/ is served to visitors, so a plugin's file is held to what an upload is. No
        // part of the path starts with a dot (.htaccess, .user.ini: files that change how the server treats the
        // folder), and the name carries no extension a server may run. Refused, never renamed: the plugin asked for
        // that exact path.
        $segments = explode('/', $clean);
        foreach ($segments as $part) {
            if ($part !== '' && $part[0] === '.') {
                throw new RuntimeException("{$p->id}: no part of a site file's path starts with a dot ($path)");
            }
        }
        $extensions = array_slice(explode('.', strtolower($segments[count($segments) - 1])), 1);
        if (array_intersect($extensions, self::EXECUTABLE_FILE_EXTENSIONS)) {
            throw new RuntimeException("{$p->id}: a site file is never a script the server may run ($path)");
        }
        $this->requireSite("{$p->id}: site files");
        return $this->site['path'] . '/' . $clean;
    }
    // An archive as ctx->archive takes it: ['file' => 'files/<path>'] is a zip already in the site, read in place;
    // that needs files:read and follows the site file path rules. Anything else goes on to zipSource.
    public function archiveSource($p, $source)
    {
        if (is_array($source) && isset($source['file']) && is_string($source['file'])) {
            $this->requireCap($p, 'file', 'read');
            return ['path' => $this->sitePath($p, $source['file'])];
        }
        return $source;
    }
    // ctx->archive->extract (spec/13): entries of an archive written under a folder of the site's files/, each
    // streamed from the archive under the per-entry guards. Needs files:write; writes join the open transaction.
    public function extractToSite($p, $source, $opts = [])
    {
        $this->requireCap($p, 'file', 'write');
        $to = rtrim(ltrim((string) ($opts['to'] ?? ''), '/'), '/');
        // the folder is held to what a site file's path is, before anything is read
        $this->sitePath($p, "$to/x");
        $plan = self::planArchiveExtract($source, $to, $opts);
        $files = [];
        $wanted = [];
        foreach ($plan['write'] as $w) {
            $full = $this->sitePath($p, $w['path']);
            $this->rememberFile($full);
            if (!is_dir(dirname($full))) {
                mkdir(dirname($full), 0775, true);
            }
            $wanted[] = ['entry' => $w['entry'], 'dest' => $full];
        }
        foreach (self::extractArchiveEntries($source, $wanted, $opts) as $i => $done) {
            if (isset($done['problem'])) {
                throw new RuntimeException($done['problem']);
            }
            $files[$plan['write'][$i]['path']] = $done['bytes'];
        }
        return ['files' => $files, 'skipped' => $plan['skipped']];
    }
    public function putSiteFile($p, $path, $data)
    {
        $this->requireCap($p, 'file', 'write');
        $full = $this->sitePath($p, $path);
        $this->rememberFile($full);
        if (!is_dir(dirname($full))) {
            mkdir(dirname($full), 0775, true);
        }
        file_put_contents($full, base64_decode((string) $data));
        if (class_exists('HAXCMSPageCache', false)) {
            HAXCMSPageCache::changed();
        }
        return ['path' => $path];
    }
    public function rememberFile($full)
    {
        $tx = $this->currentTx;
        if ($tx && $tx->snap !== null && !array_key_exists($full, $tx->snap['files'])) {
            $tx->snap['files'][$full] = is_file($full) ? file_get_contents($full) : null;
        }
    }
    public function removeSiteFile($p, $path)
    {
        $this->requireCap($p, 'file', 'write');
        $full = $this->sitePath($p, $path);
        $this->rememberFile($full);
        return ['removed' => is_file($full) && @unlink($full)];
    }
    public function pluginOperations($filter = [])
    {
        $mcp = !empty($filter['mcp']);
        $out = [];
        foreach ($this->activePlugins() as $x) {
            if (empty($x->manifest['openapi'])) {
                continue;
            }
            $api = self::readAny("{$x->dir}/{$x->manifest['openapi']}");
            foreach ($api['paths'] ?? [] as $path => $verbs) {
                foreach ($verbs as $verb => $op) {
                    if (!is_array($op) || empty($op['operationId'])) {
                        continue;
                    }
                    if ($mcp && ($op['x-hax-mcp'] ?? null) !== true) {
                        continue;
                    }
                    $scope = $op['x-hax-scope'] ?? $api['x-hax-scope'] ?? 'site';
                    $out[] = ['plugin' => $x->id, 'operationId' => $op['operationId'], 'method' => strtoupper($verb), 'path' => ($scope === 'system' ? '/system/api' : '/x/api') . "/v1/plugins/{$x->id}$path", 'summary' => $op['summary'] ?? '', 'readOnly' => $verb === 'get', 'mcp' => ($op['x-hax-mcp'] ?? null) === true];
                }
            }
        }
        return $out;
    }
    public function staticPrompts()
    {
        $list = [];
        foreach ($this->activePlugins() as $x) {
            $f = $x->manifest['docs']['prompts'] ?? null;
            if ($f && is_file("{$x->dir}/$f")) {
                foreach (self::readAny("{$x->dir}/$f")['prompts'] ?? [] as $pr) {
                    $list[] = ['plugin' => $x->id] + $pr;
                }
            }
        }
        return $list;
    }
    public function pluginPrompts()
    {
        if ($this->collectingPrompts !== null) {
            return $this->collectingPrompts;
        }
        $list = $this->staticPrompts();
        $this->collectingPrompts = $list;
        try {
            $list = $this->fire('register.before.prompts', $list)['subject'];
        } finally {
            $this->collectingPrompts = null;
        }
        return $list;
    }
    public function activeList()
    {
        return array_map(function ($x) {
            return ['id' => $x->id, 'version' => $x->manifest['version'], 'privacy' => $this->effectivePrivacy($x), 'capabilities' => $x->manifest['capabilities'] ?? [], 'skills' => $x->manifest['skills'] ?? [], 'implements' => array_map(function ($i) {
                return is_string($i) ? $i : $i['name'];
            }, $x->manifest['implements'] ?? [])];
        }, $this->activePlugins());
    }
    public function assetUrl($p, $path)
    {
        if (!preg_match('#^frontend/dist/[A-Za-z0-9._/-]+$#', (string) $path) || strpos($path, '..') !== false) {
            throw new RuntimeException("{$p->id}: assets.url only serves files under frontend/dist");
        }
        return "x/api/v1/plugins/{$p->id}/assets/" . substr($path, strlen('frontend/dist/'));
    }

    /**
     * Front-end delivery (spec/07 8.3): what the editor and the page shell load from plugins, every plugin file as an
     * absolute URL under $baseUrl, the site's own base URL (https://host/sites/demo/), or the HAXcms root for the system
     * engine (files under system/api/). Blocks, apps, stax, Merlin and admin elements come from active plugins only;
     * `registry` keeps every installed plugin's elements so placed blocks keep rendering after it is turned off.
     * Parity: the reference engine's frontEnd (tests/check-front-end.mjs).
     */
    public function frontEnd($baseUrl, array $opts = [])
    {
        $parts = parse_url((string) $baseUrl);
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) || empty($parts['host'])) {
            throw new RuntimeException('frontEnd needs an http(s) base URL');
        }
        $root = rtrim((string) $baseUrl, '/') . '/';
        $hostPort = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $rootPath = rtrim($parts['path'] ?? '/', '/') . '/';
        $scope = $opts['scope'] ?? ($this->site ? 'site' : 'system');
        $api = $scope === 'system' ? 'system/api/' : 'x/api/';
        $siteToken = (string) ($opts['siteToken'] ?? '');
        $fileUrl = function ($p, $path) use ($root, $api) {
            return strpos((string) $path, 'frontend/dist/') === 0
                ? $root . $api . substr($this->assetUrl($p, $path), strlen('x/api/'))
                : $path;
        };
        $registryFiles = function ($p, $name) {
            $d = "{$p->dir}/registries/$name";
            return is_dir($d) ? array_map(function ($f) use ($d) {
                return self::readAny("$d/$f");
            }, self::listDir($d, '/\.(ya?ml|json)$/')) : [];
        };
        $active = $this->activePlugins();
        $autoloader = [];
        $admin = [];
        // what the blocks that are on tell learner progress (spec/07 Element roles), by tag
        $xapi = [];
        include_once __DIR__ . '/HAXCMSPluginXapi.php';
        foreach ($active as $x) {
            foreach ($this->elements($x) as $e) {
                if (($e['role'] ?? '') === 'block') {
                    $entry = ['import' => $fileUrl($x, $e['path'])];
                    if (!empty($e['haxProperties'])) {
                        $entry['haxProperties'] = self::readAny("{$x->dir}/{$e['haxProperties']}");
                    }
                    $autoloader[$e['tag']] = $entry;
                    $tracked = $scope === 'site' ? HAXCMSPluginXapi::entry($e) : null;
                    if ($tracked !== null && !isset($xapi[$e['tag']])) {
                        $xapi[$e['tag']] = $tracked;
                    }
                } elseif (($e['role'] ?? '') === 'admin') {
                    $admin[] = ['plugin' => $x->id, 'tag' => $e['tag'], 'import' => $fileUrl($x, $e['path'])]
                        // the plugin's own screen is loaded when it is opened, not with the others (spec/07 7.1a)
                        + (($x->admin['screen']['element'] ?? null) === $e['tag'] ? ['screen' => true] : []);
                }
            }
        }
        $registry = [];
        foreach ($this->plugins as $x) {
            if ($x->status === 'refused') {
                continue;
            }
            foreach ($this->elements($x) as $e) {
                // relative to the registry's own address (.../plugins/elements.json), like a static copy's registry
                $registry[$e['tag']] = strpos((string) $e['path'], 'frontend/dist/') === 0
                    ? './' . substr($this->assetUrl($x, $e['path']), strlen('x/api/v1/plugins/'))
                    : $e['path'];
            }
        }
        ksort($registry, SORT_STRING);
        $apps = [];
        $stax = [];
        foreach ($active as $x) {
            foreach ($registryFiles($x, 'appstore') as $frag) {
                foreach ($frag['apps'] ?? [] as $app) {
                    $c = $app['connection'] ?? [];
                    $own = "/v1/plugins/{$x->id}";
                    // an app pointing at the plugin's own routes is rewritten to this site's API, like core's Local files
                    if (isset($c['url']) && is_string($c['url']) && ($c['url'] === $own || strpos($c['url'], "$own/") === 0)) {
                        $headers = $c['headers'] ?? [];
                        if ($siteToken !== '') {
                            $headers['X-HAXCMS-Site-Token'] = $siteToken;
                        }
                        $c['protocol'] = $parts['scheme'];
                        $c['url'] = $hostPort . $rootPath . 'x/api' . $c['url'];
                        $c['headers'] = $headers;
                        $app['connection'] = $c;
                    }
                    $apps[] = $app;
                }
                foreach ($frag['stax'] ?? [] as $one) {
                    $stax[] = $one;
                }
            }
        }
        $merlin = [];
        foreach ($active as $x) {
            foreach ($registryFiles($x, 'merlin') as $d) {
                $out = ['plugin' => $x->id, 'option' => $d['option'] ?? null];
                if (!empty($d['program'])) {
                    $program = $d['program'];
                    if (($program['kind'] ?? '') === 'module') {
                        $program['module'] = $fileUrl($x, $program['module']);
                    }
                    $out['program'] = $program;
                }
                $merlin[] = $out;
            }
        }
        // WebMCP tools work on the site in the tab; one that breaks a rule, or whose name is taken, is left out (7.3)
        $webmcp = [];
        if ($scope === 'site') {
            include_once __DIR__ . '/HAXCMSPluginWebMCP.php';
            foreach ($active as $x) {
                $files = $registryFiles($x, 'webmcp');
                if (!count($files) || empty($x->manifest['openapi'])) {
                    continue;
                }
                $doc = self::readAny("{$x->dir}/{$x->manifest['openapi']}");
                foreach ($files as $d) {
                    $tool = HAXCMSPluginWebMCP::tool($x->id, $d, $doc);
                    if ($tool !== null && !isset($webmcp[$tool['name']])) {
                        $webmcp[$tool['name']] = $tool;
                    }
                }
            }
        }
        ksort($xapi, SORT_STRING);
        return ['autoloader' => $autoloader, 'registry' => $registry, 'apps' => $apps, 'stax' => $stax, 'merlin' => $merlin, 'admin' => $admin, 'webmcp' => array_values($webmcp), 'xapi' => $xapi];
    }

    // ---- rebuild (spec/07 managed files) ----
    public function rebuild($reason = 'save')
    {
        $this->requireSite('rebuild');
        $before = $this->fire('rebuild.before', ['scope' => 'site', 'siteId' => $this->site['id'], 'reason' => $reason, 'fragments' => []]);
        if (!empty($before['veto'])) {
            return ['status' => $before['veto']['status'] ?: 409, 'body' => ['error' => $before['veto']['message']]];
        }
        $this->fragments = array_values(array_unique($before['subject']['fragments'] ?? []));
        $lines = [];
        foreach ($this->records['page'] ?? [] as $pg) {
            if ($this->isListed($pg)) {
                $lines[] = "- [{$pg['title']}](" . (($pg['slug'] ?? '') !== '' ? $pg['slug'] : $pg['id']) . ')';
            }
        }
        $llms = implode("\n", $lines);
        $blocks = [];
        $registry = [];
        foreach ($this->plugins as $x) {
            foreach ($this->elements($x) as $e) {
                if ($x->status === 'active' && ($e['role'] ?? null) === 'block') {
                    $blocks[] = $e['tag'];
                }
                if ($x->status !== 'refused') {
                    $registry[$e['tag']] = strpos($e['path'], 'frontend/dist/') === 0 ? $this->assetUrl($x, $e['path']) : $e['path'];
                }
            }
        }
        sort($blocks, SORT_STRING);
        ksort($registry, SORT_STRING);
        $this->afterRebuild($registry);
        $this->fire('rebuild.after', ['scope' => 'site', 'siteId' => $this->site['id'], 'reason' => $reason, 'files' => ['llms.txt', 'wc-registry.json', 'appstore.json']]);
        $resources = [];
        foreach ($this->activePlugins() as $x) {
            foreach ($x->manifest['managedFiles'] ?? [] as $e) {
                if (is_array($e) && !empty($e['title']) && isset($this->managed[$e['path']])) {
                    $resources[] = "- [{$e['title']}]({$e['path']})";
                }
            }
        }
        if ($resources) {
            $llms .= "\n\n## Resources\n" . implode("\n", $resources);
        }
        $apps = [];
        foreach ($this->activePlugins() as $x) {
            $d = "{$x->dir}/registries/appstore";
            if (is_dir($d)) {
                foreach (self::listDir($d, '/\.json$/') as $f) {
                    foreach (self::readAny("$d/$f")['apps'] ?? [] as $a) {
                        if (!empty($a['details']['title'])) {
                            $apps[] = $a['details']['title'];
                        }
                    }
                }
            }
        }
        return ['status' => 200, 'body' => ['fragments' => $this->fragments, 'llms' => $llms, 'blocks' => $blocks, 'registry' => $registry, 'apps' => $apps]];
    }
    /** A host writes the merged element registry where its sites read it. */
    protected function afterRebuild(array $registry)
    {
    }

    // ---- core entities ----
    /**
     * What is wrong with a region record, or null (spec/13, region records): the same rules core's region storage
     * (JosIndexStorage, entities.yaml) keeps. Mirrors the reference engine's regionRecordProblem.
     */
    public static function regionRecordProblem($record)
    {
        if (!is_array($record) || ($record && array_is_list($record))) {
            return 'a record is an object';
        }
        $id = $record['id'] ?? '';
        if (!is_scalar($id) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,127}$/', (string) $id)) {
            return 'the id is 1 to 128 letters, digits, dashes or underscores';
        }
        foreach (array_keys($record) as $k) {
            if (!in_array($k, ['id', 'title', 'order', 'metadata', 'content'], true)) {
                return "\"$k\" is not a field of a region";
            }
        }
        $title = is_string($record['title'] ?? null) ? mb_strlen($record['title']) : 0;
        if ($title < 1 || $title > 200) {
            return 'title is text of 1 to 200 characters';
        }
        if (array_key_exists('order', $record) && !(is_int($record['order']) && $record['order'] >= 0)) {
            return 'order is a whole number from 0';
        }
        $m = $record['metadata'] ?? null;
        if (!is_array($m) || ($m && array_is_list($m))) {
            return 'metadata names the region';
        }
        $name = is_string($m['region'] ?? null) ? mb_strlen($m['region']) : 0;
        if ($name < 1 || $name > 64) {
            return 'metadata.region is a region name of 1 to 64 characters';
        }
        if (!in_array($m['visibility'] ?? null, ['everywhere', 'page', 'pageAndChildren'], true)) {
            return 'metadata.visibility is one of everywhere, page, pageAndChildren';
        }
        if ($m['visibility'] !== 'everywhere' && !is_string($m['page'] ?? null)) {
            return 'metadata.page names the page it shows on';
        }
        if (array_key_exists('content', $record) && !is_string($record['content'])) {
            return 'content is text';
        }
        return null;
    }
    public function requireCap($p, $type, $action)
    {
        // regions and templates are the site's own config (spec/13, region records), under the site capabilities
        if ($type === 'template' && $action !== 'read') {
            throw new RuntimeException('template records are read only');
        }
        $area = ['site' => 'site', 'region' => 'site', 'template' => 'site', 'page' => 'items', 'file' => 'files', 'config' => 'settings'][$type] ?? null;
        if (!$area) {
            return;
        }
        if ($type !== 'config') {
            $this->requireSite("$type records");
        }
        $caps = $p->manifest['capabilities'] ?? [];
        if (!in_array("$area:$action", $caps, true) && !($action === 'read' && in_array("$area:write", $caps, true))) {
            throw new RuntimeException("{$p->id} needs the $area:$action capability to $action $type records");
        }
    }
    // pages and site.json are files in a HAXcms site
    protected function writeToDisk($type, $record)
    {
        if ($this->site === null) {
            return;
        }
        if ($type === 'page') {
            $d = $this->site['path'] . '/pages/' . $record['id'];
            if (!is_dir($d)) {
                @mkdir($d, 0775, true);
            }
            @file_put_contents("$d/index.html", (string) ($record['content'] ?? $record['title'] ?? ''));
        }
        if ($type === 'site') {
            @file_put_contents($this->site['path'] . '/site.json', json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
    }
    public function bump($type, $id)
    {
        $this->revs["$type:$id"] = ($this->revs["$type:$id"] ?? 0) + 1;
    }
    public function rev($type, $id)
    {
        return $this->revs["$type:$id"] ?? 0;
    }
    public function saveEntity($type, $record)
    {
        $put = $this->putEntity($type, $record);
        if (isset($put['refused'])) {
            return $put['refused'];
        }
        // a plugin's own entity is written to the store it declares, so it outlives this request (spec/04)
        $this->persistPluginEntities($type);
        return $this->announceSaved($type, $put);
    }
    /**
     * ctx->entities->saveMany (spec/13): each record is checked, vetoed and announced on its own, as saveEntity does,
     * but the store that holds them is written once: after every before hook and before the first after hook, so an
     * after hook still means the record is stored. A record that throws ends the list; the ones before it are kept.
     * @param callable|null $refuse  given a record, the answer that refuses it, or null
     * @param callable|null $onPut   told of each record taken
     */
    public function saveEntities($type, array $records, ?callable $refuse = null, ?callable $onPut = null)
    {
        $steps = [];
        $failed = null;
        $taken = false;
        foreach ($records as $record) {
            try {
                $refused = $refuse ? $refuse($record) : null;
                $step = $refused !== null ? ['refused' => $refused] : $this->putEntity($type, $record);
                if (!isset($step['refused'])) {
                    $taken = true;
                    if ($onPut) {
                        $onPut($record);
                    }
                }
                $steps[] = $step;
            } catch (\Throwable $e) {
                $failed = $e;
                break;
            }
        }
        if ($taken) {
            $this->persistPluginEntities($type);
        }
        $out = [];
        foreach ($steps as $step) {
            $out[] = $step['refused'] ?? $this->announceSaved($type, $step);
        }
        if ($failed) {
            throw $failed;
        }
        return $out;
    }
    /**
     * The first half of a save: the checks, the before hook and the record itself, all but the plugin store it is kept
     * in. Answers ['refused' => ...] when the record was not taken.
     */
    private function putEntity($type, $record)
    {
        if (in_array($type, ['site', 'region', 'template', 'page', 'file'], true)) {
            $this->requireSite("$type records");
        }
        $record = self::json($record);
        if ($type === 'region') {
            $bad = self::regionRecordProblem($record);
            if ($bad !== null) {
                throw new RuntimeException("region record: $bad");
            }
        }
        $id = $type === 'site' ? ($record['id'] ?? $this->site['id']) : ($record['id'] ?? $record['uuid'] ?? null);
        $shipped = $this->shippedVeto($type, $id);
        if ($shipped !== null) {
            return ['refused' => ['record' => null, 'veto' => $shipped, 'warnings' => []]];
        }
        // `shipped` says where a record came from; it is never stored, so a copy of a shipped record is the site's own
        if (isset($record['shipped']) && $this->shippableBy($type) !== null) {
            unset($record['shipped']);
        }
        $previous = $this->records[$type][$id] ?? null;
        $op = $previous !== null ? 'update' : 'create';
        $before = $this->fire("entity.before.$op", array_merge($record, ['id' => $id]), ['entity' => $type, 'previous' => $previous]);
        if (!empty($before['veto'])) {
            return ['refused' => ['record' => $previous, 'veto' => $before['veto'], 'warnings' => $before['warnings']]];
        }
        $subject = $before['subject'];
        $metaWarnings = $this->checkPluginMetadata($type, $subject);
        $this->records[$type][$id] = $subject;
        $this->bump($type, $id);
        $this->writeToDisk($type, $this->records[$type][$id]);
        // the engine names where a record would go; a host with real files (tracesFiles) records each file it writes,
        // and a plugin's own entity is only in its store
        if ($this->tracing() && !$this->tracesFiles && !$this->pluginEntityStore($type)) {
            $this->trace('write', ['entity' => $type, 'id' => (string) $id] + $this->entityPlace($type, $this->records[$type][$id]));
        }
        return ['op' => $op, 'previous' => $previous, 'record' => $this->records[$type][$id], 'warnings' => array_merge($before['warnings'], $metaWarnings)];
    }
    /** The second half: the after hook, once the record is stored. */
    private function announceSaved($type, array $put)
    {
        $after = $this->fire("entity.after.{$put['op']}", $put['record'], ['entity' => $type, 'previous' => $put['previous']]);
        return ['record' => $after['subject'], 'warnings' => $put['warnings']];
    }
    public function deleteEntity($type, $id)
    {
        $shipped = $this->shippedVeto($type, $id);
        if ($shipped !== null) {
            return ['deleted' => false, 'veto' => $shipped];
        }
        $previous = $this->records[$type][$id] ?? null;
        if ($previous === null) {
            return ['deleted' => false];
        }
        $before = $this->fire('entity.before.delete', $previous, ['entity' => $type]);
        if (!empty($before['veto'])) {
            return ['deleted' => false, 'veto' => $before['veto']];
        }
        unset($this->records[$type][$id]);
        $this->bump($type, $id);
        $this->removeFromDisk($type, $id, $previous);
        $this->persistPluginEntities($type);
        if ($this->tracing() && !$this->tracesFiles && !$this->pluginEntityStore($type)) {
            $this->trace('delete', ['entity' => $type, 'id' => (string) $id] + $this->entityPlace($type, $previous));
        }
        $this->fire('entity.after.delete', $previous, ['entity' => $type]);
        return ['deleted' => true];
    }
    protected function removeFromDisk($type, $id, $previous)
    {
    }

    // ---- plugin entity storage (spec/04): a plugin entity with `store:` lives in that data store of its plugin ----
    /**
     * The plugin and store that hold an entity type's records: the type's own `store`, else the nearest parent's that
     * names one; null for core types and plugin types without a store.
     */
    public function pluginEntityStore($type)
    {
        foreach (array_reverse($this->lineage($type)) as $t) {
            foreach ($this->plugins as $p) {
                $def = $p->entities[$t] ?? null;
                if (is_array($def) && !empty($def['store']) && isset($p->stores[$def['store']])) {
                    return ['p' => $p, 'store' => $def['store']];
                }
            }
        }
        return null;
    }
    /** Every entity type kept in one plugin store, sorted. */
    public function typesInStore($p, $store)
    {
        $out = [];
        foreach ($this->plugins as $x) {
            foreach (array_keys($x->entities ?: []) as $t) {
                $held = $this->pluginEntityStore($t);
                if ($held && $held['p'] === $p && $held['store'] === $store) {
                    $out[$t] = true;
                }
            }
        }
        $out = array_keys($out);
        sort($out, SORT_STRING);
        return $out;
    }
    /**
     * Writes the records of every type held in the same store as `type`: one document, entity type -> primary key ->
     * record, written whole like any store (atomic, spec/04 4.2).
     */
    public function persistPluginEntities($type)
    {
        $held = $this->pluginEntityStore($type);
        if (!$held) {
            return;
        }
        if (in_array($held['p']->stores[$held['store']]['scope'], self::SITE_SCOPES, true) && !$this->site) {
            return;
        }
        $doc = [];
        foreach ($this->typesInStore($held['p'], $held['store']) as $t) {
            $records = $this->records[$t] ?? [];
            if ($records) {
                $ids = array_map('strval', array_keys($records));
                sort($ids, SORT_STRING);
                $out = new stdClass();
                foreach ($ids as $k) {
                    $out->$k = $records[$k];
                }
                $doc[$t] = $out;
            }
        }
        $this->writeStore($held['p'], $held['store'], $doc ? $doc : new stdClass());
    }
    /**
     * Reads plugin entity records back from their stores, for every active plugin. `replace` drops what is held in
     * memory first (a reload reads what was stored); otherwise records seeded for a case are kept.
     */
    public function hydratePluginEntities($replace = false)
    {
        $done = [];
        foreach ($this->plugins as $p) {
            if ($p->status !== 'active') {
                continue;
            }
            foreach (array_keys($p->entities ?: []) as $t) {
                $held = $this->pluginEntityStore($t);
                if (!$held || $held['p'] !== $p) {
                    continue;
                }
                $key = $p->id . ':' . $held['store'];
                if (isset($done[$key])) {
                    continue;
                }
                $done[$key] = true;
                if (in_array($p->stores[$held['store']]['scope'], self::SITE_SCOPES, true) && !$this->site) {
                    continue;
                }
                $types = $this->typesInStore($p, $held['store']);
                if ($replace) {
                    foreach ($types as $x) {
                        $this->records[$x] = [];
                    }
                }
                $doc = self::json($this->readStore($p, $held['store']));
                if (!is_array($doc) || ($doc && array_is_list($doc))) {
                    continue;
                }
                foreach ($types as $x) {
                    $records = $doc[$x] ?? null;
                    if (!is_array($records) || ($records && array_is_list($records))) {
                        continue;
                    }
                    if (!isset($this->records[$x])) {
                        $this->records[$x] = [];
                    }
                    foreach ($records as $id => $r) {
                        if (!array_key_exists($id, $this->records[$x])) {
                            $this->records[$x][$id] = $r;
                        }
                    }
                }
            }
        }
    }

    // ---- personal data (spec/04) ----
    public function personalStores()
    {
        $out = [];
        foreach ($this->plugins as $p) {
            foreach ($p->stores as $s) {
                if (!empty($s['personalData']) && $s['scope'] !== 'package' && ($this->site !== null || !in_array($s['scope'], self::SITE_SCOPES, true))) {
                    $out[] = ['p' => $p, 's' => $s, 'key' => $s['userKey'] ?? 'userId'];
                }
            }
        }
        return $out;
    }
    public function exportUser($userId)
    {
        $before = $this->fire('user.before.export', ['userId' => $userId]);
        if (!empty($before['veto'])) {
            return ['status' => $before['veto']['status'] ?: 409, 'body' => ['error' => $before['veto']['message']]];
        }
        $out = [];
        foreach ($this->personalStores() as $ps) {
            $v = $this->readStore($ps['p'], $ps['s']['id']);
            $rows = is_array($v) ? array_values($v) : [];
            $mine = array_values(array_filter($rows, function ($r) use ($ps, $userId) {
                return is_array($r) && ($r[$ps['key']] ?? null) === $userId;
            }));
            if ($mine) {
                $out["{$ps['p']->id}.{$ps['s']['id']}"] = $mine;
            }
        }
        foreach ($this->callContract('privacy.export', 'export', ['userId' => $userId]) as $r) {
            if ($r['result'] !== null) {
                $out[$r['plugin']] = $r['result'];
            }
        }
        $this->fire('user.after.export', ['userId' => $userId, 'stores' => array_keys($out)]);
        return ['status' => 200, 'body' => $out];
    }
    public function eraseUser($userId)
    {
        return $this->transaction(function () use ($userId) {
            return $this->eraseUserNow($userId);
        }, ['bulk' => false, 'origin' => 'privacy']);
    }
    private function eraseUserNow($userId)
    {
        $before = $this->fire('user.before.erase', ['userId' => $userId]);
        if (!empty($before['veto'])) {
            return ['status' => $before['veto']['status'] ?: 409, 'body' => ['error' => $before['veto']['message']]];
        }
        $removed = 0;
        $by = [];
        foreach ($this->personalStores() as $ps) {
            $v = $this->readStore($ps['p'], $ps['s']['id']);
            $n = 0;
            if (is_array($v)) {
                $keep = array_filter($v, function ($r) use ($ps, $userId) {
                    return !(is_array($r) && ($r[$ps['key']] ?? null) === $userId);
                });
                $n = count($v) - count($keep);
                if ($n) {
                    $this->writeStore($ps['p'], $ps['s']['id'], array_is_list($v) ? array_values($keep) : $keep);
                }
            }
            if ($n) {
                $by["{$ps['p']->id}.{$ps['s']['id']}"] = $n;
            }
            $removed += $n;
        }
        foreach ($this->callContract('privacy.delete', 'delete', ['userId' => $userId]) as $r) {
            $n = $r['result']['removed'] ?? 0;
            if ($n) {
                $by[$r['plugin']] = $n;
            }
            $removed += $n;
        }
        $this->fire('user.after.erase', ['userId' => $userId, 'removed' => $by]);
        return ['status' => 200, 'body' => ['removed' => $removed]];
    }

    // ---- upgrade steps (spec/13): every step newer than the installed version, in order ----
    public function upgrade($id, $fromVersion)
    {
        $p = $this->get($id);
        $versions = [];
        foreach ($p->instance ? get_class_methods($p->instance) : [] as $m) {
            if (strpos($m, 'upgrade_') === 0) {
                $versions[] = str_replace('_', '.', substr($m, 8));
            }
        }
        $versions = array_values(array_filter($versions, function ($v) use ($fromVersion, $p) {
            return self::cmpVersion($v, $fromVersion) > 0 && self::cmpVersion($v, $p->manifest['version']) <= 0;
        }));
        usort($versions, [self::class, 'cmpVersion']);
        $subject = ['id' => $id, 'version' => $p->manifest['version'], 'scope' => 'system'];
        try {
            $this->transaction(function ($tx) use ($p, $id, $versions, $subject, $fromVersion) {
                $b = $this->fire('plugin.before.upgrade', $subject, ['previous' => $fromVersion, 'strict' => true, 'transaction' => $tx]);
                if (!empty($b['veto'])) {
                    throw new RuntimeException($b['veto']['message']);
                }
                foreach ($versions as $v) {
                    $ctx = $this->makeCtx($p, ['transaction' => $tx, 'previous' => $fromVersion]);
                    $r = $this->invoke($p, 'upgrade', 'upgrade_' . str_replace('.', '_', $v), $ctx);
                    $this->log[] = ['level' => 'info', 'plugin' => $id, 'message' => "upgrade step $v ran"];
                    if (!empty($r['missing'])) {
                        throw new RuntimeException("upgrade step $v missing");
                    }
                }
                $this->fire('plugin.after.upgrade', $subject, ['previous' => $fromVersion, 'transaction' => $tx]);
            }, ['bulk' => true, 'origin' => 'upgrade']);
            return ['status' => 200, 'body' => ['id' => $id, 'ran' => $versions]];
        } catch (\Throwable $e) {
            $p->status = 'failed';
            $p->reason = 'upgrade failed: ' . $e->getMessage();
            $this->log[] = ['level' => 'error', 'plugin' => $id, 'message' => $p->reason];
            return ['status' => 409, 'body' => ['error' => $e->getMessage(), 'status' => 'failed']];
        }
    }

    // ---- transactions (spec/06): nested ones join the outer one ----
    /** A copy of everything an atomic transaction may put back. A host adds its own storage. */
    protected function snapshot()
    {
        return ['records' => $this->records, 'memory' => $this->memory, 'revs' => $this->revs, 'managed' => $this->managed, 'files' => []];
    }
    protected function restore(array $snap)
    {
        $this->records = $snap['records'];
        $this->memory = $snap['memory'];
        $this->revs = $snap['revs'];
        $this->managed = $snap['managed'];
        foreach ($snap['files'] as $full => $before) {
            if ($before === null) {
                @unlink($full);
            } else {
                if (!is_dir(dirname($full))) {
                    mkdir(dirname($full), 0775, true);
                }
                file_put_contents($full, $before);
            }
        }
    }
    // ---- traces (spec/06, Traces) ----
    // A trace is recorded only while an active core or system plugin subscribes to transaction.after.end with
    // trace: true; with none, nothing below does any work. Events never hold bodies, header values, tokens, secret
    // settings, content, user names or absolute paths: only kinds, hook names, plugin ids, entity types and ids,
    // scopes, paths relative to their scope's root, lock steps and statuses. Mirrors the reference engine.
    public function traceWanted()
    {
        // traceAll: record every transaction and keep each as a spec/06 export line (spec/06, Comparing engines in CI)
        if ($this->traceAll) {
            return true;
        }
        foreach ($this->plugins as $p) {
            if ($p->status !== 'active' || $p->tier === 'site') {
                continue;
            }
            foreach ($p->manifest['hooks'] ?? [] as $h) {
                // traceSetting: the subscription asks only while that boolean setting of its plugin is on (the log
                // plugin's traces setting), so with it off core keeps no recorder
                if (is_array($h) && ($h['name'] ?? null) === 'transaction.after.end' && ($h['trace'] ?? null) === true
                    && (empty($h['traceSetting']) || (is_array($p->settings) && ($p->settings[$h['traceSetting']] ?? null) === true))) {
                    return true;
                }
            }
        }
        return false;
    }
    /** Whether the open transaction records a trace. */
    public function tracing()
    {
        return $this->currentTx !== null && is_array($this->currentTx->trace);
    }
    public function trace($kind, array $fields = [])
    {
        if (!$this->tracing()) {
            return;
        }
        $tx = $this->currentTx;
        $ev = ['seq' => count($tx->trace), 'ms' => max(0, (int) round((microtime(true) - $tx->traceStart) * 1000)), 'kind' => $kind];
        foreach ($fields as $k => $v) {
            if ($v !== null) {
                $ev[$k] = $v;
            }
        }
        $tx->trace[] = $ev;
    }
    /** Before a write to a site-bound store: the scope the storage resolver gave it. */
    public function traceResolve($p, $id)
    {
        $s = $p->stores[$id] ?? null;
        if ($s && in_array($s['scope'], self::SITE_SCOPES, true) && $this->tracing()) {
            $this->trace('resolve', ['scope' => $this->storePlace($p, $id)['scope']]);
        }
    }
    /** Where a store lives, relative to its scope's root (spec/04): the scope and path a trace names. */
    public function storePlace($p, $id)
    {
        $s = $p->stores[$id] ?? ['scope' => 'system', 'file' => "$id.json"];
        $file = !empty($s['file']) ? $s['file'] : "$id.json";
        switch ($s['scope']) {
            case 'site':
                return ['scope' => 'site', 'path' => "_config/data/{$p->id}/$file"];
            case 'manifest':
                return ['scope' => 'site', 'path' => 'site.json'];
            case 'package':
                return ['scope' => 'package', 'path' => "data/$file"];
            case 'system':
                return ['scope' => 'system', 'path' => "systemData/{$p->id}/$file"];
        }
        return ['scope' => $s['scope'], 'path' => "{$p->id}/$file"];
    }
    /** Where a core record lives, relative to the site folder; a host with real files answers its own. */
    public function entityPlace($type, $record)
    {
        $id = is_array($record) ? ($record['id'] ?? null) : null;
        if ($type === 'page') {
            return ['scope' => 'site', 'path' => is_array($record) && is_string($record['location'] ?? null) && $record['location'] !== '' ? $record['location'] : "pages/$id/index.html"];
        }
        if ($type === 'site') {
            return ['scope' => 'site', 'path' => 'site.json'];
        }
        if ($type === 'file') {
            return ['scope' => 'site', 'path' => 'files/' . (is_array($record) ? ($record['name'] ?? $id) : $id)];
        }
        if ($type === 'region') {
            return ['scope' => 'site', 'path' => '_config/entities/regions.json'];
        }
        return ['scope' => $this->site ? 'siteData' : 'system', 'path' => "entities/$type/$id.json"];
    }
    /** @var array<string, array> schema/trace-callers.json by spec folder, read the first time a trace needs it */
    private static $traceCallersCache = [];
    /** @var bool record every transaction's trace, whether or not a plugin subscribes (a test runner's --traces) */
    public $traceAll = false;
    /** @var array the traces kept while traceAll is on, as spec/06 export lines */
    public $exportedTraces = [];

    private function traceCallers()
    {
        if (!isset(self::$traceCallersCache[$this->specDir])) {
            self::$traceCallersCache[$this->specDir] = json_decode((string) @file_get_contents("{$this->specDir}/schema/trace-callers.json"), true) ?: [];
        }
        return self::$traceCallersCache[$this->specDir];
    }

    /**
     * Who the request said drove it (X-HAX-Actor): one of the actors in schema/trace-callers.json (any case), or null.
     * A claim recorded on a trace, never a credential. Mirrors MemoryBackend.declaredActor in the reference engine.
     */
    public function declaredActor($value)
    {
        if (is_array($value)) {
            $value = $value[0] ?? null;
        }
        if ($value === null || $value === '' || !is_scalar($value)) {
            return null;
        }
        $raw = strtolower(trim((string) $value));
        $actors = $this->traceCallers()['actors'] ?? ['agent', 'human'];
        return is_array($actors) && in_array($raw, $actors, true) ? $raw : null;
    }

    /** One finished transaction as a spec/06 export line, kept while traceAll is on; $events stop at the response. */
    private function exportTrace($tx, $events)
    {
        if (!$this->traceAll || !is_array($events)) {
            return;
        }
        $info = is_array($tx->traceInfo) ? $tx->traceInfo : [];
        $line = ['format' => 1, 'trace' => $tx['id'], 'origin' => $tx['origin'], 'site' => $this->site && isset($this->site['id']) ? (string) $this->site['id'] : null];
        foreach (['haxcms', 'caller', 'actor'] as $k) {
            if (isset($info[$k])) {
                $line[$k] = $info[$k];
            }
        }
        $line['events'] = $events;
        $this->exportedTraces[] = $line;
    }

    /**
     * Where a trace came from (spec/06, Traces): the client a request names in X-HAX-Client, as one of the names in
     * schema/trace-callers.json and a version matching its pattern; anything else is "unknown", and null when nothing
     * was sent. The raw value is never kept, and it is a claim, not a credential: nothing a request may do or gets
     * back depends on it. Mirrors MemoryBackend.declaredCaller in the spec's reference engine.
     */
    public function declaredCaller($value)
    {
        if (is_array($value)) {
            $value = $value[0] ?? null;
        }
        if ($value === null || $value === '' || !is_scalar($value)) {
            return null;
        }
        $raw = (string) $value;
        $c = $this->traceCallers();
        $unknown = ['name' => 'unknown', 'declared' => true];
        $max = (int) ($c['maxLength'] ?? 64);
        // D: $ is the end of the string, as in JavaScript, never before a trailing newline
        if (strlen($raw) > $max || !preg_match('~^([a-z][a-z0-9-]{0,40})/(.+)$~D', $raw, $m)) {
            return $unknown;
        }
        $pattern = (string) ($c['versionPattern'] ?? '');
        if (!is_array($c['callers'] ?? null) || !array_key_exists($m[1], $c['callers']) || $pattern === '' || !preg_match('~' . $pattern . '~D', $m[2])) {
            return $unknown;
        }
        return ['name' => $m[1], 'version' => $m[2], 'declared' => true];
    }

    /** The X-HAX-Client value of a request's headers (or another header's), whatever their case; null when there is none. */
    public static function callerHeader($headers, $name = 'x-hax-client')
    {
        if (!is_array($headers)) {
            return null;
        }
        foreach ($headers as $k => $v) {
            if (strtolower((string) $k) === $name) {
                return $v;
            }
        }
        return null;
    }
    /** The X-HAX-Actor value of a request's headers, whatever their case; null when there is none. */
    public static function actorHeader($headers)
    {
        return self::callerHeader($headers, 'x-hax-actor');
    }

    /** The trace's last events and the delivery: the lock's release, the response, then transaction.after.end. */
    private function finishTrace($tx, $status)
    {
        if ($tx->lock !== null) {
            $this->trace('lock', ['lock' => 'released', 'scope' => 'site']);
        }
        $this->trace('response', ['op' => $tx->op, 'status' => $status]);
    }

    /**
     * Opens a transaction (or joins the open one: returns null then). Pair with endTransaction(). transaction() is
     * the usual way; the split form exists for callers that cannot wrap the work in a closure (test adapters).
     */
    public function beginTransaction(array $o = [])
    {
        $atomic = !empty($o['atomic']);
        if ($this->currentTx) {
            if ($atomic && empty($this->currentTx['atomic'])) {
                throw new RuntimeException("an atomic transaction cannot join the open non-atomic one ({$this->currentTx['origin']})");
            }
            return null;
        }
        $tx = new HAXCMSPluginTransaction(['id' => 't' . count($this->log) . '-' . (int) (microtime(true) * 1000), 'origin' => $o['origin'] ?? 'harness', 'bulk' => array_key_exists('bulk', $o) ? (bool) $o['bulk'] : true, 'atomic' => $atomic, 'operations' => [], 'marks' => []]);
        $tx->snap = $atomic ? $this->snapshot() : null;
        // the trace is not part of the transaction plugins see: only a trace subscriber is handed it
        if ($this->traceWanted()) {
            $tx->trace = [];
            $tx->traceStart = microtime(true);
            // where the trace came from: the backend that recorded it, which it knows about itself, and the client
            // the request declared, if any (spec/06, Traces)
            $declared = $this->declaredCaller($o['caller'] ?? null);
            $who = $this->declaredActor($o['actor'] ?? null);
            $tx->traceInfo = ['format' => 1, 'haxcms' => $this->haxcms] + ($declared !== null ? ['caller' => $declared] : []) + ($who !== null ? ['actor' => $who] : []);
            // core's write chokepoints report to the engine whose transaction is open (HAXCMSPluginTrace)
            HAXCMSPluginTrace::$engine = $this;
        }
        $origin = (string) ($o['origin'] ?? 'harness');
        // the operation a trace names: a plugin operation's id, or the core operation a backend names (op)
        $tx->op = !empty($o['op']) ? (string) $o['op'] : (strpos($origin, 'operation:') === 0 ? substr($origin, strlen('operation:')) : null);
        $tx->lock = isset($o['lock']) && is_array($o['lock']) ? $o['lock'] : null;
        $tx->statusOf = isset($o['statusOf']) && is_callable($o['statusOf']) ? $o['statusOf'] : null;
        $this->currentTx = $tx;
        $this->trace('request', ['op' => $tx->op]);
        if ($tx->lock !== null) {
            $this->trace('lock', ['lock' => 'acquired', 'scope' => 'site', 'waitedMs' => (int) ($tx->lock['waitedMs'] ?? 0)]);
        }
        try {
            $this->fire('transaction.before.start', $tx->toArray(), ['transaction' => $tx]);
            $this->fire('transaction.after.start', $tx->toArray(), ['transaction' => $tx]);
        } catch (\Throwable $e) {
            $this->currentTx = null;
            throw $e;
        }
        return $tx;
    }
    /**
     * Ends the transaction begun by beginTransaction(). $failure ['message', 'status'] (or a returned veto) rolls an
     * atomic one back and throws HAXCMSPluginRolledBack.
     */
    public function endTransaction($tx, $failure = null, $result = null)
    {
        if ($tx === null) {
            return;
        }
        try {
            if ($failure !== null) {
                if ($tx->snap !== null) {
                    $this->rollBack($tx, $failure['message'], $failure['status'] ?? 500);
                }
                return;
            }
            $end = $this->fire('transaction.before.end', $tx->toArray(), ['transaction' => $tx]);
            if ($tx->snap !== null && !empty($end['veto'])) {
                $this->rollBack($tx, $end['veto']['message'], $end['veto']['status'] ?: 409);
            }
            $tx['ok'] = empty($end['veto']);
            // statusOf: a backend whose operation answers the request inside the transaction names the status it sent
            $sent = $tx->statusOf ? (int) call_user_func($tx->statusOf, $result) : 0;
            foreach (empty($end['veto']) ? $tx->mail : [] as $one) {
                $this->deliverMail($one);
            }
            $this->finishTrace($tx, $sent ?: (!empty($end['veto']) ? (($end['veto']['status'] ?? 0) ?: 409) : 200));
            $traced = $tx->trace;
            $this->fire('transaction.after.end', $tx->toArray(), ['transaction' => $tx, 'trace' => $tx->trace, 'traceInfo' => $tx->traceInfo]);
            $this->exportTrace($tx, $traced);
        } finally {
            $this->currentTx = null;
        }
    }
    private function rollBack($tx, $message, $status)
    {
        $this->restore($tx->snap);
        $tx['ok'] = false;
        $tx['failed'] = ['message' => $message, 'status' => $status];
        $tx['marks'] = [];
        $this->finishTrace($tx, $status);
        $traced = $tx->trace;
        $this->fire('transaction.after.end', $tx->toArray(), ['transaction' => $tx, 'trace' => $tx->trace, 'traceInfo' => $tx->traceInfo]);
        $this->exportTrace($tx, $traced);
        throw new HAXCMSPluginRolledBack($message, $status);
    }
    /**
     * Atomic (opt-in): every record, store and site file the transaction wrote is put back if it fails; the default
     * keeps writes that happened, which is what the outline editor relies on.
     */
    public function transaction(callable $fn, array $o = [])
    {
        if ($this->currentTx) {
            if (!empty($o['atomic']) && empty($this->currentTx['atomic'])) {
                throw new RuntimeException("an atomic transaction cannot join the open non-atomic one ({$this->currentTx['origin']})");
            }
            return $fn($this->currentTx);
        }
        $o += ['bulk' => true, 'origin' => 'harness'];
        $tx = $this->beginTransaction($o);
        try {
            $result = $fn($tx);
        } catch (HAXCMSPluginRolledBack $e) {
            $this->currentTx = null;
            throw $e;
        } catch (\Throwable $e) {
            if ($tx->snap !== null) {
                $this->endTransaction($tx, ['message' => $e->getMessage(), 'status' => 500]);
            }
            $this->currentTx = null;
            throw $e;
        }
        if ($tx->snap !== null && is_array($result) && !empty($result['__veto'])) {
            $this->endTransaction($tx, ['message' => $result['message'], 'status' => $result['status'] ?? 409]);
        }
        $this->endTransaction($tx, null, $result);
        return $result;
    }

    // ---- invoking plugin code ----
    public function invoke($p, $kind, $name, $ctx, array $args = [])
    {
        if (!$p->instance) {
            return ['missing' => true];
        }
        if ($kind === 'hook') {
            $method = self::camelHook($name);
        } elseif ($kind === 'contract') {
            [$c, $op] = explode('#', $name);
            $method = self::contractMethod($c, $op);
        } else {
            $method = $name;
        }
        if (!method_exists($p->instance, $method)) {
            return ['missing' => true];
        }
        return ['value' => $p->instance->$method($ctx, ...$args)];
    }

    // ---- contracts (spec/06, spec/13) ----
    public function callContract($name, $op, $input, $o = [])
    {
        $only = $o['only'] ?? null;
        $results = [];
        $def = $this->coreContracts[$name] ?? [];
        $dispatch = $def['dispatch'] ?? null;
        if (in_array($dispatch, ['chosen', 'picked'], true) && !$only) {
            $ids = array_map(function ($x) {
                return $x['id'];
            }, $this->contractImplementers($name));
            throw new RuntimeException("$name calls one implementer the caller picks; choose one of: " . ($ids ? implode(', ', $ids) : 'none active'));
        }
        if ($dispatch === 'accepts' && !$only) {
            $ext = preg_match('/\.[a-z0-9]+$/', strtolower((string) ($input['name'] ?? '')), $mm) ? $mm[0] : '';
            // core answers its own file types itself (import.file `core`), for an upload and a plugin's call alike
            if (in_array($ext, $def['core'] ?? [], true)) {
                return [['plugin' => 'core', 'result' => $this->coreImportFile($input)]];
            }
            foreach ($this->activePlugins() as $x) {
                if (in_array($ext, self::implEntry($x->manifest, $name)['accepts'] ?? [], true)) {
                    $only = $x->id;
                    break;
                }
            }
            if (!$only) {
                throw new RuntimeException("no active $name implementer accepts " . ($ext ?: 'files without an extension'));
            }
        }
        $wanted = $dispatch === 'provides' && is_array($input['provides'] ?? null) && $input['provides'] ? $input['provides'] : null;
        foreach ($this->activePlugins() as $p) {
            $impl = self::implEntry($p->manifest, $name);
            if (!$impl || ($only && $p->id !== $only) || ($wanted && !array_intersect($impl['provides'] ?? [], $wanted))) {
                continue;
            }
            $ctx = $this->makeCtx($p, ['subject' => $input]);
            if (is_array($input) && is_string($input['url'] ?? null) && trim($input['url']) !== '' && !preg_match('#^[a-z][a-z0-9+.-]*://#i', trim($input['url']))) {
                $input['url'] = 'https://' . trim($input['url']);
            }
            if (is_array($input) && !empty($input['url']) && $this->urlAliases) {
                $u = (string) $input['url'];
                foreach ($this->urlAliases as $a) {
                    $u = preg_replace('/' . str_replace('/', '\/', $a['from']) . '/', $a['to'], $u, 1);
                }
                $input['url'] = $u;
            }
            $h = is_array($input) && !empty($input['url']) ? parse_url((string) $input['url'], PHP_URL_HOST) : null;
            $p->inputHost = is_string($h) ? strtolower($h) : null;
            try {
                $r = $this->invoke($p, 'contract', "$name#$op", $ctx, [$input]);
                if (empty($r['missing'])) {
                    $results[] = ['plugin' => $p->id, 'result' => $r['value'] ?? null];
                }
            } catch (\Throwable $e) {
                $this->log[] = ['level' => 'error', 'plugin' => $p->id, 'message' => "$name.$op: " . $e->getMessage()];
            } finally {
                $p->inputHost = null;
            }
        }
        return $results;
    }
    // entries written since the last flush go to log.sink implementers (never their own entries)
    public function flushLog()
    {
        $start = $this->flushed;
        $this->flushed = count($this->log);
        $sinks = array_filter($this->activePlugins(), function ($x) {
            return self::implEntry($x->manifest, 'log.sink') !== null;
        });
        if (!$sinks) {
            return;
        }
        // when it was handed over, by the engine's clock (real in a backend, fixed in tests), and where it came from:
        // the system, or the site by its UUID; an entry that names either keeps its own (mirrors the reference engine)
        $ms = (int) $this->now();
        $time = gmdate('Y-m-d\TH:i:s', intdiv($ms, 1000)) . sprintf('.%03dZ', $ms % 1000);
        $scope = is_array($this->site) && !empty($this->site['id']) ? 'site:' . $this->site['id'] : 'system';
        foreach (array_slice($this->log, $start, $this->flushed - $start) as $entry) {
            foreach ($sinks as $sink) {
                if (($entry['plugin'] ?? null) === $sink->id) {
                    continue;
                }
                $this->callContract('log.sink', 'write', array_merge(['time' => $time, 'scope' => $scope], $entry), ['only' => $sink->id]);
            }
        }
        $this->flushed = count($this->log);
    }

    // ---- operations (spec/13 section 5) ----
    /**
     * @param string $credentials both (user and site tokens), jwt (a JWT only) or none
     */
    /** $client is who is calling when nobody is signed in: the request's address. */
    // $reauth: the scope of the fresh sign-in check the backend's route layer has just accepted for this caller (it
    // checked the nonce and used it up), or null
    // $visitor: who the deployment's own sign-in says is using the site (id, displayName), or null. It is never read
    // from the request, and it is not a credential: it opens nothing $credentials does not
    public function call($operationId, array $request = [], $credentials = 'both', $client = null, $reauth = null, $visitor = null)
    {
        $p = null;
        foreach ($this->plugins as $x) {
            if (isset($x->ops[$operationId])) {
                $p = $x;
                break;
            }
        }
        if (!$p || $p->status !== 'active') {
            return ['status' => 404, 'body' => ['error' => 'not found']];
        }
        $op = $p->ops[$operationId];
        // Security (SEC-ROUTE): fail closed (spec/05). An operation that declares no requirement, or {} alone, is not
        // open: only x-hax-public opens one. It asks for both credentials, and {} makes an operation optional only
        // next to a real requirement. The validator refuses such a plugin; this holds for one loaded without it.
        $declared = false;
        $optional = false;
        foreach ($op['security'] as $req) {
            if (is_array($req) && count($req) === 0) {
                $optional = true;
            } elseif (is_array($req)) {
                $declared = true;
            }
        }
        $optional = $optional && $declared;
        if (!$op['public'] && !($optional && $credentials === 'none')) {
            $needsJwt = $needsUser = !$declared;
            $needsSite = false;
            foreach ($op['security'] as $req) {
                $needsJwt = $needsJwt || array_key_exists('bearerAuth', (array) $req);
                $needsUser = $needsUser || array_key_exists('userTokenHeader', (array) $req) || array_key_exists('siteTokenHeader', (array) $req);
                $needsSite = $needsSite || array_key_exists('siteTokenHeader', (array) $req);
            }
            if ($needsJwt && $credentials === 'none') {
                return ['status' => 401, 'body' => ['error' => 'unauthorized']];
            }
            if ($needsUser && $credentials !== 'both') {
                return ['status' => 401, 'body' => ['error' => $needsSite ? 'X-HAXCMS-Site-Token header is required for this endpoint' : self::USER_TOKEN_REQUIRED]];
            }
        }
        // Security (SEC-REAUTH): an operation that names a fresh sign-in check (x-hax-reauth, spec/05) runs only when the backend
        // says this caller has just passed it for exactly that scope; before any hook or plugin code
        if (!empty($op['reauth']) && $reauth !== $op['reauth']) {
            return self::reauthRefusal($op['reauth']);
        }
        // Security (SEC-VISITOR): only an operation that asks (x-hax-visitor), of a plugin whose admin was told
        // (visitors:identity), learns who is visiting; one that requires it is refused before any hook or plugin code
        $asks = $op['visitor'] ?? null;
        $who = $asks && in_array('visitors:identity', $p->manifest['capabilities'] ?? [], true) ? $this->visitorOf($visitor, $credentials) : null;
        if ($asks === 'required' && !$who) {
            return ['status' => 401, 'headers' => self::VISITOR_HEADERS, 'body' => ['error' => 'unauthorized', 'code' => 'SIGN_IN_REQUIRED']];
        }
        // anonymous calls are limited per operation and client (spec/05): 60 a minute unless x-hax-rate-limit says otherwise
        if ($credentials === 'none' && ($op['public'] || $optional)) {
            $lim = is_array($op['rateLimit'] ?? null) && (int) ($op['rateLimit']['requests'] ?? 0) > 0 ? $op['rateLimit'] : self::RATE_DEFAULT;
            $win = self::RATE_WINDOWS[$lim['per'] ?? 'minute'] ?? self::RATE_WINDOWS['minute'];
            $retry = $this->countAnonymousCall("$operationId|" . ($client ?: '-'), (int) $lim['requests'], $win);
            if ($retry !== null) {
                return ['status' => 429, 'headers' => ['retry-after' => (string) $retry], 'body' => ['error' => 'too many requests']];
            }
        }
        $req = array_merge(['params' => [], 'query' => [], 'body' => [], 'headers' => [], 'files' => []], $request);
        $before = $this->fire('rest.before.request', array_merge(['method' => strtoupper($op['verb']), 'path' => $op['path'], 'operationId' => $operationId, 'plugin' => $p->id], $req));
        if (!empty($before['veto'])) {
            return ['status' => $before['veto']['status'] ?: 403, 'body' => ['error' => $before['veto']['message']]];
        }
        $req = array_merge($req, (array) $before['subject']);
        if ($op['proxy']) {
            $res = $this->proxy($p, $op, $req);
            $after = $this->fire('rest.after.request', ['status' => $res['status'], 'headers' => [], 'body' => $res['body']]);
            return array_merge($res, (array) $after['subject']);
        }
        $makeOpCtx = function () use ($p, $req, $credentials, $who) {
            $c = $this->makeCtx($p, ['request' => $req]);
            if ($credentials === 'none') {
                $c->user = null;
            }
            $c->visitor = $who;
            return $c;
        };
        $ctx = $op['atomic'] ? null : $makeOpCtx();
        try {
            if ($op['atomic']) {
                $r = $this->transaction(function () use (&$ctx, $makeOpCtx, $p, $operationId, $req) {
                    $ctx = $makeOpCtx();
                    $out = $this->invoke($p, 'operation', $operationId, $ctx, [$req]);
                    return is_array($out['value'] ?? null) && !empty($out['value']['__veto']) ? $out['value'] : $out;
                }, ['bulk' => true, 'atomic' => true, 'origin' => "operation:$operationId", 'caller' => self::callerHeader($req['headers'] ?? null), 'actor' => self::actorHeader($req['headers'] ?? null)]);
            } else {
                $r = $this->invoke($p, 'operation', $operationId, $ctx, [$req]);
            }
            if (!empty($r['missing'])) {
                return ['status' => 501, 'body' => ['error' => "operation $operationId is not implemented in {$this->runtime}"]];
            }
            $v = $r['value'] ?? null;
            // a response envelope has an integer status and only status/headers/body keys (spec/13)
            $envelope = self::isAssoc($v) && is_int($v['status'] ?? null) && !array_diff(array_keys($v), ['status', 'headers', 'body']);
            $res = $envelope ? $v : ['status' => 200, 'body' => $v];
            $after = $this->fire('rest.after.request', ['status' => $res['status'], 'headers' => $res['headers'] ?? [], 'body' => $res['body'] ?? null]);
            $out = array_merge($res, (array) $after['subject'], ['warnings' => $ctx->warnings]);
            if ($asks) {
                // Security (SEC-VISITOR): what depends on who is visiting is kept by nothing in between
                $out['headers'] = array_filter((array) ($out['headers'] ?? []), function ($k) {
                    return strtolower((string) $k) !== 'cache-control';
                }, ARRAY_FILTER_USE_KEY);
                $out['headers'] = array_merge($out['headers'], self::VISITOR_HEADERS);
            }
            return $out;
        } catch (\Throwable $e) {
            $this->log[] = ['level' => 'error', 'plugin' => $p->id, 'message' => $e->getMessage()];
            $rolled = $e instanceof HAXCMSPluginRolledBack;
            if ($rolled && $e->status && $e->status !== 500) {
                return ['status' => $e->status, 'body' => ['error' => $e->getMessage(), 'rolledBack' => true]];
            }
            return ['status' => 500, 'body' => ['error' => 'internal error'] + ($rolled ? ['rolledBack' => true] : [])];
        }
    }

    // ---- hooks (spec/13 section 6) ----
    public function lineage($entity)
    {
        $out = [];
        $e = $entity;
        $guard = 0;
        while ($e && $guard++ < 32) {
            array_unshift($out, $e);
            $e = $this->entityParents[$e] ?? null;
        }
        return $out;
    }
    public function subscribers($name, array $o = [])
    {
        $entity = $o['entity'] ?? null;
        $subject = $o['subject'] ?? null;
        $previous = $o['previous'] ?? null;
        $only = $o['only'] ?? null;
        $includeInactive = !empty($o['includeInactive']);
        $configOf = $o['configOf'] ?? null;
        $out = [];
        $lineage = $entity ? $this->lineage($entity) : [];
        foreach ($this->plugins as $order => $p) {
            if ($only && $p->id !== $only) {
                continue;
            }
            $ownConfig = strpos($name, 'config.') === 0 && $configOf === $p->id && $p->status === 'inactive';
            if (!($p->status === 'active' || $ownConfig || ($includeInactive && ($p->status === 'inactive' || $p->status === 'enabled')))) {
                continue;
            }
            foreach ($p->manifest['hooks'] ?? [] as $sub) {
                // a subscription limited to some scopes runs only in an engine of one of them (spec/06, Scopes)
                if (isset($sub['scopes']) && !in_array($this->scopeName(), (array) $sub['scopes'], true)) {
                    continue;
                }
                $depthMatch = 0;
                $entityOk = function ($list) use ($entity, $lineage, &$depthMatch) {
                    if (!$list || !$entity) {
                        return true;
                    }
                    foreach ($lineage as $i => $t) {
                        if (in_array($t, $list, true)) {
                            $depthMatch = $i;
                            return true;
                        }
                    }
                    $depthMatch = -1;
                    return false;
                };
                $matches = false;
                if ($sub['name'] === $name) {
                    $matches = $entityOk($sub['entities'] ?? null);
                } else {
                    $c = $this->hookContract($sub['name']);
                    if ($c && !empty($c['aliasOf'])) {
                        foreach ($c['aliasOf'] as $a) {
                            if ($a['hook'] !== $name || !$entityOk($a['entities'] ?? null)) {
                                continue;
                            }
                            if (!empty($a['changed'])) {
                                $changed = false;
                                foreach ($a['changed'] as $path) {
                                    if (!self::jsonEq(self::getPath($subject, $path), self::getPath($previous, $path))) {
                                        $changed = true;
                                    }
                                }
                                if (!$changed) {
                                    continue;
                                }
                            }
                            $matches = true;
                            break;
                        }
                    }
                }
                if ($matches && strpos($name, 'config.') === 0) {
                    $scope = $sub['config'] ?? [$p->id];
                    $matches = in_array('*', $scope, true) || in_array($configOf, $scope, true);
                }
                if ($matches) {
                    $out[] = ['p' => $p, 'sub' => $sub, 'order' => $order, 'depth' => $depthMatch];
                }
            }
        }
        $stages = $this->hookContract($name)['stages'] ?? [];
        $stageOf = function ($x) use ($stages) {
            if (!$stages) {
                return 0;
            }
            $i = array_search($x['sub']['stage'] ?? $stages[0], $stages, true);
            return $i === false ? 0 : $i;
        };
        usort($out, function ($a, $b) use ($stageOf) {
            return ($a['depth'] - $b['depth']) ?: ($stageOf($a) - $stageOf($b)) ?: (($b['sub']['priority'] ?? 0) <=> ($a['sub']['priority'] ?? 0)) ?: ($a['order'] - $b['order']);
        });
        return $out;
    }
    public function requiredFieldsFor($entity)
    {
        foreach (array_reverse($this->lineage($entity)) as $t) {
            foreach ($this->plugins as $p) {
                if (!empty($p->entities[$t]['requiredFields'])) {
                    return $p->entities[$t]['requiredFields'];
                }
            }
        }
        return null;
    }

    /**
     * Fires a hook. Returns ['subject', 'veto' => [...]?, 'respond' => html?, 'warnings', 'transaction'].
     *
     * Timeouts: PHP cannot pre-empt a running function, so a subscriber that runs past its limit is not stopped;
     * when it returns, its result is discarded and the time-out is logged exactly as the reference engine logs it.
     * A subscriber that never returns is bounded by max_execution_time.
     */
    public function fire($name, $subject, array $o = [])
    {
        $current = $subject;
        $warnings = [];
        $setBy = [];
        // a trace event for this hook: which plugins ran and how it ended (spec/06, Traces); transaction.after.end
        // is the delivery, not part of the trace
        $traced = $name !== 'transaction.after.end' && $this->tracing();
        $ran = [];
        $traceEnd = function ($vetoed, array $ran, array $warnings, $current) use (&$traced, $name, $o) {
            if (!$traced) {
                return;
            }
            $traced = false;
            $entityId = !empty($o['entity']) && is_array($current) && isset($current['id']) ? (string) $current['id'] : null;
            $result = $vetoed ? 'veto' : ($warnings ? 'warn' : 'ok');
            $this->trace('hook', ['hook' => $name, 'result' => $result, 'plugins' => $ran, 'entity' => $o['entity'] ?? null, 'id' => $entityId]);
        };
        // only a core or system subscriber that asked for it is handed the trace
        $fullTrace = $name === 'transaction.after.end' && isset($o['trace']) && is_array($o['trace']) ? $o['trace'] : null;
        $traceInfo = $fullTrace !== null && isset($o['traceInfo']) && is_array($o['traceInfo']) ? $o['traceInfo'] : null;
        $phase = $this->hookContract($name)['phase'] ?? (strpos($name, '.after') !== false ? 'after' : 'before');
        foreach ($this->subscribers($name, $o + ['subject' => $subject]) as $s) {
            $p = $s['p'];
            $sub = $s['sub'];
            // no re-entry (spec/06): a subscriber already running this hook further up the stack is skipped
            $key = $p->id . "\0" . $sub['name'];
            if (isset($this->running[$key])) {
                $this->log[] = ['level' => 'info', 'plugin' => $p->id, 'message' => "{$sub['name']}: not re-entered while it is already running"];
                continue;
            }
            $this->running[$key] = true;
            $handed = $current;
            // a subscriber with a traceSetting gets the trace only while that setting is on, whatever else asked for one
            if ($fullTrace !== null && ($sub['trace'] ?? null) === true && $p->tier !== 'site' && is_array($handed)
                && (empty($sub['traceSetting']) || (is_array($p->settings) && ($p->settings[$sub['traceSetting']] ?? null) === true))) {
                $handed['trace'] = $fullTrace;
                if ($traceInfo !== null) {
                    $handed['traceInfo'] = $traceInfo;
                }
            }
            $ctx = $this->makeCtx($p, ['subject' => $handed, 'previous' => $o['previous'] ?? null, 'transaction' => $o['transaction'] ?? null, 'entityType' => $o['entity'] ?? null]);
            try {
                $limit = $sub['timeout'] ?? $this->hookTimeout;
                $t0 = microtime(true);
                $r = $this->invoke($p, 'hook', $sub['name'], $ctx);
                if ((microtime(true) - $t0) * 1000 > $limit) {
                    throw new RuntimeException("{$p->id} {$sub['name']} timed out after $limit ms");
                }
                foreach ($ctx->warnings as $w) {
                    $warnings[] = $w + ['plugin' => $p->id];
                }
                if (!empty($r['missing'])) {
                    continue;
                }
                $ran[] = $p->id;
                $v = self::json($r['value'] ?? null);
                if (is_array($v) && !empty($v['__veto'])) {
                    if ($phase === 'after') {
                        $this->log[] = ['level' => 'warn', 'plugin' => $p->id, 'message' => "{$sub['name']}: after hooks cannot veto; ignored"];
                        continue;
                    }
                    $traceEnd(true, $ran, $warnings, $current);
                    return ['subject' => $current, 'veto' => ['message' => $v['message'], 'status' => $v['status'] ?? 409, 'plugin' => $p->id], 'warnings' => $warnings, 'transaction' => $o['transaction'] ?? null];
                }
                if (is_array($v) && array_key_exists('__respond', $v)) {
                    $traceEnd(false, $ran, $warnings, $current);
                    return ['subject' => $current, 'respond' => $v['__respond'], 'warnings' => $warnings] + (($v['__status'] ?? null) === 503 ? ['status' => 503] : []);
                }
                if ($fullTrace !== null && is_array($v) && (array_key_exists('trace', $v) || array_key_exists('traceInfo', $v))) {
                    unset($v['trace'], $v['traceInfo']);
                }
                if ($v !== null) {
                    $req = !empty($o['entity']) && strpos($name, 'entity.') === 0 ? $this->requiredFieldsFor($o['entity']) : null;
                    if ($req && is_array($v)) {
                        foreach ($req as $f) {
                            if (!array_key_exists($f, $v)) {
                                $this->log[] = ['level' => 'warn', 'plugin' => $p->id, 'message' => "{$sub['name']}: returned {$o['entity']} is missing required fields; discarded"];
                                continue 2;
                            }
                        }
                    }
                    // core's own check of what one subscriber returned, with that plugin's id (spec/13 section 6):
                    // it answers the value to keep, or null to discard this subscriber's change
                    if (isset($o['check']) && is_callable($o['check'])) {
                        $v = call_user_func($o['check'], $v, $p->id, $current);
                        if ($v === null) {
                            $this->log[] = ['level' => 'warn', 'plugin' => $p->id, 'message' => "{$sub['name']}: core refused what {$p->id} returned"];
                            continue;
                        }
                    }
                    if (self::isAssoc($v) && is_array($current)) {
                        foreach ($v as $k => $val) {
                            if (!self::jsonEq($val, $current[$k] ?? null) || !array_key_exists($k, $current)) {
                                if (isset($setBy[$k]) && $setBy[$k] !== $p->id && !self::buildsOn($sub['name'], $k, $current[$k] ?? null, $val)) {
                                    $this->log[] = ['level' => 'warn', 'plugin' => $p->id, 'message' => "{$sub['name']}: {$p->id} overwrote \"$k\" set by {$setBy[$k]}"];
                                }
                                $setBy[$k] = $p->id;
                            }
                        }
                    }
                    $current = $v;
                }
            } catch (\Throwable $e) {
                $this->log[] = ['level' => 'error', 'plugin' => $p->id, 'message' => "{$sub['name']}: " . $e->getMessage()];
                if (!empty($o['strict'])) {
                    throw $e;
                }
            } finally {
                unset($this->running[$key]);
            }
        }
        $traceEnd(false, $ran, $warnings, $current);
        return ['subject' => $current, 'warnings' => $warnings, 'transaction' => $o['transaction'] ?? null];
    }

    // ---- render pipeline (spec/06) ----
    public function render($page, array $o = [])
    {
        $theme = $o['theme'] ?? 'clean-one';
        $mode = $o['mode'] ?? 'dynamic';
        $this->requireSite('rendering');
        $ctx0 = ['site' => ['id' => $this->site['id'], 'name' => $this->site['name']], 'page' => $page, 'theme' => $theme, 'mode' => $mode, 'cacheable' => true, 'head' => [], 'content' => $page['content'] ?? '', 'body' => ['start' => [], 'end' => []], 'html' => null];
        $before = $this->fire('render.before', $ctx0);
        if (array_key_exists('respond', $before)) {
            return ['html' => $before['respond'], 'cached' => true] + (isset($before['status']) ? ['status' => $before['status']] : []);
        }
        $c = $before['subject'];
        $c['head'][] = $this->describe($page, $mode);
        foreach (['render.before.head', 'render.after.head', 'render.before.content', 'render.after.content', 'render.before.body', 'render.after.body'] as $stage) {
            $c = $this->fire($stage, $c)['subject'];
        }
        $c['html'] = '<!doctype html><html><head>' . implode('', $c['head']) . '</head><body>' . implode('', $c['body']['start']) . '<main>' . $c['content'] . '</main>' . implode('', $c['body']['end']) . '</body></html>';
        $c = $this->fire('render.after', $c)['subject'];
        return ['html' => $c['html'], 'cached' => false];
    }

    /**
     * The site's machine-readable description (spec/06 describe.*): core's schema.org graph, which plugins may
     * extend, written into the head as JSON a hook cannot break out of. A public site says it is free to read; a
     * plugin that sells something adds its own Offers, or changes that one. Mirrors describe() in the spec's
     * harness/memory-backend.mjs.
     */
    public function describe($page, $mode)
    {
        $url = 'https://' . $this->site['name'] . '.example/';
        $priv = !empty($this->site['private']);
        $webSite = ['@type' => 'WebSite', '@id' => $url . '#website', 'url' => $url, 'name' => $this->site['name']];
        if (!$priv) {
            $webSite['isAccessibleForFree'] = true;
            $webSite['offers'] = ['@type' => 'Offer', 'price' => '0', 'priceCurrency' => 'USD', 'availability' => 'https://schema.org/InStock', 'url' => $url, 'description' => 'Free to read; no account or payment needed.'];
        }
        $graph = [$webSite];
        if ($page) {
            $slug = !empty($page['slug']) ? $page['slug'] : $page['id'];
            $graph[] = ['@type' => 'WebPage', '@id' => $url . $slug . '#webpage', 'url' => $url . $slug, 'isPartOf' => ['@id' => $webSite['@id']]];
        }
        $subject = ['siteId' => $this->site['id'], 'page' => $page ? ['id' => $page['id'], 'slug' => $page['slug'] ?? null] : null, 'mode' => $mode, 'private' => $priv, 'graph' => $graph];
        $out = $this->fire('describe.before', $subject)['subject'];
        // core keeps a changed graph only while it is still a list of typed nodes
        $ok = is_array($out) && self::isDescribedGraph($out['graph'] ?? null);
        if (!$ok) {
            $this->log[] = ['level' => 'warn', 'plugin' => 'core', 'message' => 'describe.before: a hook returned a graph that is not a list of typed nodes; core\'s graph is used'];
        }
        $final = $subject;
        $final['graph'] = $ok ? $out['graph'] : $graph;
        $this->fire('describe.after', $final);
        $json = str_replace('<', '\\u003c', json_encode(['@context' => 'https://schema.org', '@graph' => $final['graph']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return '<script type="application/ld+json">' . $json . '</script>';
    }

    /** Whether a describe.before result is still a schema.org graph core can write: a list of nodes with an @type. */
    public static function isDescribedGraph($graph)
    {
        if (!is_array($graph) || !array_is_list($graph)) {
            return false;
        }
        foreach ($graph as $node) {
            if (!is_array($node) || ($node !== [] && array_is_list($node)) || !isset($node['@type']) || !is_string($node['@type']) || $node['@type'] === '') {
                return false;
            }
        }
        return true;
    }

    // ---- core helpers the reference engine shares with haxcms-nodejs ----
    private static function slugify($t)
    {
        $s = strtolower((string) $t);
        $s = preg_replace('/<[^>]+>/', '', $s);
        $s = preg_replace('/&[a-z#0-9]+;/', '', $s);
        $s = trim(preg_replace('/[^a-z0-9]+/', '-', $s), '-');
        return $s === '' ? 'page' : $s;
    }
    private static function textOf($h)
    {
        return trim(preg_replace('/\s+/', ' ', preg_replace('/<[^>]+>/', '', (string) $h)));
    }
    /** core's shared HTML-to-pages step (haxcms-nodejs importHtmlToItems) */
    public static function outlineFromHtml($html, array $o = [])
    {
        $method = $o['method'] ?? 'site';
        $parentId = $o['parentId'] ?? null;
        $titleValue = $o['titleValue'] ?? 'import';
        $items = [];
        $add = function ($title, $content, $parent, $slug, $indent = 0) use (&$items) {
            $order = count(array_filter($items, function ($x) use ($parent) {
                return $x['parent'] === $parent;
            }));
            $content = trim((string) $content);
            $it = ['id' => 'item-' . (count($items) + 1), 'title' => $title, 'slug' => $slug, 'parent' => $parent, 'order' => $order, 'indent' => $indent, 'content' => $content !== '' ? $content : '<p></p>'];
            $items[] = $it;
            return $it;
        };
        $levels = array_values(array_filter([1, 2, 3, 4], function ($n) use ($html) {
            return (bool) preg_match("/<h$n" . '[\s>]/i', $html);
        }));
        if ($method === 'page' || !$levels) {
            $add($titleValue, $html, $parentId, self::slugify($titleValue));
            return $items;
        }
        $top = $levels[0];
        $child = $method === 'site' && $top < 4 ? $top + 1 : null;
        $parts = preg_split("/(?=<h$top" . '[\s>])/i', $html);
        if (!preg_match("/^<h$top" . '[\s>]/i', $parts[0])) {
            $pre = array_shift($parts);
            if (self::textOf($pre) !== '') {
                $add($titleValue, $pre, $parentId, self::slugify($titleValue));
            }
        }
        foreach ($parts as $part) {
            if (!preg_match("/^<h$top" . "[^>]*>([\s\S]*?)<\/h$top>/i", $part, $m)) {
                continue;
            }
            $body = substr($part, strlen($m[0]));
            $title = self::textOf($m[1]) ?: $titleValue;
            if (!$child) {
                $add($title, $body, $parentId, self::slugify($title));
                continue;
            }
            $kids = preg_split("/(?=<h$child" . '[\s>])/i', $body);
            $root = $add($title, preg_match("/^<h$child" . '[\s>]/i', $kids[0]) ? '' : array_shift($kids), $parentId, self::slugify($title));
            foreach ($kids as $k) {
                if (!preg_match("/^<h$child" . "[^>]*>([\s\S]*?)<\/h$child>/i", $k, $km)) {
                    continue;
                }
                $kt = self::textOf($km[1]) ?: $title;
                $add($kt, substr($k, strlen($km[0])), $root['id'], $root['slug'] . '/' . self::slugify($kt), 1);
            }
        }
        return $items;
    }

    // ---- ctx->archive (spec/13): the bounded reader of zips, and of gzipped tars (HAXCMSPluginTar), core owns. An archive is base64, a file entry from
    // input.files ([name, data] or [name, upload]), or [path] on disk; an upload is read from the file core saved, a
    // part at a time, never as a whole (haxtheweb/issues#3493). Same parsing and guards as the spec's reference
    // engine (harness/memory-backend.mjs): Node and PHP read every archive alike. ----
    const ZIP_MAX_ENTRIES = 5000;
    const ZIP_MAX_BYTES = 104857600;
    const ZIP_MAX_ENTRY_BYTES = 1073741824;
    const ZIP_MAX_RATIO = 200;
    const ZIP_RATIO_FLOOR = 1048576;
    // everything one archive->extract writes to a site's files/
    const ZIP_MAX_EXTRACT_BYTES = 1073741824;
    // what core allows when it copies an importer's files out of an upload: the plugin has read the archive by then, and
    // a large course backup is tens of thousands of small files
    const ARCHIVE_IMPORT_ENTRIES = 50000;

    /** uploads core saved to disk, by the handle input.files carries */
    private static $uploads = [];

    /** A saved upload, for a plugin to read through ctx->archive: the handle goes in input.files as [name, upload, size]. */
    public static function registerUpload($path, $id = null)
    {
        // a test may name the handle; core lets the engine choose it
        if (!is_string($id) || $id === '') {
            $id = 'upload-' . bin2hex(random_bytes(8));
        }
        self::$uploads[$id] = (string) $path;
        return $id;
    }

    public static function forgetUpload($id)
    {
        unset(self::$uploads[(string) $id]);
    }

    public static function uploadCount()
    {
        return count(self::$uploads);
    }

    /** An archive argument resolved: ['path' => file] or ['bytes' => string]. */
    public static function zipSource($source)
    {
        if (is_array($source)) {
            if (isset($source['upload']) && is_string($source['upload']) && $source['upload'] !== '') {
                if (!isset(self::$uploads[$source['upload']])) {
                    throw new RuntimeException('the uploaded file is no longer available');
                }
                return ['path' => self::$uploads[$source['upload']]];
            }
            if (isset($source['path']) && is_string($source['path'])) {
                return ['path' => $source['path']];
            }
            return ['bytes' => (string) base64_decode((string) ($source['data'] ?? ''))];
        }
        return ['bytes' => (string) base64_decode((string) $source)];
    }

    /**
     * ctx->upload->text (spec/13): an uploaded file as text, for one that is no archive (a WordPress export). $source
     * is a file entry from input.files, [name, data] or [name, upload]. A file over maxBytes, or one that is not
     * UTF-8, is refused, so both backends hand a plugin the same text or none; a byte order mark is left out.
     */
    public static function readUploadText($source, $opts = [])
    {
        $upload = is_array($source) ? ($source['upload'] ?? null) : null;
        $data = is_array($source) ? ($source['data'] ?? null) : null;
        if (!is_string($upload) && !is_string($data)) {
            throw new RuntimeException('upload.text takes a file from input.files');
        }
        $maxBytes = $opts['maxBytes'] ?? self::ZIP_MAX_BYTES;
        // Security (SEC-ROUTE): only the handle or the bytes go on, so a path a plugin writes into the entry is never read
        $r = self::zipReader(is_string($upload) && $upload !== '' ? ['upload' => $upload] : ['data' => (string) $data]);
        try {
            if ($r['size'] > $maxBytes) {
                throw new RuntimeException("the uploaded file is larger than $maxBytes bytes");
            }
            $text = (string) $r['read'](0, $r['size']);
        } finally {
            $r['close']();
        }
        if (preg_match('//u', $text) !== 1) {
            throw new RuntimeException('the uploaded file is not UTF-8 text');
        }
        return strncmp($text, "\xEF\xBB\xBF", 3) === 0 ? substr($text, 3) : $text;
    }

    /** Random access to an archive: [size, read(offset, length), close()]. */
    private static function zipReader($source)
    {
        $src = self::zipSource($source);
        if (isset($src['bytes'])) {
            $buf = $src['bytes'];
            return [
                'size' => strlen($buf),
                'read' => function ($o, $n) use ($buf) {
                    return (string) substr($buf, (int) $o, max(0, (int) $n));
                },
                'close' => function () {
                },
            ];
        }
        $h = @fopen($src['path'], 'rb');
        if (!$h) {
            throw new RuntimeException('not a zip archive');
        }
        $st = fstat($h);
        return [
            'size' => (int) $st['size'],
            'read' => function ($o, $n) use ($h) {
                if ($n <= 0) {
                    return '';
                }
                fseek($h, (int) $o);
                $out = '';
                while (strlen($out) < $n && !feof($h)) {
                    $chunk = fread($h, (int) $n - strlen($out));
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    $out .= $chunk;
                }
                return $out;
            },
            'close' => function () use ($h) {
                @fclose($h);
            },
        ];
    }

    private static function u16($s, $i)
    {
        return unpack('v', substr($s, $i, 2))[1];
    }

    private static function u32($s, $i)
    {
        return unpack('V', substr($s, $i, 4))[1];
    }

    private static function u64($s, $i)
    {
        return unpack('P', substr($s, $i, 8))[1];
    }

    /** The central directory: [[name, method, csize, usize, off]] (directories left out). */
    private static function zipIndex($r, $maxEntries)
    {
        $head = ($r['read'])(0, 4);
        if ($r['size'] < 22 || strlen($head) < 4 || self::u32($head, 0) !== 0x04034b50) {
            throw new RuntimeException('not a zip archive');
        }
        $tailLen = min($r['size'], 65557);
        $tail = ($r['read'])($r['size'] - $tailLen, $tailLen);
        $eocd = -1;
        for ($i = strlen($tail) - 22; $i >= 0; $i--) {
            if (self::u32($tail, $i) === 0x06054b50) {
                $eocd = $i;
                break;
            }
        }
        if ($eocd < 0) {
            throw new RuntimeException('zip archive has no central directory');
        }
        $count = self::u16($tail, $eocd + 10);
        $cdSize = self::u32($tail, $eocd + 12);
        $cdOff = self::u32($tail, $eocd + 16);
        // Zip64 end of central directory: its locator sits just before the end record
        if (($cdOff === 0xffffffff || $count === 0xffff || $cdSize === 0xffffffff) && $eocd >= 20 && self::u32($tail, $eocd - 20) === 0x07064b50) {
            $z = ($r['read'])(self::u64($tail, $eocd - 12), 56);
            if (strlen($z) === 56 && self::u32($z, 0) === 0x06064b50) {
                $count = self::u64($z, 32);
                $cdSize = self::u64($z, 40);
                $cdOff = self::u64($z, 48);
            }
        }
        if ($count > $maxEntries) {
            throw new RuntimeException("zip archive has $count entries (limit $maxEntries)");
        }
        $cd = ($r['read'])($cdOff, $cdSize);
        $out = [];
        $p = 0;
        for ($n = 0; $n < $count; $n++) {
            if ($p + 46 > strlen($cd) || self::u32($cd, $p) !== 0x02014b50) {
                throw new RuntimeException('corrupt zip central directory');
            }
            $method = self::u16($cd, $p + 10);
            $csize = self::u32($cd, $p + 20);
            $usize = self::u32($cd, $p + 24);
            $nlen = self::u16($cd, $p + 28);
            $elen = self::u16($cd, $p + 30);
            $clen = self::u16($cd, $p + 32);
            $off = self::u32($cd, $p + 42);
            $name = substr($cd, $p + 46, $nlen);
            // Zip64 (Canvas course exports use it even for small files): a 32-bit field of 0xffffffff means the real
            // value is in the extra field 0x0001, in the order uncompressed size, compressed size, local header offset
            if ($usize === 0xffffffff || $csize === 0xffffffff || $off === 0xffffffff) {
                $x = $p + 46 + $nlen;
                $xEnd = $x + $elen;
                while ($x + 4 <= $xEnd) {
                    $id = self::u16($cd, $x);
                    $len = self::u16($cd, $x + 2);
                    if ($id === 0x0001) {
                        $q = $x + 4;
                        if ($usize === 0xffffffff) {
                            $usize = self::u64($cd, $q);
                            $q += 8;
                        }
                        if ($csize === 0xffffffff) {
                            $csize = self::u64($cd, $q);
                            $q += 8;
                        }
                        if ($off === 0xffffffff) {
                            $off = self::u64($cd, $q);
                        }
                        break;
                    }
                    $x += 4 + $len;
                }
            }
            $p += 46 + $nlen + $elen + $clen;
            if (substr($name, -1) !== '/') {
                $out[] = ['name' => $name, 'method' => $method, 'csize' => $csize, 'usize' => $usize, 'off' => $off];
            }
        }
        return $out;
    }

    /** Refuses an entry too large on its own, or one that expands like a zip bomb. */
    private static function guardZipEntry($e, array $o)
    {
        $maxEntry = $o['maxEntryBytes'] ?? self::ZIP_MAX_ENTRY_BYTES;
        $ratio = $o['maxRatio'] ?? self::ZIP_MAX_RATIO;
        if ($e['usize'] > $maxEntry) {
            throw new RuntimeException("zip entry {$e['name']} expands beyond $maxEntry bytes");
        }
        if ($e['usize'] > self::ZIP_RATIO_FLOOR && $e['usize'] > $e['csize'] * $ratio) {
            throw new RuntimeException("zip entry {$e['name']} expands more than $ratio times; refused as a zip bomb");
        }
        if ($e['method'] !== 0 && $e['method'] !== 8) {
            throw new RuntimeException("zip entry {$e['name']} uses unsupported compression {$e['method']}");
        }
    }

    /** Where an entry's data starts: after its local header. */
    private static function zipDataStart($r, $e)
    {
        $h = ($r['read'])($e['off'], 30);
        if (strlen($h) < 30 || self::u32($h, 0) !== 0x04034b50) {
            throw new RuntimeException("zip entry {$e['name']} has no local header");
        }
        return $e['off'] + 30 + self::u16($h, 26) + self::u16($h, 28);
    }

    /** ctx->archive->read: [path => utf8 text] (or base64 with binary) for entries whose path matches `match`. */
    public static function readZip($source, array $o = [])
    {
        $r = self::zipReader($source);
        try {
            $re = '/' . str_replace('/', '\/', $o['match'] ?? '.*') . '/';
            $maxBytes = $o['maxBytes'] ?? self::ZIP_MAX_BYTES;
            $out = [];
            $total = 0;
            foreach (self::zipIndex($r, $o['maxEntries'] ?? self::ZIP_MAX_ENTRIES) as $e) {
                if (!preg_match($re, $e['name'])) {
                    continue;
                }
                self::guardZipEntry($e, $o);
                $total += $e['usize'];
                if ($total > $maxBytes) {
                    throw new RuntimeException("zip archive expands beyond $maxBytes bytes");
                }
                $raw = ($r['read'])(self::zipDataStart($r, $e), $e['csize']);
                if ($e['method'] === 0) {
                    $data = $raw;
                } else {
                    $data = @gzinflate($raw, max($e['usize'], 1));
                    if ($data === false) {
                        throw new RuntimeException("zip entry {$e['name']} could not be inflated");
                    }
                }
                $out[$e['name']] = !empty($o['binary']) ? base64_encode($data) : $data;
            }
            return $out;
        } finally {
            ($r['close'])();
        }
    }

    /** ctx->archive->list: [path => expanded size] for entries whose path matches `match`; nothing is decompressed. */
    public static function listZip($source, array $o = [])
    {
        $r = self::zipReader($source);
        try {
            $re = '/' . str_replace('/', '\/', $o['match'] ?? '.*') . '/';
            $out = [];
            foreach (self::zipIndex($r, $o['maxEntries'] ?? self::ZIP_MAX_ENTRIES) as $e) {
                if (preg_match($re, $e['name'])) {
                    $out[$e['name']] = $e['usize'];
                }
            }
            return $out;
        } finally {
            ($r['close'])();
        }
    }

    /**
     * The entries ctx->archive->extract would write, in archive order: ['write' => [[entry, path, size]], 'skipped' =>
     * [[entry, reason]]]. Nothing is decompressed. Parity: the reference engine's planZipExtract.
     */
    public static function planZipExtract($source, $to, array $o = [])
    {
        $r = self::zipReader($source);
        try {
            return self::planExtract(self::zipIndex($r, $o['maxEntries'] ?? self::ZIP_MAX_ENTRIES), $to, $o, 'zip');
        } finally {
            ($r['close'])();
        }
    }

    private static function planExtract(array $entries, $to, array $o, $kind)
    {
        $re = '/' . str_replace('/', '\/', $o['match'] ?? '.*') . '/';
        $max = $o['maxTotalBytes'] ?? self::ZIP_MAX_EXTRACT_BYTES;
        $write = [];
        $skipped = [];
        $total = 0;
        foreach ($entries as $e) {
            if (!preg_match($re, $e['name'])) {
                continue;
            }
            $reason = self::extractRefusal($e['name']);
            if ($reason !== null) {
                $skipped[] = ['entry' => $e['name'], 'reason' => $reason];
                continue;
            }
            $total += $e['usize'];
            if ($total > $max) {
                throw new RuntimeException("$kind archive expands beyond $max bytes");
            }
            $write[] = ['entry' => $e['name'], 'path' => "$to/{$e['name']}", 'size' => $e['usize']];
        }
        return ['write' => $write, 'skipped' => $skipped];
    }

    /**
     * Why an archive entry may not become a site file (null when it may). Security: an entry is left out, never
     * renamed, when it is absolute, uses a backslash, climbs out of the folder, has a dot part, carries an extension a
     * server may run, or uses a character a site file may not.
     */
    private static function extractRefusal($name)
    {
        if (strpos($name, '\\') !== false) {
            return 'path uses a backslash';
        }
        if ($name !== '' && ($name[0] === '/' || preg_match('/^[A-Za-z]:/', $name))) {
            return 'path is absolute';
        }
        $parts = explode('/', $name);
        foreach ($parts as $x) {
            if ($x === '..' || $x === '.' || $x === '') {
                return 'path leaves the folder it is extracted to';
            }
        }
        foreach ($parts as $x) {
            if ($x[0] === '.') {
                return 'a part of the path starts with a dot';
            }
        }
        $ext = array_slice(explode('.', strtolower($parts[count($parts) - 1])), 1);
        if (array_intersect($ext, self::EXECUTABLE_FILE_EXTENSIONS)) {
            return 'a server may run a file with this extension';
        }
        if (!preg_match('#^[A-Za-z0-9._/-]+$#', $name)) {
            return 'path uses a character a site file may not';
        }
        return null;
    }

    /**
     * Core's side of files: [[path, entry]] (import.platform): one entry of an archive written to $dest, read and
     * inflated a part at a time, under the same guards as readZip, the bytes written checked against the entry's stated
     * size. Returns the number of bytes written. Parity: the reference engine's extractZipEntry.
     */
    public static function extractZipEntry($source, $name, $dest, array $o = [])
    {
        $r = self::zipReader($source);
        try {
            $e = null;
            foreach (self::zipIndex($r, $o['maxEntries'] ?? self::ZIP_MAX_ENTRIES) as $x) {
                if ($x['name'] === (string) $name) {
                    $e = $x;
                    break;
                }
            }
            return self::writeZipEntry($r, $e, $name, $dest, $o);
        } finally {
            ($r['close'])();
        }
    }

    private static function writeZipEntry(array $r, $e, $name, $dest, array $o)
    {
        $out = null;
        try {
            if ($e === null) {
                throw new RuntimeException("the archive has no entry $name");
            }
            self::guardZipEntry($e, $o);
            $out = @fopen($dest, 'wb');
            if (!$out) {
                throw new RuntimeException('the file could not be written');
            }
            $written = 0;
            $put = function ($chunk) use (&$written, $e, $out, $name) {
                if ($chunk === '' || $chunk === false) {
                    return;
                }
                $written += strlen($chunk);
                if ($written > $e['usize']) {
                    throw new RuntimeException("zip entry $name expands beyond its stated size");
                }
                fwrite($out, $chunk);
            };
            $at = self::zipDataStart($r, $e);
            $end = $at + $e['csize'];
            $step = 262144;
            $inflate = $e['method'] === 8 ? inflate_init(ZLIB_ENCODING_RAW) : null;
            while ($at < $end) {
                $n = min($step, $end - $at);
                $chunk = ($r['read'])($at, $n);
                $at += $n;
                if ($inflate) {
                    $chunk = @inflate_add($inflate, $chunk, ZLIB_SYNC_FLUSH);
                    if ($chunk === false) {
                        throw new RuntimeException("zip entry $name could not be inflated");
                    }
                }
                $put($chunk);
            }
            if ($inflate) {
                $put(@inflate_add($inflate, '', ZLIB_FINISH));
            }
            if ($written !== $e['usize']) {
                throw new RuntimeException("zip entry $name is $written bytes, not the {$e['usize']} it states");
            }
            return $written;
        } finally {
            if ($out) {
                fclose($out);
            }
        }
    }

    /**
     * ctx->archive for either kind of archive: $zip() answers for a zip, $tar($reader, $limits) for a gzipped tar. Which
     * one a file is comes from its first bytes, never its name. Parity: the reference engine's eitherArchive.
     */
    private static function eitherArchive($source, array $o, callable $zip, callable $tar)
    {
        $r = self::zipReader($source);
        try {
            if (!HAXCMSPluginTar::isGzip($r)) {
                return $zip();
            }
            return $tar($r, [
                'maxEntries' => $o['maxEntries'] ?? self::ZIP_MAX_ENTRIES,
                'maxRatio' => $o['maxRatio'] ?? self::ZIP_MAX_RATIO,
            ]);
        } finally {
            ($r['close'])();
        }
    }

    private static function guardTarEntry($name, $size, array $o)
    {
        $max = $o['maxEntryBytes'] ?? self::ZIP_MAX_ENTRY_BYTES;
        if ($size > $max) {
            throw new RuntimeException("tar entry $name is larger than $max bytes");
        }
    }

    /**
     * An archive kept in another one (a Notion export is a zip of zips): $inside is the path of its entry in $source. It
     * is copied to a temporary file under the same per-entry guards as any entry, given to $run, and removed. One level:
     * what $run reads there is never opened as an archive in turn. Without $inside, $run gets the source as it is.
     * Parity: the reference engine's insideArchive.
     */
    public static function insideArchive($source, $inside, array $o, callable $run)
    {
        if ($inside === null) {
            return $run($source);
        }
        if (!is_string($inside) || $inside === '') {
            throw new RuntimeException('inside is the path of an archive in the archive');
        }
        // created exclusively, with a name nobody can guess, readable by the server user only
        $tmp = tempnam(sys_get_temp_dir(), 'hax-archive-');
        if ($tmp === false) {
            throw new RuntimeException('the archive could not be copied');
        }
        try {
            $done = self::extractArchiveEntries($source, [['entry' => $inside, 'dest' => $tmp]], $o)[0];
            if (isset($done['problem'])) {
                throw new RuntimeException($done['problem']);
            }
            return $run(['path' => $tmp]);
        } finally {
            @unlink($tmp);
        }
    }

    /** ctx->archive->read: [path => utf8 text] (or base64 with binary) for entries whose path matches `match`. */
    public static function readArchive($source, array $o = [])
    {
        return self::eitherArchive($source, $o, function () use ($source, $o) {
            return self::readZip($source, $o);
        }, function ($r, $limits) use ($o) {
            $re = '/' . str_replace('/', '\/', $o['match'] ?? '.*') . '/';
            $maxBytes = $o['maxBytes'] ?? self::ZIP_MAX_BYTES;
            $out = [];
            $total = 0;
            HAXCMSPluginTar::scan($r, function ($name, $size) use (&$out, &$total, $re, $maxBytes, $o) {
                if (!preg_match($re, $name)) {
                    return null;
                }
                self::guardTarEntry($name, $size, $o);
                $total += $size;
                if ($total > $maxBytes) {
                    throw new RuntimeException("tar archive expands beyond $maxBytes bytes");
                }
                $data = '';
                return function ($part) use (&$out, &$data, $name, $o) {
                    if ($part !== null) {
                        $data .= $part;
                    } else {
                        $out[$name] = !empty($o['binary']) ? base64_encode($data) : $data;
                    }
                };
            }, $limits);
            return $out;
        });
    }

    private static function tarIndex($r, array $limits)
    {
        $out = [];
        HAXCMSPluginTar::scan($r, function ($name, $size) use (&$out) {
            $out[] = ['name' => $name, 'usize' => $size];
            return null;
        }, $limits);
        return $out;
    }

    /** ctx->archive->list: [path => expanded size] for entries whose path matches `match`. */
    public static function listArchive($source, array $o = [])
    {
        return self::eitherArchive($source, $o, function () use ($source, $o) {
            return self::listZip($source, $o);
        }, function ($r, $limits) use ($o) {
            $re = '/' . str_replace('/', '\/', $o['match'] ?? '.*') . '/';
            $out = [];
            foreach (self::tarIndex($r, $limits) as $e) {
                if (preg_match($re, $e['name'])) {
                    $out[$e['name']] = $e['usize'];
                }
            }
            return $out;
        });
    }

    /** planZipExtract for either kind of archive. */
    public static function planArchiveExtract($source, $to, array $o = [])
    {
        return self::eitherArchive($source, $o, function () use ($source, $to, $o) {
            return self::planZipExtract($source, $to, $o);
        }, function ($r, $limits) use ($to, $o) {
            return self::planExtract(self::tarIndex($r, $limits), $to, $o, 'tar');
        });
    }

    /**
     * Several entries of an archive written to disk, $wanted being [[entry, dest, inside?]]: core's side of files:
     * [[path, entry, inside?]] (import.platform) and of archive->extract. A zip's list of entries, or a gzipped tar, is
     * read once for all of them, and an archive in the archive (inside) is copied out once for all of its entries. Returns one result per wanted entry, in order: [entry, bytes] or [entry, problem]. One that fails does not
     * stop the others; an archive that can't be read at all is thrown.
     */
    public static function extractArchiveEntries($source, array $wanted, array $o = [])
    {
        $groups = [];
        foreach ($wanted as $i => $w) {
            $groups[isset($w['inside']) ? "i{$w['inside']}" : 'o'][] = $i;
        }
        if ($groups && array_keys($groups) !== ['o']) {
            $out = [];
            foreach ($groups as $key => $at) {
                $mine = array_map(function ($i) use ($wanted) {
                    return ['entry' => $wanted[$i]['entry'], 'dest' => $wanted[$i]['dest']];
                }, $at);
                try {
                    $done = self::insideArchive($source, $key === 'o' ? null : substr($key, 1), $o, function ($inner) use ($mine, $o) {
                        return self::extractArchiveEntries($inner, $mine, $o);
                    });
                } catch (\Throwable $e) {
                    $done = array_map(function ($w) use ($e) {
                        return ['entry' => $w['entry'], 'problem' => $e->getMessage()];
                    }, $mine);
                }
                foreach ($at as $n => $i) {
                    $out[$i] = $done[$n];
                }
            }
            ksort($out);
            return $out;
        }
        return self::eitherArchive($source, $o, function () use ($source, $wanted, $o) {
            $out = [];
            $r = self::zipReader($source);
            try {
                $at = [];
                foreach (self::zipIndex($r, $o['maxEntries'] ?? self::ZIP_MAX_ENTRIES) as $e) {
                    $at["n{$e['name']}"] = $at["n{$e['name']}"] ?? $e;
                }
                foreach ($wanted as $w) {
                    try {
                        $out[] = ['entry' => $w['entry'], 'bytes' => self::writeZipEntry($r, $at["n{$w['entry']}"] ?? null, $w['entry'], $w['dest'], $o)];
                    } catch (\Throwable $e) {
                        $out[] = ['entry' => $w['entry'], 'problem' => $e->getMessage()];
                    }
                }
            } finally {
                ($r['close'])();
            }
            return $out;
        }, function ($r, $limits) use ($wanted, $o) {
            $results = [];
            $at = [];
            foreach ($wanted as $i => $w) {
                $results[] = ['entry' => $w['entry'], 'problem' => "the archive has no entry {$w['entry']}"];
                $at["n{$w['entry']}"][] = $i;
            }
            $open = [];
            try {
                HAXCMSPluginTar::scan($r, function ($name, $size) use (&$at, &$open, &$results, $wanted, $o) {
                    if (!isset($at["n$name"])) {
                        return null;
                    }
                    $mine = $at["n$name"];
                    unset($at["n$name"]);
                    try {
                        self::guardTarEntry($name, $size, $o);
                        foreach ($mine as $i) {
                            $h = @fopen($wanted[$i]['dest'], 'wb');
                            if (!$h) {
                                throw new RuntimeException('the file could not be written');
                            }
                            $open[$i] = $h;
                        }
                    } catch (\Throwable $e) {
                        foreach ($mine as $i) {
                            $results[$i] = ['entry' => $name, 'problem' => $e->getMessage()];
                        }
                        return null;
                    }
                    return function ($part) use (&$open, &$results, $name, $size) {
                        foreach ($open as $i => $h) {
                            if ($part !== null) {
                                if (fwrite($h, $part) !== strlen($part)) {
                                    throw new RuntimeException('the file could not be written');
                                }
                                continue;
                            }
                            fclose($h);
                            unset($open[$i]);
                            $results[$i] = ['entry' => $name, 'bytes' => $size];
                        }
                    };
                }, $limits, function () use (&$at) {
                    return !$at;
                });
            } finally {
                foreach ($open as $h) {
                    fclose($h);
                }
            }
            return $results;
        });
    }
}
