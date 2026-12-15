<?php
/**
 * Config entities (CMI): one JSON document per declared key, stored at the
 * entity's storage.location under the folder its scope resolves to
 * (haxtheweb/issues#3447, #3467). Mirrors haxcms-nodejs
 * src/lib/ConfigStorage.js. Spec and conformance cases:
 * https://github.com/haxtheweb/json-outline-schema/blob/master/ENTITIES.md#config-entities-storagetype-config
 *
 * Invariants:
 * - keys are declared in entities.yaml (storage.keys) or must be machine
 *   names (storage.keyPattern: machine-name, the plugin id form); any other
 *   key is refused, so a key can never be a path;
 * - an entity with storage.scopes can store in each listed scope and the
 *   caller picks one (array('scope' => ...)); any other scope is refused;
 * - every write is atomic (a temp file in the same folder, renamed over the
 *   target): a failed save leaves the previous file and no temp file;
 * - files are JSON with a two-space indent and one trailing newline, the
 *   same bytes haxcms-nodejs writes;
 * - a document is checked before anything is written (ConfigDocument): an
 *   object, not too deep or large, no whole-number keys, and following the
 *   entity's value schema and any schema the caller adds for that save
 *   (options valueSchema); a refused document leaves the file as it was;
 * - an entity with storage.version stamps schemaVersion on every save,
 *   upgrades older documents in memory on load, and never writes over a
 *   document with a newer version than it knows;
 * - a document saved again without a change keeps its bytes: an empty
 *   object stays {} and an empty list stays [] at any depth;
 * - update() loads, changes and saves inside the lock, so two writers never
 *   lose each other's change;
 * - secret entities are written 0600, and so is their temp file before the
 *   first byte; folders made for a private scope are owner only (0700);
 * - a link inside a site's _config is never read, listed or written
 *   through (StorageResolver::pathIn);
 * - site and siteData scope writes run inside the site write lock, system
 *   and user scope writes inside the system write lock.
 */
include_once dirname(__FILE__) . '/EntityStorage.php';
include_once dirname(__FILE__) . '/EntityDefinition.php';
include_once dirname(__FILE__) . '/Entity.php';
include_once dirname(__FILE__) . '/StorageResolver.php';
include_once dirname(__FILE__) . '/SiteWriteLock.php';
include_once dirname(__FILE__) . '/ConfigDocument.php';

class ConfigStorageException extends RuntimeException
{
    public $errorCode;
    // the HTTP status a route answers this refusal with
    public $status = 400;

    public function __construct($errorCode, $message = '')
    {
        parent::__construct($message !== '' ? $message : $errorCode);
        $this->errorCode = $errorCode;
        $this->status = $errorCode === 'newer-version' ? 409 : 400;
    }
}

/**
 * A config document: fields are array('key' => string, 'value' => array).
 */
class ConfigEntity extends Entity
{
}

class ConfigStorage implements EntityStorage
{
    // the plugin id form, so a key can never be a path
    const MACHINE_NAME = '/^[a-z][a-z0-9]*(-[a-z0-9]+)*$/';
    const MACHINE_NAME_MAX = 128;

    public $primaryKey;
    private $scopes;
    private $keyPattern;
    private $definition;
    private $context;
    private $scope;
    private $location;
    private $keys;
    private $secret;
    private $version;
    private $valueSchema;
    private $valueSchemas;
    // upgrade steps by entity type, then by the version they upgrade from
    private static $upgrades = array();

    /**
     * @param EntityDefinition $definition a config entity's definition
     * @param array $context array('site' => ..., 'systemDirectory' => ..., 'lockTimeoutMs' => ...)
     */
    public function __construct(EntityDefinition $definition, $context = array())
    {
        $this->definition = $definition;
        $this->context = is_array($context) ? $context : array();
        $storage = $definition->getStorageBlock();
        $this->scope = isset($storage['scope']) ? (string) $storage['scope'] : $definition->getScope();
        $this->location = isset($storage['location']) ? (string) $storage['location'] : '';
        $this->keys = isset($storage['keys']) && is_array($storage['keys'])
            ? array_map('strval', $storage['keys'])
            : array();
        $this->scopes = isset($storage['scopes']) && is_array($storage['scopes'])
            ? array_map('strval', $storage['scopes'])
            : array($this->scope);
        $this->keyPattern = isset($storage['keyPattern']) && $storage['keyPattern'] === 'machine-name'
            ? self::MACHINE_NAME
            : null;
        $primaryKey = $definition->getPrimaryKey();
        $this->primaryKey = is_string($primaryKey) && $primaryKey !== '' ? $primaryKey : 'key';
        $this->secret = isset($storage['secret']) && $storage['secret'] === true;
        $this->version = isset($storage['version']) && is_int($storage['version']) && $storage['version'] >= 1
            ? $storage['version']
            : null;
        $this->valueSchema = isset($storage['valueSchema']) && is_array($storage['valueSchema']) ? $storage['valueSchema'] : null;
        $this->valueSchemas = isset($storage['valueSchemas']) && is_array($storage['valueSchemas']) ? $storage['valueSchemas'] : array();
    }

    /**
     * Register the change that takes a document of an entity type from one
     * version to the next. A version without a step changes nothing.
     *
     * @param string $type entity type
     * @param int $fromVersion the version the step upgrades from
     * @param callable $change function ($document, $key) returning the document
     */
    public static function registerUpgrade($type, $fromVersion, $change)
    {
        self::$upgrades[$type][$fromVersion] = $change;
    }

    public static function clearUpgrades($type)
    {
        unset(self::$upgrades[$type]);
    }

    // the version a document says it is; one without a version is version 1
    public static function versionOf($doc)
    {
        return is_array($doc) && isset($doc['schemaVersion']) && is_int($doc['schemaVersion']) && $doc['schemaVersion'] >= 1
            ? $doc['schemaVersion']
            : 1;
    }

    // an older document brought up to this entity's version, in memory; a
    // newer one is returned as it is
    private function upgraded($key, $doc)
    {
        if ($this->version === null || !is_array($doc) || (count($doc) > 0 && array_is_list($doc))) {
            return $doc;
        }
        $from = self::versionOf($doc);
        if ($from > $this->version) {
            return $doc;
        }
        $type = $this->definition->getType();
        for ($version = $from; $version < $this->version; $version++) {
            if (isset(self::$upgrades[$type][$version])) {
                $next = call_user_func(self::$upgrades[$type][$version], $doc, $key);
                $doc = is_array($next) ? $next : $doc;
            }
        }
        $doc['schemaVersion'] = $this->version;
        return $doc;
    }

    // the value to store and its bytes, or the refusal. Nothing is written
    // before this passes.
    private function prepare($key, $value, $options)
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }
        $problem = ConfigDocument::shapeProblem($value);
        $skip = $this->version !== null ? array('schemaVersion') : array();
        $schemas = array(
            $this->valueSchema,
            isset($this->valueSchemas[$key]) ? $this->valueSchemas[$key] : null,
            // a caller's own schema for this save (a theme's settings form)
            is_array($options) && isset($options['valueSchema']) ? $options['valueSchema'] : null,
        );
        foreach ($schemas as $schema) {
            if ($problem === null && $schema !== null) {
                $problem = ConfigDocument::schemaProblem($schema, $value, 'document', $skip);
            }
        }
        if ($problem !== null) {
            throw new ConfigStorageException('invalid-document', $problem);
        }
        if ($this->version !== null) {
            $current = $this->raw($key, $options);
            if ($current !== null && self::versionOf($current) > $this->version) {
                throw new ConfigStorageException(
                    'newer-version',
                    'this document was saved by a newer HAXcms and is not written over'
                );
            }
            $value['schemaVersion'] = $this->version;
        }
        $contents = self::serialize($value);
        if (strlen($contents) > ConfigDocument::MAX_BYTES) {
            throw new ConfigStorageException(
                'document-too-large',
                'a config document is at most ' . ConfigDocument::MAX_BYTES . ' bytes'
            );
        }
        return array($value, $contents);
    }

    // the scope one call uses: the default, or another the entity lists
    public function scopeFor($options = array())
    {
        $scope = is_array($options) && isset($options['scope']) && $options['scope'] !== ''
            ? (string) $options['scope']
            : $this->scope;
        if (!in_array($scope, $this->scopes, true)) {
            throw new ConfigStorageException(
                'scope-not-allowed',
                '"' . $this->definition->getType() . '" is not stored at scope "' . $scope . '"'
            );
        }
        return $scope;
    }

    public function isKey($key)
    {
        if (!is_string($key)) {
            return false;
        }
        if ($this->keyPattern !== null) {
            return strlen($key) <= self::MACHINE_NAME_MAX && preg_match($this->keyPattern, $key) === 1;
        }
        return in_array($key, $this->keys, true);
    }

    /**
     * Register a ConfigStorage for every enabled config entity in a registry.
     */
    public static function registerOn(EntityRegistry $registry, $context = array())
    {
        $registered = array();
        foreach ($registry->getDefinitions() as $definition) {
            $storage = $definition->getStorageBlock();
            if (!isset($storage['type']) || $storage['type'] !== 'config' ||
                empty($storage['enabled']) || isset($storage['source'])) {
                continue;
            }
            $adapter = new ConfigStorage($definition, array_merge(array('site' => $registry->getSite()), $context));
            $registry->registerStorage($definition->getType(), $adapter);
            $registered[] = $adapter;
        }
        return $registered;
    }

    public function directory($options = array())
    {
        $resolved = StorageResolver::resolve($this->scopeFor($options), $this->context);
        return $resolved['directory'];
    }

    public function pathFor($key, $options = array())
    {
        if (!$this->isKey($key)) {
            throw new ConfigStorageException('unknown-key', '"' . (is_scalar($key) ? (string) $key : '') . '" is not an accepted key');
        }
        return StorageResolver::pathIn($this->scopeFor($options), str_replace('{key}', $key, $this->location), $this->context);
    }

    // folders made for a private scope are for the owner only
    private function directoryMode($options = array())
    {
        $resolved = StorageResolver::resolve($this->scopeFor($options), $this->context);
        return $resolved['public'] ? 0755 : 0700;
    }

    // An object decoded from JSON as nested arrays, except that an empty
    // object stays an object: PHP has one empty array for both {} and [],
    // and would write every {} back as [].
    private static function toArrays($value)
    {
        if ($value instanceof stdClass) {
            $fields = get_object_vars($value);
            if (count($fields) === 0) {
                return $value;
            }
            return array_map(array('ConfigStorage', 'toArrays'), $fields);
        }
        if (is_array($value)) {
            return array_map(array('ConfigStorage', 'toArrays'), $value);
        }
        return $value;
    }

    /**
     * Keys that have a document: declared keys, or for a key pattern the
     * matching file names in the location's folder, in key order.
     */
    public function storedKeys($options = array())
    {
        if ($this->keyPattern === null) {
            $out = array();
            foreach ($this->keys as $key) {
                if ($this->read($key, $options) !== null) {
                    $out[] = $key;
                }
            }
            return $out;
        }
        $parts = explode('{key}', $this->location, 2);
        $before = $parts[0];
        $after = isset($parts[1]) ? $parts[1] : '';
        // through pathIn, so a linked folder in a site's _config is not listed
        $folder = dirname(StorageResolver::pathIn($this->scopeFor($options), $before . 'x' . $after, $this->context));
        $prefix = substr(basename($before . 'x'), 0, -1);
        if (!is_dir($folder)) {
            return array();
        }
        $keys = array();
        foreach (scandir($folder) as $name) {
            if (strlen($name) <= strlen($prefix) + strlen($after) ||
                ($prefix !== '' && strpos($name, $prefix) !== 0) ||
                ($after !== '' && substr($name, -strlen($after)) !== $after)) {
                continue;
            }
            $key = substr($name, strlen($prefix), strlen($name) - strlen($prefix) - strlen($after));
            if ($this->isKey($key)) {
                $keys[] = $key;
            }
        }
        sort($keys, SORT_STRING);
        return $keys;
    }

    /**
     * The stored document for $key, upgraded to this entity's version: an
     * array, array() when it does not parse, null when there is none.
     */
    public function read($key, $options = array())
    {
        $doc = $this->raw($key, $options);
        return $doc === null ? null : $this->upgraded($key, $doc);
    }

    // the document as the file has it
    private function raw($key, $options = array())
    {
        $file = $this->pathFor($key, $options);
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if (!is_string($raw)) {
            return null;
        }
        $decoded = self::toArrays(json_decode($raw, false));
        return is_array($decoded) ? $decoded : array();
    }

    // write inside the lock; the path is worked out there too, so it is the
    // folder as the lock holder sees it
    private function store($key, $value, $options)
    {
        list($stored, $contents) = $this->prepare($key, $value, $options);
        self::writeFileAtomic(
            $this->pathFor($key, $options),
            $contents,
            $this->secret ? 0600 : null,
            $this->directoryMode($options)
        );
        self::pageCacheChanged();
        return $stored;
    }

    public function write($key, $value, $options = array())
    {
        $this->pathFor($key, $options);
        return $this->locked($this->scopeFor($options), function () use ($key, $value, $options) {
            return $this->store($key, $value, $options);
        });
    }

    /**
     * Load the document, pass it to $change (null when there is none) and
     * save what $change returns, all inside the lock. Use this for any
     * change to part of a document.
     *
     * @param string $key
     * @param callable $change function ($current) returning the next document
     * @param array $options array('scope' => ...)
     * @return mixed the saved document
     */
    public function update($key, $change, $options = array())
    {
        $this->pathFor($key, $options);
        return $this->locked($this->scopeFor($options), function () use ($key, $change, $options) {
            $next = call_user_func($change, $this->read($key, $options));
            return $this->store($key, $next === null ? array() : $next, $options);
        });
    }

    public function remove($key, $options = array())
    {
        $this->pathFor($key, $options);
        $this->locked($this->scopeFor($options), function () use ($key, $options) {
            $file = $this->pathFor($key, $options);
            $existed = is_file($file);
            if ($existed && !@unlink($file) && is_file($file)) {
                throw new RuntimeException('Unable to delete ' . basename($file));
            }
            if ($existed && class_exists('HAXCMSPluginTrace', false)) {
                HAXCMSPluginTrace::file('delete', $file);
            }
            if ($existed) {
                self::pageCacheChanged();
            }
        });
    }

    // site and siteData writes take the site lock; system and user writes
    // take the system lock
    private function locked($scope, $work)
    {
        $options = array();
        if (isset($this->context['systemDirectory'])) {
            $options['systemDirectory'] = $this->context['systemDirectory'];
        }
        if (isset($this->context['lockTimeoutMs'])) {
            $options['timeoutMs'] = $this->context['lockTimeoutMs'];
        }
        if ($scope === 'site' || $scope === 'siteData') {
            return SiteWriteLock::transaction(
                isset($this->context['site']) ? $this->context['site'] : null,
                $work,
                $options
            );
        }
        return SiteWriteLock::systemTransaction($work, $options);
    }

    /**
     * JSON with a two-space indent and one trailing newline (the bytes
     * haxcms-nodejs writes with JSON.stringify(value, null, 2)).
     */
    public static function serialize($value)
    {
        if ($value === array() || $value === null) {
            return "{}\n";
        }
        $json = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
        if (!is_string($json)) {
            throw new ConfigStorageException('encode-failed', 'Unable to encode the config document');
        }
        // PHP indents with four spaces; Node with two
        $json = preg_replace_callback('/^( +)/m', function ($m) {
            return str_repeat(' ', intdiv(strlen($m[1]), 2));
        }, $json);
        return $json . "\n";
    }

    /**
     * Atomic write: a temp file in the same folder, flushed and renamed over
     * the target. A failure leaves the previous file and no temp file.
     * $mode is set on the temp file before anything is written to it;
     * $directoryMode is the mode for folders this write has to make.
     */
    /** A config entity changed: pages rendered from it render fresh (lib/PageCache.php). */
    private static function pageCacheChanged()
    {
        if (class_exists('HAXCMSPageCache', false)) {
            HAXCMSPageCache::changed();
        }
    }

    public static function writeFileAtomic($target, $contents, $mode = null, $directoryMode = 0755)
    {
        $directory = dirname($target);
        if (!is_dir($directory) && !@mkdir($directory, $directoryMode, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create ' . basename($directory));
        }
        $temp = $directory . '/.' . basename($target) . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $handle = @fopen($temp, 'xb');
        if ($handle === false) {
            throw new RuntimeException('Unable to write ' . basename($target));
        }
        $ok = $mode === null || @chmod($temp, $mode);
        $ok = $ok && @fwrite($handle, $contents) === strlen($contents) && @fflush($handle) !== false;
        if ($ok && function_exists('fsync')) {
            @fsync($handle);
        }
        @fclose($handle);
        if (!$ok || !@rename($temp, $target)) {
            @unlink($temp);
            throw new RuntimeException('Unable to write ' . basename($target));
        }
        if (class_exists('HAXCMSPluginTrace', false)) {
            HAXCMSPluginTrace::file('write', $target);
        }
    }

    // EntityStorage interface: entities carry array(<primaryKey> => key, 'value' => ...)

    private function toEntity($key, $value)
    {
        return new ConfigEntity($this->definition, array($this->primaryKey => (string) $key, 'value' => $value));
    }

    public function load($key, $options = array())
    {
        $value = $this->read($key, $options);
        return $value === null ? null : $this->toEntity($key, $value);
    }

    public function list($filters = array())
    {
        $options = is_array($filters) && isset($filters['scope']) ? array('scope' => $filters['scope']) : array();
        $entities = array();
        foreach ($this->storedKeys($options) as $key) {
            $entities[] = $this->toEntity($key, $this->read($key, $options));
        }
        return $entities;
    }

    public function save($entity, $options = array())
    {
        $value = $entity->get('value');
        return $this->write($entity->get($this->primaryKey), $value === null ? array() : $value, $options);
    }

    public function delete($key, $options = array())
    {
        $this->remove($key, $options);
    }
}
