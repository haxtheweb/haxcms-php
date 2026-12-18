<?php
/**
 * JOS index entities (storage.type: jos.index; haxtheweb/issues#3055 Phase
 * 3): regions and templates, JSON Outline Schema items kept outside
 * site.json as an index at <scope>/entities/<type>s.json plus one HTML file
 * per item at storage.location. Mirrors haxcms-nodejs
 * src/lib/JosIndexStorage.js. Spec and conformance cases:
 * https://github.com/haxtheweb/json-outline-schema/blob/master/ENTITIES.md#jos-index-entities-storagetype-josindex
 *
 * Invariants:
 * - an id is a key (^[A-Za-z0-9][A-Za-z0-9_-]{0,127}$), so it can never be a
 *   path; storage sets every location from the id, never from the caller or
 *   from what an index file says;
 * - a record is checked before anything is written (fields, title, order,
 *   metadata under the config document rules and storage.valueSchema,
 *   content size); a refused record writes nothing;
 * - content is sanitized by the same code that sanitizes page content;
 * - every path goes through StorageResolver::pathIn, so a link inside a
 *   site's _config is never read or written through, and nothing private
 *   lands in the site;
 * - a save writes the HTML, then the index, inside the scope's write lock;
 *   a failed save puts back the HTML it was replacing, or removes the new
 *   one, so both files are as they were;
 * - a type that carries files (CARRIES_FILES: templates) keeps them in
 *   <location without .html>.files/ beside its HTML: metadata.files is
 *   written only by setCarriedFiles (TemplateFiles.php), a save keeps the
 *   stored list whatever it sends, and the folder goes with the record.
 * - the index is written atomically, like a config document (two-space
 *   JSON, one trailing newline), so both backends write the same bytes.
 */
include_once dirname(__FILE__) . '/EntityStorage.php';
include_once dirname(__FILE__) . '/EntityDefinition.php';
include_once dirname(__FILE__) . '/Entity.php';
include_once dirname(__FILE__) . '/StorageResolver.php';
include_once dirname(__FILE__) . '/SiteWriteLock.php';
include_once dirname(__FILE__) . '/ConfigDocument.php';
include_once dirname(__FILE__) . '/ConfigStorage.php';
include_once dirname(__FILE__) . '/EntityQuery.php';
include_once dirname(__FILE__) . '/SanitizeContent.php';

class JosIndexStorageException extends RuntimeException
{
    public $errorCode;
    public $status = 400;

    public function __construct($errorCode, $message = '')
    {
        parent::__construct($message !== '' ? $message : $errorCode);
        $this->errorCode = $errorCode;
        $this->status = $errorCode === 'key-exists' ? 409 : ($errorCode === 'content-too-large' ? 413 : 400);
    }
}

class JosIndexEntity extends Entity
{
}

class JosIndexStorage implements EntityStorage
{
    const KEY = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,127}$/';
    const TITLE_MAX = 200;
    const CONTENT_MAX_BYTES = 1048576;
    // the types whose records carry copies of the site files they use
    // (haxtheweb/issues#3499, TemplateFiles.php)
    const CARRIES_FILES = array('template');
    private static $fields = array('id', 'title', 'order', 'metadata', 'content');

    public $primaryKey;
    private $definition;
    private $context;
    private $type;
    private $scope;
    private $scopes;
    private $location;
    private $valueSchema;
    private $indexLocation;
    private $carriesFiles;
    // a seam for the fault-injection cases: called instead of the index write
    public $indexWriter = null;

    /**
     * @param EntityDefinition $definition a jos.index entity's definition
     * @param array $context array('site' => ..., 'systemDirectory' => ..., 'lockTimeoutMs' => ...)
     */
    public function __construct(EntityDefinition $definition, $context = array())
    {
        $this->definition = $definition;
        $this->context = is_array($context) ? $context : array();
        $storage = $definition->getStorageBlock();
        $this->type = $definition->getType();
        $this->scope = isset($storage['scope']) ? (string) $storage['scope'] : $definition->getScope();
        $this->scopes = isset($storage['scopes']) && is_array($storage['scopes'])
            ? array_map('strval', $storage['scopes'])
            : array($this->scope);
        $this->location = isset($storage['location']) ? (string) $storage['location'] : '';
        $this->valueSchema = isset($storage['valueSchema']) && is_array($storage['valueSchema']) ? $storage['valueSchema'] : null;
        $primaryKey = $definition->getPrimaryKey();
        $this->primaryKey = is_string($primaryKey) && $primaryKey !== '' ? $primaryKey : 'id';
        $this->indexLocation = 'entities/' . $this->type . 's.json';
        $this->carriesFiles = in_array($this->type, self::CARRIES_FILES, true);
    }

    /** where a record's carried files are kept (types that carry files) */
    public function filesPath($scope, $id)
    {
        return preg_replace('/\.html$/', '', $this->contentPath($scope, $id)) . '.files';
    }

    // the files a stored item's metadata lists, or null
    private static function storedFiles($item)
    {
        $metadata = isset($item['metadata']) ? $item['metadata'] : null;
        if ($metadata instanceof stdClass) {
            $metadata = get_object_vars($metadata);
        }
        return is_array($metadata) && isset($metadata['files']) && is_array($metadata['files']) && count($metadata['files']) > 0
            ? $metadata['files']
            : null;
    }

    /**
     * Set the files a record carries (metadata.files), inside the scope's
     * write lock; $work() runs first in the lock and its result is the list.
     *
     * @return array|null the list, or null when there's no record
     */
    public function setCarriedFiles($scope, $id, $work)
    {
        return $this->locked($scope, function () use ($scope, $id, $work) {
            $items = $this->readIndex($scope);
            $at = -1;
            foreach ($items as $index => $item) {
                if ($item['id'] === $id) {
                    $at = $index;
                    break;
                }
            }
            if ($at === -1) {
                return null;
            }
            $files = $work();
            $metadata = $items[$at]['metadata'];
            $metadata = $metadata instanceof stdClass ? get_object_vars($metadata) : (is_array($metadata) ? $metadata : array());
            if (count($files) > 0) {
                $metadata['files'] = $files;
            } else {
                unset($metadata['files']);
            }
            $items[$at] = $this->entry(array_merge($items[$at], array('metadata' => self::metadataValue($metadata))));
            $this->writeIndex($scope, $items);
            return $files;
        });
    }

    /**
     * Register a JosIndexStorage for every enabled jos.index entity.
     */
    public static function registerOn(EntityRegistry $registry, $context = array())
    {
        $registered = array();
        foreach ($registry->getDefinitions() as $definition) {
            $storage = $definition->getStorageBlock();
            if (!isset($storage['type']) || $storage['type'] !== 'jos.index' || empty($storage['enabled'])) {
                continue;
            }
            $adapter = new JosIndexStorage($definition, array_merge(array('site' => $registry->getSite()), $context));
            $registry->registerStorage($definition->getType(), $adapter);
            $registered[] = $adapter;
        }
        return $registered;
    }

    public function isKey($key)
    {
        return is_string($key) && preg_match(self::KEY, $key) === 1;
    }

    public function scopeFor($options = array())
    {
        $scope = is_array($options) && isset($options['scope']) && $options['scope'] !== ''
            ? (string) $options['scope']
            : $this->scope;
        if (!in_array($scope, $this->scopes, true)) {
            throw new JosIndexStorageException(
                'scope-not-allowed',
                '"' . $this->type . '" is not stored at scope "' . $scope . '"'
            );
        }
        return $scope;
    }

    public function locationOf($id)
    {
        return str_replace('{key}', $id, $this->location);
    }

    private function indexPath($scope)
    {
        return StorageResolver::pathIn($scope, $this->indexLocation, $this->context);
    }

    private function contentPath($scope, $id)
    {
        return StorageResolver::pathIn($scope, $this->locationOf($id), $this->context);
    }

    private function directoryMode($scope)
    {
        $resolved = StorageResolver::resolve($scope, $this->context);
        return $resolved['public'] ? 0755 : 0700;
    }

    private static function isObject($value)
    {
        $kind = ConfigDocument::kindOf($value);
        return $kind === 'object' || $kind === 'empty';
    }

    // a decoded JSON value as arrays, except that an empty object stays an
    // object, so {} is written back as {} and never as []
    private static function toArrays($value)
    {
        if ($value instanceof stdClass) {
            $fields = get_object_vars($value);
            if (count($fields) === 0) {
                return $value;
            }
            return array_map(array('JosIndexStorage', 'toArrays'), $fields);
        }
        if (is_array($value)) {
            return array_map(array('JosIndexStorage', 'toArrays'), $value);
        }
        return $value;
    }

    // metadata ready to write: an empty one is an object
    private static function metadataValue($metadata)
    {
        if ($metadata === null || $metadata === array()) {
            return new stdClass();
        }
        return $metadata;
    }

    private static function wholeOrNull($value)
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value) && floor($value) === $value && abs($value) < 1e15) {
            return (int) $value;
        }
        return null;
    }

    // an index item in its fixed field order
    private function entry($item)
    {
        $order = isset($item['order']) ? self::wholeOrNull($item['order']) : null;
        $metadata = isset($item['metadata']) && self::isObject($item['metadata']) ? $item['metadata'] : null;
        return array(
            'id' => $item['id'],
            'title' => isset($item['title']) && is_string($item['title']) ? $item['title'] : '',
            'location' => $this->locationOf($item['id']),
            'order' => $order !== null && $order >= 0 ? $order : 0,
            'metadata' => self::metadataValue($metadata),
        );
    }

    /**
     * The index items, cleaned: unreadable files read as empty, items whose
     * id is not a key are skipped, every location is the one storage sets.
     */
    public function readIndex($scope)
    {
        $file = $this->indexPath($scope);
        if (!file_exists($file)) {
            return array();
        }
        $text = @file_get_contents($file);
        if (!is_string($text)) {
            throw new RuntimeException('Unable to read ' . basename($file));
        }
        $parsed = json_decode($text, false);
        if (!($parsed instanceof stdClass) || !isset($parsed->items) || !is_array($parsed->items)) {
            return array();
        }
        $seen = array();
        $items = array();
        foreach ($parsed->items as $raw) {
            if (!($raw instanceof stdClass)) {
                continue;
            }
            $item = self::toArrays($raw);
            if ($item instanceof stdClass) {
                continue;
            }
            if (!isset($item['id']) || !$this->isKey($item['id']) || isset($seen[$item['id']])) {
                continue;
            }
            $seen[$item['id']] = true;
            $items[] = $this->entry($item);
        }
        return $items;
    }

    // the record checked; throws the refusal. Nothing is written before this.
    private function check($record)
    {
        if (!is_array($record) || (count($record) > 0 && array_is_list($record))) {
            throw new JosIndexStorageException('invalid-document', 'a record is an object');
        }
        if (array_key_exists('id', $record) && $record['id'] !== null && !$this->isKey($record['id'])) {
            throw new JosIndexStorageException(
                'unknown-key',
                '"' . (is_scalar($record['id']) ? (string) $record['id'] : '') . '" is not an accepted id'
            );
        }
        foreach (array_keys($record) as $field) {
            if (!in_array((string) $field, self::$fields, true)) {
                throw new JosIndexStorageException('invalid-document', '"' . $field . '" is not a field of a ' . $this->type);
            }
        }
        $title = isset($record['title']) ? $record['title'] : null;
        $length = is_string($title) ? mb_strlen($title, 'UTF-8') : 0;
        if ($length < 1 || $length > self::TITLE_MAX) {
            throw new JosIndexStorageException('invalid-document', 'title is text of 1 to ' . self::TITLE_MAX . ' characters');
        }
        if (array_key_exists('order', $record)) {
            $order = self::wholeOrNull($record['order']);
            if ($order === null || $order < 0) {
                throw new JosIndexStorageException('invalid-document', 'order is a whole number from 0');
            }
        }
        $metadata = array_key_exists('metadata', $record) ? $record['metadata'] : array();
        if ($metadata instanceof stdClass) {
            $metadata = self::toArrays($metadata);
            if ($metadata instanceof stdClass) {
                $metadata = array();
            }
        }
        $problem = ConfigDocument::shapeProblem($metadata);
        if ($problem === null && $this->valueSchema !== null) {
            $problem = ConfigDocument::schemaProblem($this->valueSchema, $metadata, 'metadata', array());
        }
        if ($problem !== null) {
            throw new JosIndexStorageException('invalid-document', $problem);
        }
        if (array_key_exists('content', $record) && !is_string($record['content'])) {
            throw new JosIndexStorageException('invalid-document', 'content is text');
        }
        if (isset($record['content']) && strlen($record['content']) > self::CONTENT_MAX_BYTES) {
            throw new JosIndexStorageException('content-too-large', 'content is at most ' . self::CONTENT_MAX_BYTES . ' bytes');
        }
        return $metadata;
    }

    public function writeIndex($scope, $items)
    {
        if (is_callable($this->indexWriter)) {
            call_user_func($this->indexWriter, $scope, $items);
            return;
        }
        ConfigStorage::writeFileAtomic(
            $this->indexPath($scope),
            ConfigStorage::serialize(array('items' => $items)),
            null,
            $this->directoryMode($scope)
        );
    }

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

    private static function uuid4()
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' .
            substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
    }

    /**
     * Save a record. Without an id it is a new record named <type>-<uuid>.
     * With $options['create'] it only adds: an id already in the index is
     * refused (key-exists), checked inside the lock.
     *
     * @return array the record as stored
     */
    public function put($record, $options = array())
    {
        $scope = $this->scopeFor($options);
        $metadata = $this->check($record);
        $id = isset($record['id']) ? $record['id'] : $this->type . '-' . self::uuid4();
        $content = SanitizeContent::sanitizeHTMLForStorage(isset($record['content']) ? $record['content'] : '');
        if (!is_string($content)) {
            $content = '';
        }
        $order = isset($record['order']) ? self::wholeOrNull($record['order']) : 0;
        $create = is_array($options) && isset($options['create']) && $options['create'] === true;
        $saved = $this->locked($scope, function () use ($scope, $id, $record, $metadata, $content, $order, $create) {
            $items = $this->readIndex($scope);
            $next = $this->entry(array(
                'id' => $id,
                'title' => $record['title'],
                'order' => $order,
                'metadata' => $metadata === array() ? new stdClass() : $metadata,
            ));
            $at = -1;
            foreach ($items as $index => $item) {
                if ($item['id'] === $id) {
                    $at = $index;
                    break;
                }
            }
            if ($at !== -1 && $create) {
                throw new JosIndexStorageException('key-exists', '"' . $id . '" is already a ' . $this->type);
            }
            if ($this->carriesFiles) {
                // the stored list stays: only setCarriedFiles writes it
                $stored = $at === -1 ? null : self::storedFiles($items[$at]);
                $kept = $next['metadata'] instanceof stdClass ? get_object_vars($next['metadata']) : $next['metadata'];
                if ($stored !== null) {
                    $kept['files'] = $stored;
                } else {
                    unset($kept['files']);
                }
                $next['metadata'] = self::metadataValue($kept);
            }
            if ($at === -1) {
                $items[] = $next;
            } else {
                $items[$at] = $next;
            }
            $file = $this->contentPath($scope, $id);
            $directory = dirname($file);
            if (!is_dir($directory) && !@mkdir($directory, $this->directoryMode($scope), true) && !is_dir($directory)) {
                throw new RuntimeException('Unable to create ' . basename($directory));
            }
            // the file being replaced is kept aside until the index is written
            $backup = null;
            if (file_exists($file)) {
                $backup = $directory . '/.' . basename($file) . '.' . bin2hex(random_bytes(6)) . '.bak';
                if (!@rename($file, $backup)) {
                    throw new RuntimeException('Unable to replace ' . basename($file));
                }
            }
            try {
                ConfigStorage::writeFileAtomic($file, $content, null, $this->directoryMode($scope));
                $this->writeIndex($scope, $items);
            } catch (Throwable $e) {
                if ($backup !== null) {
                    @rename($backup, $file);
                    $backup = null;
                } else {
                    @unlink($file);
                }
                throw $e;
            }
            if ($backup !== null) {
                @unlink($backup);
            }
            $next['content'] = $content;
            return $next;
        });
        // a site-scope record shows on the site's pages (region records), so
        // the framing cuts and simple-img variants its content asks for are
        // made like a page save makes them (haxtheweb/issues#3408); best
        // effort, after the write, never failing it
        $this->cutImages($scope, $content);
        return $saved;
    }

    /** PageImageCuts::cut for a record written at site scope (the site's _config) */
    private function cutImages($scope, $content)
    {
        if ($scope !== 'site' || !is_string($content) || $content === '') {
            return;
        }
        try {
            $siteDirectory = StorageResolver::siteDirectoryOf(isset($this->context['site']) ? $this->context['site'] : null);
            if ($siteDirectory === '') {
                return;
            }
            include_once dirname(__FILE__) . '/PageImageCuts.php';
            PageImageCuts::cut($siteDirectory, $content);
        } catch (Throwable $e) {
            // never fail a write over a cut
        }
    }

    /**
     * @return array|null the record with its content, or null
     */
    public function get($id, $options = array())
    {
        $scope = $this->scopeFor($options);
        if (!$this->isKey($id)) {
            throw new JosIndexStorageException('unknown-key', '"' . (is_scalar($id) ? (string) $id : '') . '" is not an accepted id');
        }
        foreach ($this->readIndex($scope) as $item) {
            if ($item['id'] === $id) {
                $file = $this->contentPath($scope, $id);
                $content = '';
                if (file_exists($file)) {
                    $read = @file_get_contents($file);
                    if (!is_string($read)) {
                        throw new RuntimeException('Unable to read ' . basename($file));
                    }
                    $content = $read;
                }
                $item['content'] = $content;
                return $item;
            }
        }
        return null;
    }

    /**
     * Take the item out of the index, then remove its file.
     */
    public function remove($id, $options = array())
    {
        $scope = $this->scopeFor($options);
        if (!$this->isKey($id)) {
            throw new JosIndexStorageException('unknown-key', '"' . (is_scalar($id) ? (string) $id : '') . '" is not an accepted id');
        }
        $this->locked($scope, function () use ($scope, $id) {
            $items = $this->readIndex($scope);
            $kept = array();
            foreach ($items as $item) {
                if ($item['id'] !== $id) {
                    $kept[] = $item;
                }
            }
            if (count($kept) === count($items)) {
                return;
            }
            $this->writeIndex($scope, $kept);
            $file = $this->contentPath($scope, $id);
            if (file_exists($file) && !@unlink($file)) {
                throw new RuntimeException('Unable to remove ' . basename($file));
            }
            if ($this->carriesFiles) {
                self::removeTree($this->filesPath($scope, $id));
            }
        });
    }

    /** remove a folder and everything in it; a link is removed, never followed */
    public static function removeTree($path)
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) as $name) {
            if ($name !== '.' && $name !== '..') {
                self::removeTree($path . '/' . $name);
            }
        }
        @rmdir($path);
    }

    /**
     * The shared query over the records (no content).
     *
     * @return array array('items' => array, 'total' => int)
     */
    public function query($query = array(), $options = array())
    {
        return EntityQuery::records(
            $this->readIndex($this->scopeFor($options)),
            $query,
            EntityQuery::fieldsOfDefinition($this->definition)
        );
    }

    // EntityStorage interface

    public function load($key, $options = array())
    {
        $record = $this->get($key, $options);
        return $record === null ? null : new JosIndexEntity($this->definition, $record);
    }

    public function list($filters = array())
    {
        $options = is_array($filters) && isset($filters['scope']) ? array('scope' => $filters['scope']) : array();
        $entities = array();
        foreach ($this->readIndex($this->scopeFor($options)) as $record) {
            $entities[] = new JosIndexEntity($this->definition, $record);
        }
        return $entities;
    }

    public function save($entity, $options = array())
    {
        $record = array();
        foreach (self::$fields as $field) {
            $value = $entity->get($field);
            if ($value !== null) {
                $record[$field] = $value;
            }
        }
        return $this->put($record, $options);
    }

    public function delete($key, $options = array())
    {
        $this->remove($key, $options);
    }
}
