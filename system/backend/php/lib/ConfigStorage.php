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
 * - secret entities are written 0600;
 * - site and siteData scope writes run inside the site write lock.
 */
include_once dirname(__FILE__) . '/EntityStorage.php';
include_once dirname(__FILE__) . '/EntityDefinition.php';
include_once dirname(__FILE__) . '/Entity.php';
include_once dirname(__FILE__) . '/StorageResolver.php';
include_once dirname(__FILE__) . '/SiteWriteLock.php';

class ConfigStorageException extends RuntimeException
{
    public $errorCode;

    public function __construct($errorCode, $message = '')
    {
        parent::__construct($message !== '' ? $message : $errorCode);
        $this->errorCode = $errorCode;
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
        return $this->directory($options) . '/' . str_replace('{key}', $key, $this->location);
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
        $relativeFolder = dirname($before . 'x');
        $folder = $this->directory($options) . ($relativeFolder === '.' ? '' : '/' . $relativeFolder);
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
     * The stored document for $key: an array, array() when it does not
     * parse, null when there is none.
     */
    public function read($key, $options = array())
    {
        $file = $this->pathFor($key, $options);
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if (!is_string($raw)) {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : array();
    }

    public function write($key, $value, $options = array())
    {
        $file = $this->pathFor($key, $options);
        $contents = self::serialize($value);
        $secret = $this->secret;
        $this->locked($this->scopeFor($options), function () use ($file, $contents, $secret) {
            ConfigStorage::writeFileAtomic($file, $contents, $secret ? 0600 : null);
        });
        return $value;
    }

    public function remove($key, $options = array())
    {
        $file = $this->pathFor($key, $options);
        $this->locked($this->scopeFor($options), function () use ($file) {
            if (is_file($file) && !@unlink($file) && is_file($file)) {
                throw new RuntimeException('Unable to delete ' . basename($file));
            }
        });
    }

    // site and siteData writes take the site lock; system and user don't
    private function locked($scope, $work)
    {
        if ($scope === 'site' || $scope === 'siteData') {
            $options = array();
            if (isset($this->context['systemDirectory'])) {
                $options['systemDirectory'] = $this->context['systemDirectory'];
            }
            if (isset($this->context['lockTimeoutMs'])) {
                $options['timeoutMs'] = $this->context['lockTimeoutMs'];
            }
            return SiteWriteLock::transaction(
                isset($this->context['site']) ? $this->context['site'] : null,
                $work,
                $options
            );
        }
        return call_user_func($work);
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
        $json = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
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
     */
    public static function writeFileAtomic($target, $contents, $mode = null)
    {
        $directory = dirname($target);
        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create ' . basename($directory));
        }
        $temp = $directory . '/.' . basename($target) . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $handle = @fopen($temp, 'xb');
        if ($handle === false) {
            throw new RuntimeException('Unable to write ' . basename($target));
        }
        $ok = @fwrite($handle, $contents) === strlen($contents) && @fflush($handle) !== false;
        if ($ok && function_exists('fsync')) {
            @fsync($handle);
        }
        @fclose($handle);
        if ($ok && $mode !== null) {
            $ok = @chmod($temp, $mode);
        }
        if (!$ok || !@rename($temp, $target)) {
            @unlink($temp);
            throw new RuntimeException('Unable to write ' . basename($target));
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
