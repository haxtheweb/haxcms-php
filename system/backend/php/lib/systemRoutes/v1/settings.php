<?php
include_once dirname(__FILE__) . '/../../operations/OperationsMethodMap.php';
include_once dirname(__FILE__) . '/../../Operations.php';
include_once dirname(__FILE__) . '/../../siteRoutes/SiteRouteUtils.php';
include_once dirname(__FILE__) . '/../../EntityRegistry.php';
if (!function_exists('haxcmsSystemSettingsInvokeAsPost')) {
    function haxcmsSystemSettingsInvokeAsPost($operationCallback)
    {
        $savedMethod = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : null;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $response = call_user_func($operationCallback);
        if ($savedMethod === null) {
            unset($_SERVER['REQUEST_METHOD']);
        }
        else {
            $_SERVER['REQUEST_METHOD'] = $savedMethod;
        }
        return $response;
    }
}
if (!function_exists('haxcmsSystemEntityRecords')) {
    function haxcmsSystemEntityRecords($type, $key, $operations = null)
    {
        $notFound = function ($message) {
            return array('__failed' => array('status' => 404, 'message' => $message));
        };
        $registry = new EntityRegistry();
        $definition = $registry->getDefinition($type);
        if ($definition === null || !$definition->isEnabled()) {
            return $notFound('entity type not found');
        }
        $storageBlock = $definition->getStorageBlock();
        // Security (SEC-ROUTE): an entity whose records each belong to one person (its value schema requires an
        // owner, as the job entity's does) is read only through its own routes, which check that owner. This route
        // has no owner check, so it never lists or loads such a type.
        $valueSchema = isset($storageBlock['valueSchema']) && is_array($storageBlock['valueSchema']) ? $storageBlock['valueSchema'] : array();
        $recordsHaveOwner = isset($valueSchema['required']) && is_array($valueSchema['required'])
            && in_array('owner', $valueSchema['required'], true);
        if (empty($storageBlock['enabled']) || !empty($storageBlock['secret']) || $recordsHaveOwner ||
            $definition->getAuth() === 'internal' || $definition->getScope() !== 'system') {
            return $notFound('entity type not found');
        }
        ReadOnlyStorageRegistry::registerOn($registry, is_object($operations) ? array('operations' => $operations) : array());
        ConfigStorage::registerOn($registry, array());
        $storage = $definition->getStorage();
        if ($storage instanceof NotImplementedStorage) {
            return $notFound('entity type not found');
        }
        try {
            if ($key !== null && $key !== '') {
                $entity = $storage->load($key);
                if ($entity === null) {
                    return $notFound($definition->getType() . ' not found');
                }
                return array('status' => 200, 'data' => $entity->getFields());
            }
            $items = array();
            foreach ($storage->list() as $entity) {
                $items[] = $entity->getFields();
            }
            return array('status' => 200, 'data' => array(
                'type' => $definition->getType(),
                'count' => count($items),
                'items' => $items,
            ));
        }
        catch (ConfigStorageException $e) {
            return $notFound($definition->getType() . ' not found');
        }
        catch (Exception $e) {
            return array('__failed' => array('status' => 500, 'message' => 'internal error'));
        }
    }
}
if (!function_exists('haxcmsSystemSettingsRequiresUserTokenHeader')) {
    function haxcmsSystemSettingsRequiresUserTokenHeader($route, $method)
    {
        $normalizedMethod = strtoupper((string) $method);
        // schemaFileOperation upload (POST) enforces the X-HAXCMS-User-Token header.
        if ($route === 'v1/configuration/schema-files/operations') {
            return true;
        }
        // Toggle PATCH writes (skeletons/themes/blocks + api-keys/media +
        // localization) enforce the header per the system-dashboard-write
        // directive.
        if (
            $normalizedMethod === 'PATCH' &&
            (
                $route === 'v1/skeletons' ||
                $route === 'v1/themes' ||
                $route === 'v1/blocks' ||
                $route === 'v1/configuration/api-keys' ||
                $route === 'v1/configuration/media' ||
                $route === 'v1/configuration/localization' ||
                $route === 'v1/configuration/performance'
            )
        ) {
            return true;
        }
        // Skeleton detail PATCH/PUT/DELETE (rename/delete via schemaFileOperation).
        if (
            ($normalizedMethod === 'PATCH' || $normalizedMethod === 'PUT' || $normalizedMethod === 'DELETE') &&
            ($route === 'v1/skeletons/:skeletonName' ||
                preg_match('/^v1\/skeletons\/[^\/]+$/', (string) $route) === 1)
        ) {
            return true;
        }
        // Canonical system READ operations that declare userTokenHeader in the
        // OpenAPI spec (security alignment). The dispatcher feeds the client
        // X-HAXCMS-User-Token header into params['user_token'] for these reads
        // so the handler validateRequestToken checks validate the actual client
        // header. Skeleton list reads (GET/POST /skeletons and GET
        // /skeletons/{name}) stay bearer-only (D10): the spec declares only
        // bearerAuth for them (haxtheweb/issues#3168 item 2).
        if ($normalizedMethod === 'GET' || $normalizedMethod === 'POST') {
            $readRoutesGetPost = array(
                'v1/status',
                'v1/system/version',
                'v1/entities',
                'v1/schemas',
            );
            if (in_array($route, $readRoutesGetPost, true)) {
                return true;
            }
        }
        // GET-only reads: api-keys/media/localization GET declare userTokenHeader,
        // but the POST aliases (saveApiKeysPost / saveMediaSettingsPost) are
        // bearer-only per the spec, so only GET feeds the client header. PATCH
        // writes are already handled above.
        if ($normalizedMethod === 'GET') {
            $readRoutesGetOnly = array(
                'v1/configuration/api-keys',
                'v1/configuration/media',
                'v1/configuration/localization',
                'v1/configuration/performance',
            );
            if (in_array($route, $readRoutesGetOnly, true)) {
                return true;
            }
        }
        return false;
    }
}
return function ($context) {
    $apiBasePath = isset($context->apiBasePath) ? $context->apiBasePath : '/system/api';
    $operations = new Operations();
    $operations->params = array();
    $operations->rawParams = array();
    $queryParams = array();
    if (
        isset($GLOBALS['HAXCMS']) &&
        is_object($GLOBALS['HAXCMS']) &&
        isset($GLOBALS['HAXCMS']->safeGet) &&
        is_array($GLOBALS['HAXCMS']->safeGet)
    ) {
        $queryParams = $GLOBALS['HAXCMS']->safeGet;
    }
    else if (is_array($_GET)) {
        $queryParams = $_GET;
    }
    if (count($queryParams) > 0) {
        $operations->params = array_merge($operations->params, $queryParams);
        $operations->rawParams = array_merge($operations->rawParams, $queryParams);
    }
    if (is_array($context->body)) {
        $operations->params = array_merge($operations->params, $context->body);
        $operations->rawParams = array_merge($operations->rawParams, $context->body);
    }
    // Multipart/form-data uploads (e.g. schemaFileOperation skeleton upload)
    // populate $_POST with the text form fields (schema/action/name) instead
    // of the JSON body: php://input is empty for multipart, so $context->body
    // is empty and the handler's $this->params would otherwise see no fields.
    // JSON requests do not populate $_POST, so this is a no-op for them. The
    // jwt/user_token/site_token unsets below run after this merge, so any
    // attacker-supplied token fields in $_POST are stripped before use.
    if (is_array($_POST) && count($_POST) > 0) {
        $operations->params = array_merge($operations->params, $_POST);
        $operations->rawParams = array_merge($operations->rawParams, $_POST);
    }
    unset($operations->params['jwt']);
    unset($operations->params['user_token']);
    unset($operations->params['site_token']);
    unset($operations->rawParams['jwt']);
    unset($operations->rawParams['user_token']);
    unset($operations->rawParams['site_token']);
    $tokenUser = $GLOBALS['HAXCMS']->getRequestTokenUserName();
    if (!is_string($tokenUser) || $tokenUser === '') {
        $tokenUser = $GLOBALS['HAXCMS']->getActiveUserName();
    }
    $serverUserToken = $GLOBALS['HAXCMS']->getRequestToken($tokenUser);
    $headerUserToken = '';
    if (isset($_SERVER['HTTP_X_HAXCMS_USER_TOKEN']) && is_string($_SERVER['HTTP_X_HAXCMS_USER_TOKEN'])) {
        $headerUserToken = $_SERVER['HTTP_X_HAXCMS_USER_TOKEN'];
    }
    $route = $context->routeSuffix;
    $method = $context->method;
    // D10/D59 + system-dashboard-write directive: skeleton reads are
    // bearer-only (no X-HAXCMS-User-Token), so keep the legacy
    // server-resolved token for reads + out-of-scope routes so the handlers'
    // internal validateRequestToken checks stay satisfied (bearer-only -> 200).
    // Every system-dashboard write (toggles, schema-file operations, skeleton
    // detail mutations, api-keys/media PATCH) validates the client
    // X-HAXCMS-User-Token header, matching the OpenAPI security declarations
    // and NodeJS parity.
    $userToken = haxcmsSystemSettingsRequiresUserTokenHeader($route, $method)
        ? $headerUserToken
        : $serverUserToken;
    $operations->params['user_token'] = $userToken;
    $operations->rawParams['user_token'] = $userToken;
    // X-HAXCMS-User-Token enforcement is now handled centrally by
    // SystemApiRouter::dispatch() via the spec-derived policy map
    // (getSystemUserTokenPolicyMap), which covers every route declaring
    // userTokenHeader in system-spec.yaml. The token selection logic above
    // still feeds the client header (or server token for bearer-only routes)
    // into params['user_token'] for the handlers' internal
    // validateRequestToken checks.
    $response = null;
    if ($route === 'v1/status') {
        $savedMethod = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $response = $operations->systemStatus();
        $_SERVER['REQUEST_METHOD'] = $savedMethod;
    }
    else if ($route === 'v1/system/version') {
        $response = array(
            'status' => 200,
            'data' => array(
                'version' => $GLOBALS['HAXCMS']->getHAXCMSVersion(),
            ),
        );
    }
    else if ($route === 'v1/entities') {
        // Source entity descriptors from the single merged entities.yaml
        // registry — the same EntityRegistry::getDefinitions() that
        // /x/api/v1/entities reads from, so both endpoints return one shape.
        // Optional ?scope=site|system filters the merged set.
        $registry = new EntityRegistry();
        $scope = '';
        if (isset($operations->params['scope']) && is_string($operations->params['scope'])) {
            $scope = trim($operations->params['scope']);
        }
        if ($scope === '' && isset($_GET['scope']) && is_string($_GET['scope'])) {
            $scope = trim($_GET['scope']);
        }
        $definitions = $registry->getDefinitions($scope !== '' ? $scope : null);
        $entities = array();
        foreach ($definitions as $definition) {
            // Security: an internal type (a secret store such as the API keys) is
            // never reachable through an HTTP route, so it is not listed either
            if ($definition->getAuth() === 'internal') {
                continue;
            }
            $entities[] = $definition->toDescriptorArray();
        }
        $response = array(
            'status' => 200,
            'data' => array(
                'count' => count($entities),
                'entities' => $entities,
                'links' => array(
                    'self' => $apiBasePath . '/entities',
                    'schemas' => $apiBasePath . '/schemas',
                    'sites' => $apiBasePath . '/sites',
                    'configuration' => $apiBasePath . '/configuration',
                    'integrations' => $apiBasePath . '/integrations',
                    'system' => $apiBasePath . '/system',
                ),
            ),
        );
    }
    else if (
        $route === 'v1/entities/:type' ||
        $route === 'v1/entities/:type/:key' ||
        preg_match('/^v1\/entities\/[^\/]+(\/[^\/]+)?$/', (string) $route) === 1
    ) {
        // The records of a system-level entity type through its storage
        // adapter (haxtheweb/issues#3055). Only enabled types whose default
        // scope is system and whose storage is wired; secret and internal
        // entities answer 404 (same as haxcms-nodejs systemEntityRecords.js).
        include_once dirname(__FILE__) . '/../../ReadOnlyStorage.php';
        include_once dirname(__FILE__) . '/../../ConfigStorage.php';
        $response = haxcmsSystemEntityRecords(
            isset($context->params['type']) ? (string) $context->params['type'] : '',
            isset($context->params['key']) ? (string) $context->params['key'] : null,
            $operations
        );
    }
    else if ($route === 'v1/schemas') {
        $schemas = array(
            array(
                'id' => 'json-outline-schema',
                'title' => 'JSON Outline Schema',
                'version' => '1.0.0',
                'kind' => 'jsonOutlineSchema',
                'mediaType' => 'application/json',
                'appliesTo' => array('site', 'site-template', 'skeleton'),
                'links' => array(
                    'spec' => 'https://github.com/haxtheweb/json-outline-schema',
                ),
                'schema' => array(
                    'type' => 'object',
                    'required' => array('id', 'title', 'items'),
                    'properties' => array(
                        'id' => array('type' => 'string'),
                        'title' => array('type' => 'string'),
                        'description' => array('type' => 'string'),
                        'metadata' => array('type' => 'object'),
                        'items' => array('type' => 'array', 'items' => array('type' => 'object')),
                    ),
                ),
            ),
            array(
                'id' => 'json-outline-schema-item',
                'title' => 'JSON Outline Schema Item',
                'version' => '1.0.0',
                'kind' => 'jsonOutlineSchemaItem',
                'mediaType' => 'application/json',
                'appliesTo' => array('site', 'skeleton'),
                'links' => array(
                    'spec' => 'https://github.com/haxtheweb/json-outline-schema',
                ),
                'schema' => array(
                    'type' => 'object',
                    'required' => array('id', 'title', 'slug', 'location'),
                    'properties' => array(
                        'id' => array('type' => 'string'),
                        'title' => array('type' => 'string'),
                        'slug' => array('type' => 'string'),
                        'location' => array('type' => 'string'),
                        'parent' => array('type' => array('string', 'null')),
                        'indent' => array('type' => 'number'),
                        'order' => array('type' => 'number'),
                        'description' => array('type' => 'string'),
                        'metadata' => array('type' => 'object'),
                    ),
                ),
            ),
            array(
                'id' => 'app-store-schema',
                'title' => 'HAX App Store Schema',
                'version' => '1.0.0',
                'kind' => 'appStoreSchema',
                'mediaType' => 'application/json',
                'appliesTo' => array('integration'),
                'links' => array(
                    'endpoint' => $apiBasePath . '/integrations/app-store',
                    'spec' => 'https://github.com/haxtheweb/appstore-spec',
                ),
                'schema' => array(
                    'type' => 'object',
                    'properties' => array(
                        'apps' => array('type' => 'array', 'items' => array('type' => 'object')),
                        'stax' => array('type' => 'array', 'items' => array('type' => 'object')),
                        'autoloader' => array('type' => array('array', 'object')),
                    ),
                ),
            ),
            array(
                'id' => 'theme-configuration',
                'title' => 'Theme Configuration Settings',
                'version' => '1.0.0',
                'kind' => 'themeConfiguration',
                'mediaType' => 'application/json',
                'appliesTo' => array('configuration'),
                'links' => array(
                    'endpoint' => $apiBasePath . '/themes',
                ),
                'schema' => array(
                    'type' => 'object',
                    'additionalProperties' => array('type' => 'boolean'),
                ),
            ),
            array(
                'id' => 'block-configuration',
                'title' => 'Block Configuration Settings',
                'version' => '1.0.0',
                'kind' => 'blockConfiguration',
                'mediaType' => 'application/json',
                'appliesTo' => array('configuration'),
                'links' => array(
                    'endpoint' => $apiBasePath . '/blocks',
                ),
                'schema' => array(
                    'type' => 'object',
                    'properties' => array(
                        'enabledBlocks' => array(
                            'type' => 'array',
                            'items' => array('type' => 'string'),
                        ),
                    ),
                ),
            ),
            array(
                'id' => 'skeleton-configuration',
                'title' => 'Skeleton Configuration Settings',
                'version' => '1.0.0',
                'kind' => 'skeletonConfiguration',
                'mediaType' => 'application/json',
                'appliesTo' => array('configuration'),
                'links' => array(
                    'endpoint' => $apiBasePath . '/skeletons',
                ),
                'schema' => array(
                    'type' => 'object',
                    'additionalProperties' => array('type' => 'boolean'),
                ),
            ),
        );
        // D23: filter.kind support.
        // PHP converts dots to underscores in $_GET, so check filter_kind.
        // Also parse the raw query string to support filter.kind with the dot preserved.
        $filterKind = '';
        if (is_array($operations->params) && isset($operations->params['filter_kind'])) {
            $filterKind = trim((string) $operations->params['filter_kind']);
        }
        if ($filterKind === '' && isset($_SERVER['QUERY_STRING']) && is_string($_SERVER['QUERY_STRING'])) {
            $pairs = explode('&', $_SERVER['QUERY_STRING']);
            foreach ($pairs as $pair) {
                $items = explode('=', $pair, 2);
                if (urldecode($items[0]) === 'filter.kind' && isset($items[1])) {
                    $filterKind = trim(urldecode($items[1]));
                    break;
                }
            }
        }
        if ($filterKind !== '') {
            $schemas = array_values(array_filter($schemas, function ($schema) use ($filterKind) {
                return isset($schema['kind']) && (string) $schema['kind'] === $filterKind;
            }));
        }
        $response = array(
            'status' => 200,
            'data' => array(
                'count' => count($schemas),
                'schemas' => $schemas,
                'links' => array(
                    'self' => $apiBasePath . '/schemas',
                    'entities' => $apiBasePath . '/entities',
                ),
            ),
        );
    }
    else if ($route === 'v1/configuration/api-keys') {
        if ($method === 'GET' || $method === 'POST') {
            $response = haxcmsSystemSettingsInvokeAsPost(
                array($operations, 'getApiKeys')
            );
        }
        else {
            $response = haxcmsSystemSettingsInvokeAsPost(
                array($operations, 'saveApiKeys')
            );
        }
    }
    else if ($route === 'v1/configuration/media') {
        if ($method === 'GET' || $method === 'POST') {
            $response = haxcmsSystemSettingsInvokeAsPost(
                array($operations, 'getMediaSettings')
            );
        }
        else {
            $response = haxcmsSystemSettingsInvokeAsPost(
                array($operations, 'saveMediaSettings')
            );
        }
    }
    else if ($route === 'v1/configuration/localization') {
        if ($method === 'GET' || $method === 'POST') {
            $response = haxcmsSystemSettingsInvokeAsPost(
                array($operations, 'getLocalizationSettings')
            );
        }
        else {
            $response = haxcmsSystemSettingsInvokeAsPost(
                array($operations, 'saveLocalizationSettings')
            );
        }
    }
    else if ($route === 'v1/configuration/performance') {
        if ($method === 'GET' || $method === 'POST') {
            $response = haxcmsSystemSettingsInvokeAsPost(
                array($operations, 'getPerformanceSettings')
            );
        }
        else {
            $response = haxcmsSystemSettingsInvokeAsPost(
                array($operations, 'savePerformanceSettings')
            );
        }
    }
    else if ($route === 'v1/configuration/schema-files/operations') {
        $response = haxcmsSystemSettingsInvokeAsPost(
            array($operations, 'schemaFileOperation')
        );
    }
    else if ($route === 'v1/blocks') {
        if ($method === 'GET' || $method === 'POST') {
            $response = $operations->systemBlocksList();
        }
        else {
            $response = $operations->saveEnabledBlocks();
        }
    }
    else if ($route === 'v1/skeletons') {
        if ($method === 'GET' || $method === 'POST') {
            $response = $operations->skeletonsList();
        }
        else {
            $response = haxcmsSystemSettingsInvokeAsPost(
                array($operations, 'saveEnabledSkeletons')
            );
        }
    }
    else if (
        $route === 'v1/skeletons/:skeletonName' ||
        preg_match('/^v1\\/skeletons\\/[^\\/]+$/', $route) === 1
    ) {
        if ($method === 'GET') {
            $operations->params['name'] = $context->params['skeletonName'];
            $operations->rawParams['name'] = $context->params['skeletonName'];
            $response = $operations->getSkeleton();
        }
        else if ($method === 'PATCH' || $method === 'PUT') {
            $operations->params['name'] = $context->params['skeletonName'];
            $operations->rawParams['name'] = $context->params['skeletonName'];
            if (is_array($context->body)) {
                $operations->params = array_merge($operations->params, $context->body);
                $operations->rawParams = array_merge($operations->rawParams, $context->body);
            }
            // D26: PATCH/PUT on skeletons/:skeletonName infers rename if no
            // action is explicitly provided (matches Node inference behavior).
            if (!isset($operations->params['action'])) {
                $operations->params['action'] = 'rename';
            }
            if (!isset($operations->rawParams['action'])) {
                $operations->rawParams['action'] = 'rename';
            }
            $response = $operations->schemaFileOperation();
        }
        else if ($method === 'DELETE') {
            $operations->params['name'] = $context->params['skeletonName'];
            $operations->rawParams['name'] = $context->params['skeletonName'];
            if (!isset($operations->params['action'])) {
                $operations->params['action'] = 'delete';
            }
            if (!isset($operations->rawParams['action'])) {
                $operations->rawParams['action'] = 'delete';
            }
            $response = $operations->schemaFileOperation();
        }
        else {
            $response = array('status' => 405, 'data' => 'Method not allowed');
        }
    }
    else if ($route === 'v1/themes') {
        if ($method === 'GET' || $method === 'POST') {
            $response = $operations->themesList();
        }
        else {
            $response = haxcmsSystemSettingsInvokeAsPost(
                array($operations, 'saveEnabledThemes')
            );
        }
    }
    else if ($route === 'v1/languages') {
        if ($method === 'GET') {
            $response = $operations->languagesList();
        }
        else {
            $response = array('status' => 405, 'data' => 'Method not allowed');
        }
    }
    else if (
        $route === 'v1/languages/:code' ||
        $route === 'v1/languages/:code/translations' ||
        preg_match('/^v1\\/languages\\/[^\\/]+(\\/translations)?$/', $route) === 1
    ) {
        $isTranslations = (substr($route, -13) === '/translations');
        $operations->params['code'] = isset($context->params['code']) ? $context->params['code'] : '';
        $operations->rawParams['code'] = $operations->params['code'];
        if ($method === 'GET') {
            $response = $isTranslations
                ? $operations->languageTranslations()
                : $operations->getLanguage();
        }
        else {
            $response = array('status' => 405, 'data' => 'Method not allowed');
        }
    }
    else {
        SiteRouteUtils::sendFormattedResponse(
            array('message' => 'Unknown settings route'),
            array('statusCode' => 404, 'allowedFormats' => array('json'), 'defaultFormat' => 'json'),
            $context->routeSuffix,
            $apiBasePath
        );
        return;
    }
    if (is_array($response) && isset($response['__failed'])) {
        SiteRouteUtils::sendFormattedResponse(
            array_merge(
                array('message' => isset($response['__failed']['message']) ? $response['__failed']['message'] : 'Request failed'),
                // which plugin refused the change
                isset($response['__failed']['data']['plugin']) ? array('plugin' => $response['__failed']['data']['plugin']) : array()
            ),
            array('statusCode' => isset($response['__failed']['status']) ? $response['__failed']['status'] : 500, 'allowedFormats' => array('json'), 'defaultFormat' => 'json'),
            $context->routeSuffix,
            $apiBasePath
        );
        return;
    }
    // If the response already has a top-level status key (legacy v1 route shape),
    // emit it as-is to avoid double-wrapping. Otherwise wrap in a data envelope.
    if (!is_array($response) || !isset($response['status'])) {
        $response = array('status' => 200, 'data' => $response);
    }
    // Prevent double-wrapping: if response already has status and data, assume it is already enveloped
    else if (isset($response['data']) && !isset($response['__failed']) && !isset($response['__noencode'])) {
        // response is already enveloped (e.g. from getApiKeys, getMediaSettings), keep as-is
    }
    else {
        // response has status but no data (e.g. systemBlocksList, themesList, skeletonsList) —
        // NodeJS v1 returns flat shape, so wrap its body as data to keep the envelope consistent
        $response = array('status' => $response['status'], 'data' => $response);
        // Remove the original status from the nested data so it isn't duplicated
        if (isset($response['data']['status'])) {
            unset($response['data']['status']);
        }
    }
    SiteRouteUtils::sendFormattedResponse(
        $response,
        array('allowedFormats' => array('json'), 'defaultFormat' => 'json'),
        $context->routeSuffix,
        $apiBasePath
    );
};