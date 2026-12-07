<?php
/**
 * Config entities (CMI): one JSON document per declared key, stored at the
 * entity's storage.location under the folder its scope resolves to
 * (haxtheweb/issues#3447, #3467). Mirrors haxcms-nodejs
 * src/lib/ConfigStorage.js. Spec and conformance cases:
 * https://github.com/haxtheweb/json-outline-schema/blob/master/ENTITIES.md#config-entities-storagetype-config
 *
 * Invariants:
 * - keys are declared in entities.yaml (storage.keys); any other key is
 *   refused, so a key can never be a path;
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
        $this->secret = isset($storage['secret']) && $storage['secret'] === true;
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

    public function directory()
    {
        $resolved = StorageResolver::resolve($this->scope, $this->context);
        return $resolved['directory'];
    }

    public function pathFor($key)
    {
        $key = (string) $key;
        if (!in_array($key, $this->keys, true)) {
            throw new ConfigStorageException('unknown-key', '"' . $key . '" is not a declared key');
        }
        return $this->directory() . '/' . str_replace('{key}', $key, $this->location);
    }

    /**
     * The stored document for $key: an array, array() when it does not
     * parse, null when there is none.
     */
    public function read($key)
    {
        $file = $this->pathFor($key);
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

    public function write($key, $value)
    {
        $file = $this->pathFor($key);
        $contents = self::serialize($value);
        $secret = $this->secret;
        $this->locked(function () use ($file, $contents, $secret) {
            ConfigStorage::writeFileAtomic($file, $contents, $secret ? 0600 : null);
        });
        return $value;
    }

    public function remove($key)
    {
        $file = $this->pathFor($key);
        $this->locked(function () use ($file) {
            if (is_file($file) && !@unlink($file) && is_file($file)) {
                throw new RuntimeException('Unable to delete ' . basename($file));
            }
        });
    }

    // site and siteData writes take the site lock; system and user don't
    private function locked($work)
    {
        if ($this->scope === 'site' || $this->scope === 'siteData') {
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

    // EntityStorage interface: entities carry key and value

    public function load($key)
    {
        $value = $this->read($key);
        return $value === null
            ? null
            : new ConfigEntity($this->definition, array('key' => (string) $key, 'value' => $value));
    }

    public function list($filters = array())
    {
        $entities = array();
        foreach ($this->keys as $key) {
            $value = $this->read($key);
            if ($value !== null) {
                $entities[] = new ConfigEntity($this->definition, array('key' => $key, 'value' => $value));
            }
        }
        return $entities;
    }

    public function save($entity)
    {
        $value = $entity->get('value');
        return $this->write($entity->get('key'), $value === null ? array() : $value);
    }

    public function delete($key)
    {
        $this->remove($key);
    }
}
