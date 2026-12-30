<?php
/**
 * The answers of /x/api/v1/entities/{type} and /x/api/v1/entities/{type}/{key}
 * for a jos.index type (regions, templates; haxtheweb/issues#3055, #3408,
 * #3052). The site route and the conformance cases (routes.json) both call
 * EntityRecordsRequest::answer, so the cases check the answers the route
 * gives. Mirrors haxcms-nodejs src/lib/entityRecordsRequest.js. Spec:
 * https://github.com/haxtheweb/json-outline-schema/blob/master/ENTITIES.md#routes
 *
 * Invariants:
 * - only an enabled, non-secret, non-internal type with enabled jos.index
 *   storage is served; anything else is 404, before any file is touched;
 * - every read and write goes through JosIndexStorage, so ids are keys,
 *   locations come from storage, content is sanitized and writes are locked;
 * - a refusal answers its code; anything unexpected is a fixed 500 message,
 *   so no path or internal detail reaches the caller;
 * - an anonymous caller (request caller "anonymous") only reads, and only at
 *   site scope: the site's public _config, the same records a static host
 *   serves as files. Anything else is 401 sign-in-required, before any file
 *   is touched;
 * - when the host's user scope is one folder for every user
 *   ($context['sharedUserScope'], HAXiam until haxtheweb/issues#2479), the
 *   user scope is refused before anything is read or written, so one
 *   person's records never show up as another's.
 */
include_once dirname(__FILE__) . '/JosIndexStorage.php';
include_once dirname(__FILE__) . '/EntityQuery.php';
include_once dirname(__FILE__) . '/SiteWriteLock.php';

class EntityRecordsRequest
{
    private static $refusals = array(
        'sign-in-required' => 401,
        'invalid-document' => 400,
        'unknown-key' => 400,
        'scope-not-allowed' => 400,
        'unknown-field' => 400,
        'invalid-query' => 400,
        'content-too-large' => 413,
        'key-exists' => 409,
        'site-locked' => 503,
        'system-locked' => 503,
    );

    /** is this type served by the entity record routes? */
    public static function servable($definition)
    {
        if (!($definition instanceof EntityDefinition) || !$definition->isEnabled()) {
            return false;
        }
        $storage = $definition->getStorageBlock();
        return isset($storage['type']) && $storage['type'] === 'jos.index'
            && isset($storage['enabled']) && $storage['enabled'] === true
            && !(isset($storage['secret']) && $storage['secret'] === true)
            && $definition->getAuth() !== 'internal';
    }

    private static function result($status, $data, $extra = array())
    {
        return array_merge(array('status' => $status, 'data' => $data), $extra);
    }

    private static function refusal($code, $message = '')
    {
        $status = self::$refusals[$code];
        return self::result(
            $status,
            array('message' => $message !== '' ? $message : $code, 'reason' => $code),
            $status === 503 ? array('retryAfter' => SiteWriteLock::RETRY_AFTER_SECONDS) : array()
        );
    }

    private static function notFound($message)
    {
        return self::result(404, array('message' => $message));
    }

    /**
     * The record from a request body, decoded without associative arrays
     * (an object is a stdClass): null when it is not an object. A site
     * member is ignored.
     */
    private static function recordFrom($body)
    {
        if (!($body instanceof stdClass)) {
            return null;
        }
        $record = json_decode(json_encode($body), true);
        if (!is_array($record)) {
            return null;
        }
        unset($record['site']);
        return $record;
    }

    // what a plugin that refused the change says
    private static function refused(array $veto)
    {
        return self::result(!empty($veto['status']) ? (int) $veto['status'] : 409, array(
            'message' => $veto['message'],
            'plugin' => isset($veto['plugin']) ? $veto['plugin'] : null,
        ));
    }

    private static function hooksFor($context, $scope)
    {
        return $scope === 'site' && isset($context['recordSave']) && is_callable($context['recordSave'])
            ? $context['recordSave']
            : null;
    }

    // save a record with the entity hooks around it: array('saved' => ...)
    // or array('veto' => ...)
    private static function saveRecord($storage, $type, $record, $options, $context)
    {
        $recordSave = self::hooksFor($context, $options['scope']);
        if ($recordSave === null) {
            return array('saved' => $storage->put($record, $options));
        }
        // a record that would be refused never reaches a plugin
        $metadata = $storage->check($record);
        $hasId = isset($record['id']);
        $previous = $hasId ? $storage->get($record['id'], $options) : null;
        if ($previous !== null && !empty($options['create'])) {
            return array('saved' => $storage->put($record, $options));
        }
        $submitted = array_merge($hasId ? array('id' => $record['id']) : array(), array(
            'title' => $record['title'],
            'order' => isset($record['order']) ? $record['order'] : 0,
            'metadata' => $metadata,
            'content' => isset($record['content']) && is_string($record['content']) ? $record['content'] : '',
        ));
        $save = call_user_func($recordSave, $type, $submitted, $previous);
        if (!empty($save['veto'])) {
            return array('veto' => $save['veto']);
        }
        $content = is_array($save['record']) && isset($save['record']['content']) ? $save['record']['content'] : null;
        if (is_string($content) && $content !== $submitted['content']) {
            $changed = array_merge($record, array('content' => $content));
            try {
                $storage->check($changed);
                $record = $changed;
            } catch (JosIndexStorageException $e) {
                // what a hook made of it can't be stored: the submitted one
                // is saved
            }
        }
        $saved = $storage->put($record, $options);
        call_user_func($save['saved'], $saved);
        return array('saved' => $saved);
    }

    // delete a record with the entity hooks around it; a veto, or null
    private static function removeRecord($storage, $type, $key, $options, $context)
    {
        $recordSave = self::hooksFor($context, $options['scope']);
        $previous = $recordSave !== null ? $storage->get($key, $options) : null;
        if ($previous === null) {
            $storage->remove($key, $options);
            return null;
        }
        $save = call_user_func($recordSave, $type, $previous, null, array('delete' => true));
        if (!empty($save['veto'])) {
            return $save['veto'];
        }
        $storage->remove($key, $options);
        call_user_func($save['saved'], $previous);
        return null;
    }

    /**
     * Answer one entity record request.
     *
     * @param EntityDefinition|null $definition the requested type
     * @param array $request array('method', 'key', 'query', 'body', 'caller'):
     *   key is null for the collection; query is the parsed address query;
     *   body is the JSON body decoded without associative arrays; caller is
     *   "anonymous" for a caller who is not signed in
     * @param array $context array('site', 'systemDirectory', 'lockTimeoutMs',
     *   'sharedUserScope', 'recordSave'): recordSave is
     *   HAXCMSPluginSaves::recordSaveFor for this site and user
     * @return array array('status' => int, 'data' => mixed, 'retryAfter' => int?)
     */
    public static function answer($definition, $request = array(), $context = array())
    {
        if (!self::servable($definition)) {
            return self::notFound('entity type not found');
        }
        $type = $definition->getType();
        $method = strtoupper(isset($request['method']) ? (string) $request['method'] : 'GET');
        $query = isset($request['query']) && is_array($request['query']) ? $request['query'] : array();
        $hasKey = isset($request['key']) && is_string($request['key']) && $request['key'] !== '';
        $key = $hasKey ? $request['key'] : null;
        $body = array_key_exists('body', $request) ? $request['body'] : null;
        $anonymous = isset($request['caller']) && $request['caller'] === 'anonymous';
        if ($anonymous && $method !== 'GET') {
            return self::refusal('sign-in-required', 'sign in to change records');
        }
        if (
            $anonymous &&
            isset($query['scope']) &&
            is_string($query['scope']) &&
            $query['scope'] !== '' &&
            $query['scope'] !== 'site'
        ) {
            return self::refusal('sign-in-required', 'sign in to read this scope');
        }
        $storage = new JosIndexStorage($definition, $context);
        try {
            $scope = $storage->scopeFor(
                isset($query['scope']) && is_string($query['scope']) && $query['scope'] !== ''
                    ? array('scope' => $query['scope'])
                    : array()
            );
            if ($anonymous && $scope !== 'site') {
                return self::refusal('sign-in-required', 'sign in to read this scope');
            }
            if ($scope === 'user' && isset($context['sharedUserScope']) && $context['sharedUserScope'] === true) {
                return self::refusal('scope-not-allowed', 'the user scope is not per user on this host');
            }
            $options = array('scope' => $scope);
            if (!$hasKey && $method === 'GET') {
                $found = $storage->query(EntityQuery::fromRequest($query), $options);
                return self::result(200, array(
                    'type' => $type,
                    'scope' => $scope,
                    'total' => $found['total'],
                    'items' => $found['items'],
                ));
            }
            if (!$hasKey && $method === 'POST') {
                $record = self::recordFrom($body);
                if ($record === null) {
                    return self::refusal('invalid-document', 'the body is a record object');
                }
                $created = self::saveRecord($storage, $type, $record, array_merge(array('create' => true), $options), $context);
                return isset($created['veto']) ? self::refused($created['veto']) : self::result(201, $created['saved']);
            }
            if ($hasKey && $method === 'PUT') {
                if (!$storage->isKey($key)) {
                    return self::refusal('unknown-key', 'the address does not name an id');
                }
                $record = self::recordFrom($body);
                if ($record === null) {
                    return self::refusal('invalid-document', 'the body is a record object');
                }
                if (array_key_exists('id', $record) && $record['id'] !== null && $record['id'] !== $key) {
                    return self::refusal('invalid-document', 'the id in the body is not the id in the address');
                }
                $record['id'] = $key;
                $stored = self::saveRecord($storage, $type, $record, $options, $context);
                return isset($stored['veto']) ? self::refused($stored['veto']) : self::result(200, $stored['saved']);
            }
            if ($hasKey && ($method === 'GET' || $method === 'DELETE')) {
                if (!$storage->isKey($key)) {
                    return self::notFound($type . ' not found');
                }
                if ($method === 'DELETE') {
                    $veto = self::removeRecord($storage, $type, $key, $options, $context);
                    if ($veto !== null) {
                        return self::refused($veto);
                    }
                    return self::result(200, array('type' => $type, 'scope' => $scope, 'id' => $key));
                }
                $record = $storage->get($key, $options);
                return $record !== null ? self::result(200, $record) : self::notFound($type . ' not found');
            }
            return self::result(405, array('message' => 'method not allowed'));
        } catch (Throwable $e) {
            $code = isset($e->errorCode) && is_string($e->errorCode) ? $e->errorCode : '';
            if ($code !== '' && array_key_exists($code, self::$refusals)) {
                return self::refusal($code, $e->getMessage());
            }
            return self::result(500, array('message' => 'internal error'));
        }
    }
}
