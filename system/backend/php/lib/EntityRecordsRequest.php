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

    /**
     * Answer one entity record request.
     *
     * @param EntityDefinition|null $definition the requested type
     * @param array $request array('method', 'key', 'query', 'body', 'caller'):
     *   key is null for the collection; query is the parsed address query;
     *   body is the JSON body decoded without associative arrays; caller is
     *   "anonymous" for a caller who is not signed in
     * @param array $context array('site', 'systemDirectory', 'lockTimeoutMs',
     *   'sharedUserScope')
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
                return self::result(201, $storage->put($record, array_merge(array('create' => true), $options)));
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
                return self::result(200, $storage->put($record, $options));
            }
            if ($hasKey && ($method === 'GET' || $method === 'DELETE')) {
                if (!$storage->isKey($key)) {
                    return self::notFound($type . ' not found');
                }
                if ($method === 'DELETE') {
                    $storage->remove($key, $options);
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
