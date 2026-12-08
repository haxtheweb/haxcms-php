<?php
/**
 * Read-only entity adapters (haxtheweb/issues#3055): theme, skeleton, site,
 * item and system. Each is a thin wrapper over the code that already lists
 * these things for their own routes; nothing moves and nothing is written.
 * Mirrors haxcms-nodejs src/lib/ReadOnlyStorage.js. load($key) answers one
 * record or null; list() answers every record; save() and delete() refuse
 * with code "read-only".
 */
include_once dirname(__FILE__) . '/EntityQuery.php';
include_once dirname(__FILE__) . '/EntityStorage.php';
include_once dirname(__FILE__) . '/EntityDefinition.php';
include_once dirname(__FILE__) . '/Entity.php';

class ReadOnlyStorageException extends RuntimeException
{
    public $errorCode = 'read-only';

    public function __construct($type)
    {
        parent::__construct('"' . $type . '" entities are read-only');
    }
}

/**
 * A record served by a read-only adapter.
 */
class ReadOnlyEntity extends Entity
{
}

abstract class ReadOnlyStorage implements EntityStorage
{
    protected $definition;
    protected $context;

    public function __construct(EntityDefinition $definition, $context = array())
    {
        $this->definition = $definition;
        $this->context = is_array($context) ? $context : array();
    }

    // records as associative arrays; subclasses implement
    abstract protected function records();

    // the existing route code lives on Operations
    protected function operations()
    {
        if (isset($this->context['operations']) && is_object($this->context['operations'])) {
            return $this->context['operations'];
        }
        if (!class_exists('Operations')) {
            include_once dirname(__FILE__) . '/Operations.php';
        }
        return new Operations();
    }

    protected static function toArray($value)
    {
        return json_decode(json_encode($value), true);
    }

    protected function keyOf($record)
    {
        $primaryKey = $this->definition->getPrimaryKey();
        return is_array($record) && isset($record[$primaryKey]) ? $record[$primaryKey] : null;
    }

    public function list($filters = array())
    {
        $entities = array();
        foreach ($this->records() as $record) {
            $entities[] = new ReadOnlyEntity($this->definition, $record);
        }
        return $entities;
    }

    /**
     * @param string $key
     * @return Entity|null one record, or null when there is none
     */
    public function load($key)
    {
        foreach ($this->records() as $record) {
            if ($this->keyOf($record) === $key) {
                return new ReadOnlyEntity($this->definition, $record);
            }
        }
        return null;
    }

    public function save($entity)
    {
        throw new ReadOnlyStorageException($this->definition->getType());
    }

    public function delete($key)
    {
        throw new ReadOnlyStorageException($this->definition->getType());
    }
}

// theme: the themes /system/api/v1/themes lists, each with its enabled flag
class ThemeStorage extends ReadOnlyStorage
{
    protected function records()
    {
        return self::toArray($this->operations()->themeEntityRecords());
    }
}

// skeleton: the skeletons /system/api/v1/skeletons lists, keyed by name
class SkeletonStorage extends ReadOnlyStorage
{
    protected function records()
    {
        return self::toArray($this->operations()->skeletonEntityRecords());
    }
}

// site: the records /system/api/v1/sites lists, keyed by machine name
class SiteStorage extends ReadOnlyStorage
{
    protected function keyOf($record)
    {
        return isset($record['metadata']['site']['name']) ? $record['metadata']['site']['name'] : null;
    }

    protected function records()
    {
        return self::toArray($this->operations()->siteEntityRecords());
    }

    /**
     * @param string $key
     * @return Entity|null one record, or null when there is none
     */
    public function load($key)
    {
        // the folder is the machine name; never let a key leave the sites folder
        if (!is_string($key) || $key === '' || $key !== basename($key) || $key[0] === '.') {
            return null;
        }
        $record = self::toArray($this->operations()->siteEntityRecord($key));
        if (is_array($record) && $this->keyOf($record) === $key) {
            return new ReadOnlyEntity($this->definition, $record);
        }
        return parent::load($key);
    }
}

// item: the pages in one site's site.json; load takes an id or a slug
class ItemStorage extends ReadOnlyStorage
{
    protected function records()
    {
        $site = isset($this->context['site']) ? $this->context['site'] : null;
        if (is_object($site) && isset($site->manifest) && isset($site->manifest->items) && is_array($site->manifest->items)) {
            return self::toArray($site->manifest->items);
        }
        if (is_array($site) && isset($site['manifest']['items']) && is_array($site['manifest']['items'])) {
            return self::toArray($site['manifest']['items']);
        }
        return array();
    }

    /**
     * @param string $key
     * @return Entity|null one record, or null when there is none
     */
    public function load($key)
    {
        $records = $this->records();
        foreach (array('id', 'slug') as $field) {
            foreach ($records as $record) {
                if (isset($record[$field]) && $record[$field] === $key) {
                    return new ReadOnlyEntity($this->definition, $record);
                }
            }
        }
        return null;
    }

    /**
     * The shared list query (EntityQuery.php), the same one regions and
     * templates use.
     *
     * @return array array('items' => array, 'total' => int)
     */
    public function query($query = array())
    {
        return EntityQuery::records($this->records(), $query, EntityQuery::fieldsOfDefinition($this->definition));
    }
}

// system: one record describing this HAXcms install; never config.json,
// salts, keys or paths
class SystemStorage extends ReadOnlyStorage
{
    protected function records()
    {
        $haxcms = isset($this->context['haxcms']) ? $this->context['haxcms'] : (isset($GLOBALS['HAXCMS']) ? $GLOBALS['HAXCMS'] : null);
        $version = is_object($haxcms) && method_exists($haxcms, 'getHAXCMSVersion') ? $haxcms->getHAXCMSVersion() : '';
        return array(array('name' => 'haxcms', 'backend' => 'php', 'version' => (string) $version));
    }
}

class ReadOnlyStorageRegistry
{
    const ADAPTERS = array(
        'theme' => 'ThemeStorage',
        'skeleton' => 'SkeletonStorage',
        'site' => 'SiteStorage',
        'item' => 'ItemStorage',
        'system' => 'SystemStorage',
    );

    /**
     * Register the read-only adapter for every enabled read-only type.
     * $context: array('site' => ..., 'operations' => ..., 'haxcms' => ...)
     */
    public static function registerOn(EntityRegistry $registry, $context = array())
    {
        $registered = array();
        foreach ($registry->getDefinitions() as $definition) {
            $type = $definition->getType();
            $storage = $definition->getStorageBlock();
            if (!isset(self::ADAPTERS[$type]) || empty($storage['enabled'])) {
                continue;
            }
            if ($type === 'item' && empty($context['site'])) {
                continue;
            }
            $class = self::ADAPTERS[$type];
            $adapter = new $class($definition, $context);
            $registry->registerStorage($type, $adapter);
            $registered[] = $adapter;
        }
        return $registered;
    }
}
