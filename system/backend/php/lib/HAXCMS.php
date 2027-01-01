<?php
include_once dirname(__FILE__) . '/IamTenant.php';
include_once dirname(__FILE__) . '/SingleSite.php';
/**
 * HAXCMS - The worlds smallest, most nothing yet most empowering CMS.
 * Simply a tremendous CMS. The greatest.
 */
// system constants
include_once dirname(__FILE__) . '/CanonicalFormat.php';
include_once dirname(__FILE__) . '/UnicodeTables.php';
include_once 'Variables.php';
// service creation / HAX app store service abstraction
include_once 'HAXAppStoreService.php';
// working with sites
include_once 'HAXCMSSite.php';
include_once 'Licenses.php';
// working with files
include_once 'HAXCMSFile.php';
// working with JSON Outline Schema
include_once 'JSONOutlineSchema.php';
// working with json web tokens
include_once 'JWT.php';
// working with git operators
include_once 'Git.php';
// basic cache writing to file system
include_once 'Cache.php';
// system-level theme settings helpers
include_once 'ThemeSettingsService.php';
// the shared atomic write for the private records (refresh sessions)
include_once dirname(__FILE__) . '/ConfigStorage.php';
// composer...ugh
include_once dirname(__FILE__) . "/../vendor/autoload.php";
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
global $fileSystem;
$fileSystem = new Filesystem();

class HAXCMS
{
    private $validArgs;             // list of allowed CLI arguments
    private $events;                // array of events we are listening for globally in PHP
    // Cache object. Code outside this class reads it through getCacheStore():
    // a private property is invisible to isset() from outside, which silently
    // turned every throttle reading $GLOBALS['HAXCMS']->cache into a no-op.
    protected $cache;
    public $cdn;                    // optional cdn for all paths even while developing sites
    public $appStoreFile;           // location of the HAX appstore API call which powers the editor
    public $salt;                   // salt to mix into all calls
    public $outlineSchema;          // JSONOutlineSchema object to make it easier to call helper functions
    public $privateKey;             // private key
    public $refreshPrivateKey;      // refresh token private key
    public $config;                 // system level configuration, API keys, etc
    public $userData;               // user data object like picture
    public $superUser;              // super user object
    public $user;                   // user object
    public $sitesDirectory;         // sites directory
    public $archivedDirectory;      // archived directory
    public $publishedDirectory;     // published directory
    public $developerMode;          // developer mode flag for deep interal validation bypasses
    public $developerModeAdminOnly; // if developer mode should only be on for the super user
    public $configDirectory;        // location of the _config directory
    public $domain;                 // domain to write urls off of
    public $protocol;               // http or https
    public $basePath;               // directory that haxcms is installed in on the server
    public $safePost;               // sanitized _POST data
    public $safeGet;                // sanitized _GET data
    public $safeCLI;                // sanitized data from CLI arguments
    public $safeInputStream;        // sanitized php input stream
    public $sessionJwt;             // session jwt resolved from Authorization bearer token
    public $sessionToken;           // token for the request coming in; not a JWT but for form validation / XSS
    public $siteListing;            // additional attributes / slots allowed to be injected into the site-listing page
    public $systemRequestBase;      // base path to the API backend
    public $acceptedHAXFileTypes;   // array of accepted file types via HAX types
    public $coreConfigPath;         // coreConfig path
    // Context a site page tells the front end it runs in: "php" (ask this
    // backend for connection settings, so editing can load) or "published"
    // (behave as a static site: no backend request, no editor). A host that
    // can never edit, such as a HAXiam open or vanity host, sets "published".
    public $frontEndContext = 'php';
    // Where people sign in when it isn't here: a HAXiam's public and vanity
    // hosts are "published", and its IAM class sets this to the campus
    // sign-in page (haxtheweb/issues#2345)
    public $signInAddress = '';
    /**
     * Establish defaults for HAXCMS
     */
    public function __construct() 
    {
      $this->developerMode = FALSE;
      $this->developerModeAdminOnly = FALSE;
      $this->cdn = './';
      // critical for the CLI operations to validate
      $this->validArgs = array('op:', 'siteName::', 'iamUser::', 'theme:');
      // test for CLI and bring in arg data correctly
        if ($this->isCLI()) {
            // global but shift off the required pieces for usage
            array_shift($GLOBALS['argv']);
            array_shift($GLOBALS['argv']);
            array_shift($GLOBALS['argv']);
            $this->safeCLI = getopt('', $this->validArgs) + array('args' => $GLOBALS['argv']);
        }
        // stupid session less handling thing
        // For JSON request bodies, expose the decoded payload via $_POST so
        // legacy consumers can read it. For multipart/form-data uploads (e.g.
        // the system API schemaFileOperation skeleton upload), php://input is
        // empty and PHP instead populates $_POST with the multipart text form
        // fields. We MUST NOT overwrite $_POST in that case, or the form fields
        // (schema/action/name) are destroyed before the v1 dispatcher can merge
        // them into operations params, and the handler rejects with a 400.
        $haxcmsRawInput = file_get_contents('php://input');
        if (is_string($haxcmsRawInput) && $haxcmsRawInput !== '') {
            $_POST = (array) json_decode($haxcmsRawInput);
        }
        // handle sanitization on request data, drop security things
        $this->safePost = $this->object_to_array($this->sanitizeArrayValues($_POST));
        $bearerSessionToken = $this->getBearerTokenFromRequest();
        if (is_string($bearerSessionToken) && $bearerSessionToken != '') {
          $this->sessionJwt = $bearerSessionToken;
        }
        unset($this->safePost['jwt']);
        if (isset($this->safePost['token']) && is_string($this->safePost['token'])) {
          $this->sessionToken = $this->safePost['token'];
        }
        unset($this->safePost['token']);
        $this->safeGet = $this->object_to_array($this->sanitizeArrayValues($_GET));
        // Get HTTP/HTTPS (the possible values for this vary from server to server)
        $this->protocol =
            isset($_SERVER['HTTPS']) &&
            $_SERVER['HTTPS'] &&
            !in_array(strtolower($_SERVER['HTTPS']), array('off', 'no'))
                ? 'https'
                : 'http';
        // fallback test for https, reclaim / docker envs can identify this differently
        if ($this->protocol == 'http' && isset($_SERVER["HTTP_USESSL"]) && $_SERVER["HTTP_USESSL"]) {
          $this->protocol = 'https';
        }
        // Security (SEC-SESSION): the root .htaccess always sets protossl
        // (empty on http, "s" on https), so isset() misdetected every plain
        // http request as https. Only a non-empty value means https.
        else if ($this->protocol == 'http' && !empty($_SERVER["protossl"])) {
          $this->protocol = 'https';
        }
        // Security (SEC-SESSION): the client-controllable X-Forwarded-Proto
        // header (and the HTTPS_ENABLED branch, which also keyed off XFP) is NOT
        // honoured here any more. Config is not loaded yet at this point, so the
        // trusted-proxy allowlist can't be consulted; once config loads, the
        // re-finalize below calls resolveTrustedProtocol(), which honours XFP
        // only when REMOTE_ADDR is a configured trustedProxies entry.
        // CLIs dont have a domain argument
        if (isset($_SERVER['HTTP_HOST'])) {
          $this->domain = $_SERVER['HTTP_HOST'];
        }
        $this->siteListing = new stdClass();
        $this->siteListing->attr = '';
        $this->siteListing->slot = '';
        // auto generate base path
        $this->basePath = '/';
        $this->config = new stdClass();
        // set up user account stuff
        $this->superUser = new stdClass();
        $this->superUser->name = null;
        $this->superUser->password = null;
        $this->user = new stdClass();
        $this->user->name = null;
        $this->user->password = null;
        $this->outlineSchema = new JSONOutlineSchema();
        $this->systemRequestBase = 'system/api';
        $this->coreConfigPath = HAXCMS_ROOT . '/system/coreConfig/';
        $this->acceptedHAXFileTypes = array(
          "audio",
          "image",
          "gif",
          "video",
          "pdf",
          "csv",
          "svg",
          "markdown",
          "html",
          "document",
          "archive",
          "pptx",
          "*",
        );
        // sites directory
        if (is_dir(HAXCMS_ROOT . '/_sites')) {
            $this->sitesDirectory = '_sites';
        }
        // archived directory
        if (is_dir(HAXCMS_ROOT . '/_archived')) {
            $this->archivedDirectory = '_archived';
        }
        // published directory
        if (is_dir(HAXCMS_ROOT . '/_published')) {
            $this->publishedDirectory = '_published';
        }
        /// support the nicer looking symlink paths if they exist
        if (is_link(HAXCMS_ROOT . '/sites')) {
            $this->sitesDirectory = 'sites';
        }
        if (is_link(HAXCMS_ROOT . '/archived')) {
            $this->archivedDirectory = 'archived';
        }
        if (is_link(HAXCMS_ROOT . '/published')) {
            $this->publishedDirectory = 'published';
        }
        // set default config directory to look in if there
        if (is_dir(HAXCMS_ROOT . '/_config')) {
            $this->configDirectory = HAXCMS_ROOT . '/_config';
            if (!is_dir($this->configDirectory . '/settings')) {
                // Security (SEC-INSTALL): the settings folder holds secrets, so only its owner gets in, whatever the
                // server's umask is (the same mode haxcms-nodejs creates it with)
                @mkdir($this->configDirectory . '/settings', 0700, true);
            }
            // setup cache bin
            try {
              $this->cache = new Cache(array(
                'name'      => 'haxcms',
                'path'      => $this->configDirectory . '/cache/',
                'extension' => '.cache'
              ));  
              // an unusable cache directory means no cache, so the throttling
              // fallbacks described below engage instead of a cache whose
              // every write is skipped
              if (!is_string($this->cache->getCacheDir())) {
                throw new Exception($this->configDirectory . '/cache/ could not be created or is not readable and writable');
              }
            }
            catch(Exception $e) {
              // Security: the login / Basic-auth brute-force limiter and the
              // file-ops limiter live in this cache. Losing it silently meant
              // they all failed open with no trace in the logs. The login
              // limiter now falls back to loginThrottle* (APCu or a fixed
              // delay); say loudly why the shared store is gone.
              $this->cache = null;
              error_log('HAXcms: cache initialisation failed (' . $e->getMessage() . '); login throttling is running on the in-process fallback and file-operation rate limiting is disabled until ' . $this->configDirectory . '/cache/ is writable');
            }
            // add in the auto-generated app store file
            $this->appStoreFile = $this->systemRequestBase . '/generateAppStore';
            // ensure appstore file is there, then make salt size of this file
            if (file_exists($this->configDirectory . '/SALT.txt')) {
                $this->salt = file_get_contents(
                    $this->configDirectory . '/SALT.txt'
                );
            }
            // check for a config json file to populate all configurable settings.
            // Safeguard (issue #2967): missing, empty, and corrupt/unparseable
            // config.json are all treated as the SAME "invalid" trigger for a
            // pure in-memory fallback -- this loader NEVER writes, copies, or
            // creates anything on disk. A missing or corrupt file on disk is
            // always left completely untouched. The real cause (missing / empty
            // / JSON syntax error) is logged server-side only via error_log();
            // no absolute path or parser message is ever leaked into an HTTP
            // response. The key-merge logic below now runs unconditionally
            // against whatever valid config object comes back (loaded,
            // boilerplate fallback, or minimal in-memory object).
            $this->config = $this->loadConfigJson($this->configDirectory . '/config.json');
            // theme data
            // Defensive: some legacy/corrupted config.json files may have
            // "themes" persisted as a JSON array (e.g. an empty object
            // "{}" mistakenly round-tripped through an associative-array
            // json_decode/json_encode elsewhere, which PHP cannot
            // distinguish from an empty list). Guard against assigning
            // properties onto an array, which is a fatal error.
            if (!isset($this->config->themes) || !is_object($this->config->themes)) {
                $this->config->themes = new stdClass();
            }
            if (!isset($this->config->appJWTConnectionSettings)) {
                $this->config->appJWTConnectionSettings = new stdClass();
            }
            if (!isset($this->config->deploymentProfile)) {
                if (isset($this->config->iam) && $this->config->iam) {
                    $this->config->deploymentProfile = 'haxiam-managed';
                }
                else {
                    $this->config->deploymentProfile = 'self-hosted-multi-site';
                }
            }
            // update awareness: the status report checks GitHub for a newer
            // release and published security advisories. Never on a
            // host-managed (HAXiam) install; set updates.check to false in
            // config.json to turn the check off.
            if (!isset($this->config->updates) || !is_object($this->config->updates)) {
                $this->config->updates = new stdClass();
            }
            if (!isset($this->config->updates->check)) {
                $this->config->updates->check = TRUE;
            }
            if (!isset($this->config->mcp)) {
                $this->config->mcp = new stdClass();
            }
            // MCP is opt-in on every deployment profile: an operator turns it on in
            // config.json (and, later, through a plugin that says what it enables)
            if (!isset($this->config->mcp->enabled)) {
                $this->config->mcp->enabled = FALSE;
            }
            if (!isset($this->config->mcp->readOnly)) {
                $this->config->mcp->readOnly = TRUE;
            }
            if (!isset($this->config->security)) {
                $this->config->security = new stdClass();
            }
            if (!isset($this->config->security->loginRateLimit)) {
                $this->config->security->loginRateLimit = new stdClass();
            }
            // localization / system-wide defaults (default language seeded
            // at install time and editable via the Configuration admin panel)
            if (!isset($this->config->localization)) {
                $this->config->localization = new stdClass();
            }
            if (!isset($this->config->localization->defaultLanguage)) {
                $this->config->localization->defaultLanguage = 'en-US';
            }
            // load in core theme data
            $themeData = json_decode(
                file_get_contents(
                    $this->coreConfigPath . 'themes.json'
                )
            );
            foreach ($themeData as $name => $data) {
                $this->config->themes->{$name} = $data;
            }
            // node
            if (!isset($this->config->node)) {
                $this->config->node = new stdClass();
                $this->config->node->fields = new stdClass();
            }
            // publishing endpoints
            if (!isset($this->config->site)) {
                $this->config->site = new stdClass();
                $this->config->site->settings = new stdClass();
                $this->config->site->git = new stdClass();
                $this->config->site->static = new stdClass();
            }
            if (!isset($this->config->site->publishers)) {
              $this->config->site->publishers = new stdClass();
            }
            // load in core publishing data
            $publishingData = json_decode(
                file_get_contents(
                  $this->coreConfigPath . 'publishers.json'
                )
            );
            foreach ($publishingData as $name => $data) {
                $this->config->site->publishers->{$name} = $data;
            }
            // site fields in HAXschema format
            if (!isset($this->config->site->fields)) {
                $this->config->site->fields = array(new stdClass());
            }
            $fieldsData = json_decode(
                file_get_contents(
                  $this->coreConfigPath . 'siteFields.json'
                )
            );
            foreach ($fieldsData as $name => $data) {
                $this->config->site->fields[0]->{$name} = $data;
            }
            // license choices come from the shared license list, not siteFields.json
            HAXCMSLicenses::applyOptions($this->config->site->fields);
            $themeSelect = array();
            // ensure field schema has correct theme options
            // filter hidden / terrible themes from the site settings dialog
            foreach ($this->config->themes as $name => $data) {
              if ((isset($data->hidden) && $data->hidden) || (isset($data->terrible) && $data->terrible)) {
                continue;
              }
              $themeSelect[$name] = $data->name;
            }
            // @todo this is VERY hacky specific placement of the theme options
            $this->config->site->fields[0]->properties[1]->properties[0]->options = $themeSelect;
                // load in core userData object (issue #2974): guard the
                // file_get_contents so a missing userData.json during the
                // install/precondition phase does not emit a PHP warning.
                // Mirrors loadConfigJson(): never writes, falls back to an
                // empty stdClass, and logs the cause server-side only.
                $this->userData = new stdClass();
                $userDataPath = $this->configDirectory . '/userData.json';
                if (file_exists($userDataPath)) {
                    $rawUserData = @file_get_contents($userDataPath);
                    if (is_string($rawUserData) && trim($rawUserData) !== '') {
                        $decodedUserData = json_decode($rawUserData);
                        if (json_last_error() === JSON_ERROR_NONE && is_object($decodedUserData)) {
                            $this->userData = $decodedUserData;
                        } else {
                            error_log('HAXCMS: userData.json failed to parse (' . json_last_error_msg() . '); falling back to an empty object.');
                        }
                    }
                } else {
                    error_log('HAXCMS: userData.json missing; falling back to an empty object (no disk writes performed).');
                }
            // Security (SEC-HEADERS): now that config (trustedProxies /
            // allowedHosts) is loaded, re-finalize protocol and domain so that
            // X-Forwarded-* and Host are only trusted behind a configured proxy
            // and the host is validated against the allowlist. This only runs
            // when the operator has opted in via config; deploys that don't set
            // trustedProxies/allowedHosts keep the bootstrap values above.
            // Security (SEC-SESSION): the bootstrap values no longer include
            // X-Forwarded-Proto, so a TLS-terminating proxy must be listed in
            // config.security.trustedProxies for XFP=https to be honoured.
            if (count($this->getTrustedProxies()) > 0 || count($this->getAllowedHosts()) > 0) {
                $this->protocol = $this->resolveTrustedProtocol();
                $this->domain = $this->resolveTrustedHost();
            }
            $this->dispatchEvent('haxcms-init', $this);
        }
    }
    /**
     * Safeguard config.json loading (issue #2967).
     *
     * Reads and decodes the given config.json path. A missing file, an
     * empty file, and a file that fails to json_decode() are all treated as
     * the SAME 'invalid' trigger for a pure in-memory fallback: this method
     * NEVER writes, copies, or creates anything on disk under any
     * circumstances -- not for a missing file, not for a corrupt one. The
     * fallback is always computed fresh in memory:
     *   1. Try to decode the real boilerplate config.json (read-only).
     *   2. If that also fails, build a minimal hand-built stdClass.
     * The real cause (missing / empty / JSON syntax error, including the
     * actual json_last_error_msg() text) is logged server-side only via
     * error_log(); no absolute file path or parser message is ever leaked
     * into an HTTP response.
     *
     * @param string $path absolute path to the config.json to load
     * @return stdClass a valid, non-null config object
     */
    private function loadConfigJson($path)
    {
        $decoded = null;
        if (!file_exists($path)) {
            error_log('HAXCMS: config.json missing; falling back to in-memory defaults (no disk writes performed).');
        } else {
            $raw = @file_get_contents($path);
            if (!is_string($raw) || trim($raw) === '') {
                error_log('HAXCMS: config.json is empty; falling back to in-memory defaults (no disk writes performed).');
            } else {
                $decoded = json_decode($raw);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    error_log('HAXCMS: config.json failed to parse (' . json_last_error_msg() . '); falling back to in-memory defaults (no disk writes performed).');
                    $decoded = null;
                }
            }
        }
        if (!is_object($decoded)) {
            $decoded = $this->loadBoilerplateConfigJson();
        }
        return $decoded;
    }
    /**
     * Read-only load of the boilerplate config.json as the first-tier
     * in-memory fallback. NEVER copies or writes this file anywhere -- it is
     * only decoded into memory. Falls back to a minimal hand-built object if
     * the boilerplate itself is missing, empty, or fails to parse.
     *
     * @return stdClass a valid, non-null config object
     */
    private function loadBoilerplateConfigJson()
    {
        $boilerplatePath = HAXCMS_ROOT . '/system/boilerplate/systemsetup/config.json';
        $decoded = null;
        if (file_exists($boilerplatePath)) {
            $raw = @file_get_contents($boilerplatePath);
            if (is_string($raw) && trim($raw) !== '') {
                $decoded = json_decode($raw);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    error_log('HAXCMS: boilerplate config.json failed to parse (' . json_last_error_msg() . '); falling back to a minimal in-memory config.');
                    $decoded = null;
                }
            } else {
                error_log('HAXCMS: boilerplate config.json is missing or empty; falling back to a minimal in-memory config.');
            }
        } else {
            error_log('HAXCMS: boilerplate config.json not found; falling back to a minimal in-memory config.');
        }
        if (!is_object($decoded)) {
            $decoded = $this->minimalConfigFallback();
        }
        return $decoded;
    }
    /**
     * Minimal hand-built in-memory config object, used only when both the
     * real config.json AND the boilerplate config.json are unavailable or
     * unparseable. Kept as a plain stdClass tree (not an associative array)
     * so downstream `->` property access and bootstrapHAX.php's post-
     * construction `$HAXCMS->config->iam = true;` both keep working.
     *
     * @return stdClass minimal valid config object
     */
    private function minimalConfigFallback()
    {
        $config = new stdClass();
        $config->themes = new stdClass();
        $config->security = new stdClass();
        $config->site = new stdClass();
        $config->site->settings = new stdClass();
        $config->site->git = new stdClass();
        $config->site->static = new stdClass();
        $config->site->publishers = new stdClass();
        $config->mcp = new stdClass();
        $config->mcp->enabled = FALSE;
        $config->mcp->readOnly = TRUE;
        $config->deploymentProfile = 'single-site';
        return $config;
    }
    /**
     * Generate a UUID (RFC 4122 v4).
     *
     * Security (SEC-EXPORT): uses random_bytes (CSPRNG) instead of
     * mt_rand so identifiers are not predictable. These UUIDs are used for
     * site/node IDs and are NOT treated as secrets — they may be exposed in
     * URLs/metadata. CSPRNG output is a strict improvement over mt_rand at
     * no cost and removes the small guessability window of mt_rand.
     */
    public function generateUUID()
    {
        $bytes = random_bytes(16);
        // Set version to 4 (random UUID) in the high nibble of byte 6
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        // Set variant to RFC 4122 (10xx) in the high bits of byte 8
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf(
            '%s%s-%s-%s-%s-%s%s%s',
            str_split(bin2hex($bytes), 4)
        );
    }
    /**
     * recursively convert an object to an array, deeply
     */
    private function object_to_array($obj) {
        //only process if it's an object or array being passed to the function
        if(is_object($obj) || is_array($obj)) {
            $ret = (array) $obj;
            foreach($ret as &$item) {
                //recursively process EACH element regardless of type
                $item = $this->object_to_array($item);
            }
            return $ret;
        }
        //otherwise (i.e. for scalar values) return without modification
        else {
            return $obj;
        }
    }
    /**
     * Recursively walk request input and normalize it to a plain array tree.
     *
     * Security (SEC-SANITIZE): despite the legacy name, this does NOT sanitize for
     * output. The previous scalar branch called filter_var($value) with no
     * filter, which is FILTER_UNSAFE_RAW — a no-op that left the value
     * unchanged and gave a false impression that safePost/safeGet were safe
     * to print. They are NOT: the values here are only JSON-decoded/parsed.
     * Every consumer MUST escape at output time (htmlspecialchars, the
     * SanitizeContent DOM sanitizer, generateMachineName for filesystem/IDs,
     * prepared statements for any SQL, etc.). Behavior is intentionally kept
     * identical (scalars pass through unchanged) to avoid double-encoding
     * regressions in downstream consumers that already escape.
     */
    public function sanitizeArrayValues($values) {
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                if (is_array($values)) {
                    $values[$key] = $this->sanitizeArrayValues($value);
                }
                else if (is_object($values)) {
                    $values->{$key} = $this->sanitizeArrayValues($value);
                }
            }
            else if (is_object($value)) {
                if (is_array($values)) {
                    $values[$key] = $this->sanitizeArrayValues($value);
                }
                else if (is_object($values)) {
                    $values->{$key} = $this->sanitizeArrayValues($value);
                }
            }
            else {
                // Explicit pass-through. Do NOT add blanket escaping here —
                // it would double-encode values that consumers already escape
                // at output. Booleans are preserved; everything else passes
                // through as-is (decoded, not sanitized).
                $sanitizedValue = is_bool($value) ? $value : $value;
                if (is_array($values)) {
                    $values[$key] = $sanitizedValue;
                }
                else if (is_object($values)) {
                    $values->{$key} = $sanitizedValue;
                }
            }
        }
        return $values;
    }
    /**
     * If we are a cli
     */
    public function isCLI() {
        // Security (SEC-SESSION): decide from the SAPI only. The previous
        // fallback trusted $_SERVER['argc'], which PHP fills from the query
        // string on web SAPIs when register_argc_argv=On; a web request with
        // no SERVER_SOFTWARE (some FastCGI / container setups) could then be
        // treated as CLI and skip JWT, refresh and request-token checks.
        // Web SAPIs (apache2handler, fpm-fcgi, cgi-fcgi, cli-server) are never
        // 'cli'/'phpdbg', so request data can no longer flip this. The
        // SERVER_SOFTWARE check stays so the PHPUnit suite (which runs under
        // the cli SAPI) can force the web code path as before.
        return in_array(PHP_SAPI, array('cli', 'phpdbg'), true) && !isset($_SERVER['SERVER_SOFTWARE']);
    }
    /**
     * Security (SEC-ROUTE): explicit allowlist of form ids that may be
     * dynamically dispatched. Even though the call is bounded by method_exists,
     * an allowlist makes the intent explicit and prevents any future *Form /
     * *Value method from being accidentally reachable via a user-supplied
     * form_id. Add new forms here when they are introduced.
     */
    private function getAllowedFormIds()
    {
      return array('siteSettings');
    }
    /**
     * load form and spitting out HAXschema + values in our standard transmission method
     */
    public function loadForm($form_id, $context = array()) {
      $fields = array();
      $value = new stdClass();
      // Security (SEC-ROUTE): only dispatch known form ids.
      if (!in_array($form_id, $this->getAllowedFormIds(), true)) {
        return array(
          '__failed' => array(
            'status' => 400,
            'message' => 'Unknown form',
          )
        );
      }
      if (method_exists($this, $form_id . "Form")) {
        $fields = $this->{$form_id . "Form"}($context);
      }
      else {
        $fields = array(
          '__failed' => array(
            'status' => 500,
            'message' => $form_id . ' does not exist',
          )
        );
      }
      if (method_exists($this, $form_id . "Value")) {
        $value = $this->{$form_id . "Value"}($context);
      }
      // ensure values are set for the hidden internal fields
      $value->haxcms_form_id = $form_id;
      $value->haxcms_form_token = $this->getRequestToken($form_id);
      return array(
        'fields' => $fields,
        'value' => $value,
      );
    }
    /**
     * Process the form submission data
     */
    public function processForm($form_id, $params, $context = array()) {
      // Security (SEC-ROUTE): only dispatch known form ids.
      if (!in_array($form_id, $this->getAllowedFormIds(), true)) {
        return array(
          '__failed' => array(
            'status' => 400,
            'message' => 'Unknown form',
          )
        );
      }
      // make sure we have the original value / key pairs for the form
      if (method_exists($this, $form_id . "Value")) {
        $value = $this->{$form_id . "Value"}($context);

      }
      else {
        $fields = array(
          '__failed' => array(
            'status' => 500,
            'message' => $form_id . ' does not exist',
          )
        );
      }
    }
    /**
     * Magic function that will convert foo.bar.zzz into $obj->foo->bar->zzz with look up.
     */
    private function deepObjectLookUp($obj, $path) {
      return array_reduce(explode('-', $path), function ($o, $p) { return is_numeric($p) ? ($o[$p] ?? null) : ($o->$p ?? null); }, $obj);
    }

    /**
     * Return the form for the siteSettings
     */
    private function siteSettingsForm($context) {
      $site = $this->loadSite($context['site']['name']);
      return $this->config->site->fields;
    }
    /**
     * Return the form for the siteSettings
     */
    private function siteSettingsValue($context) {
      $site = $this->loadSite($context['site']['name']);
      // passing in as JSON for sanity
      $jsonResponse = json_decode('{
        "manifest": {
          "site": {
            "manifest-title": null,
            "manifest-description": null,
            "manifest-metadata-site-homePageId": null,
            "manifest-metadata-site-domain": null,
            "manifest-metadata-site-tags": null,
            "manifest-metadata-site-logo": null
          },
          "theme": {
            "manifest-metadata-theme-element": null,
            "manifest-metadata-theme-variables-image": null,
            "manifest-metadata-theme-variables-imageAlt": null,
            "manifest-metadata-theme-variables-imageLink": null,
            "manifest-metadata-theme-variables-hexCode": null,
            "manifest-metadata-theme-variables-cssVariable": null,
            "manifest-metadata-theme-variables-palette": null,
            "manifest-metadata-theme-variables-icon": null,
            "manifest-metadata-theme-designSystem": null
          },
          "author": {
            "manifest-license": null,
            "manifest-metadata-author-image": null,
            "manifest-metadata-author-name": null,
            "manifest-metadata-author-email": null,
            "manifest-metadata-author-socialLink": null
          },
          "seo": {
            "manifest-metadata-site-settings-private": null,
            "manifest-metadata-site-settings-canonical": true,
            "manifest-metadata-site-settings-lang": null,
            "manifest-metadata-site-settings-pathauto": null,
            "manifest-metadata-site-settings-publishPagesOn": true,
            "manifest-metadata-site-settings-sw": null,
            "manifest-metadata-site-settings-forceUpgrade": null,
            "manifest-metadata-site-settings-pageCache": null,
            "manifest-metadata-site-settings-gaID": null
          }
        }
      }');
      // this will process the form values and engineer them out of
      // the manifest based on key location to value found there (if any)
      return $this->populateManifestValues($site, $jsonResponse);
    }
    /**
     * Populate values based on the structure of the form schema values
     * established previously. This REQUIRES that the key in the end
     * is a string in the form of "manifest-what-ever-value-this-needs"
     * which it then takes ANY structure and recursively populates it
     * with the appropriate values to match
     */
    private function populateManifestValues($site, $manifestKeys) {
      foreach ($manifestKeys as $key => $value) {
        // cascade of our methodology for building out forms
        // which peg to the internal workings of JSON outline schema
        // while still being presented in a visually agnostic manner
        // this is some crazy S..
        // test if we have deeper items to traverse at this level
        if (!is_string($value) && count((array)$value) > 0 && !is_bool($value)) {
          $manifestKeys->{$key} = $this->populateManifestValues($site, $value);
        }
        else if (is_string($key) && $lookup = $this->deepObjectLookUp($site, $key)) {
          $manifestKeys->{$key} = $lookup;
        }
      }
      // @todo needs to not be a hack :p
      if (isset($manifestKeys->{"manifest-metadata-theme-variables-cssVariable"})) {
        $manifestKeys->{"manifest-metadata-theme-variables-cssVariable"} = str_replace("-7", "", str_replace("--simple-colors-default-theme-", "", $manifestKeys->{"manifest-metadata-theme-variables-cssVariable"}));
      }
      return $manifestKeys;
    }
    /**
     * Get input method for HAXSchema based on a data type
     * @var $type [string]
     */
    public function getInputMethod($type = null) {
      switch ($type) {
        case 'string':
          return 'textfield';
        break;
        case 'number':
          return 'number';
        break;
        case 'date':
          return 'datepicker';
        break;
        case 'boolean':
          return 'boolean';
        break;
        default:
          return 'textfield';
        break;
      }
    }
    /**
     * Get the current version number
     */
    public function getHAXCMSVersion()
    {
      $version = &$this->staticCache(__FUNCTION__);
      if (!isset($version)) {
        $versionFiles = array(
          HAXCMS_ROOT . '/.version',
          HAXCMS_ROOT . '/VERSION.txt',
        );
        foreach ($versionFiles as $vFile) {
          if (file_exists($vFile)) {
            $version = trim((string) filter_var(file_get_contents($vFile)));
            break;
          }
        }
        // an install with no version file (a git checkout, a HAXiam deploy)
        // answers the version its package.json carries, never null
        if (!isset($version) || $version === '') {
          $version = null;
          $package = HAXCMS_ROOT . '/package.json';
          if (file_exists($package)) {
            $json = json_decode(file_get_contents($package));
            if (is_object($json) && isset($json->version) && is_string($json->version) && $json->version !== '') {
              $version = $json->version;
            }
          }
        }
      }
      return $version;
    }
    /**
     * Load theme location data as mix of config and system
     */
    public function getThemes()
    {
        return $this->config->themes;
    }
    /**
     * Build valid JSON Schema for the config we have knowledge of
     */
    public function getConfigSchema()
    {
        $schema = new stdClass();
        $schema->{'$schema'} = "http://json-schema.org/schema#";
        $schema->title = "HAXCMS Config";
        $schema->type = "object";
        $schema->properties = new stdClass();
        $schema->properties->publishing = new stdClass();
        $schema->properties->publishing->title = "Publishing settings";
        $schema->properties->publishing->type = "object";
        $schema->properties->publishing->properties = new stdClass();
        $schema->properties->apis = new stdClass();
        $schema->properties->apis->title = "API Connectivity";
        $schema->properties->apis->type = "object";
        $schema->properties->apis->properties = new stdClass();
        // establish some defaults if nothing set internally
        $publishing = array(
            'vendor' => array(
                'name' => 'Vendor',
                'description' =>
                    'Name for this provided (github currently supported)',
                'value' => 'github'
            ),
            'branch' => array(
                'name' => 'Branch',
                'description' =>
                    'Project code branch (like master or gh-pages)',
                'value' => 'gh-pages'
            ),
            'url' => array(
                'name' => 'Repo url',
                'description' =>
                    'Base address / organization that new sites will be saved under',
                'value' => 'git@github.com:elmsln'
            ),
            'user' => array(
                'name' => 'User / Org',
                'description' => 'User name or organization to publish to',
                'value' => ''
            ),
            'email' => array(
                'name' => 'Email',
                'description' => 'Email address of your github account',
                'value' => ''
            ),
            'pass' => array(
                'name' => 'Password',
                'description' =>
                    'Only use this if you want to automate SSH key setup. This is not stored',
                'value' => ''
            )
        );
        // publishing
        foreach ($publishing as $key => $value) {
            $props = new stdClass();
            $props->title = $value['name'];
            $props->type = 'string';
            if (isset($this->config->site->git->{$key})) {
                $props->value = $this->config->site->git->{$key};
            } else {
                $props->value = $value['value'];
            }
            $props->component = new stdClass();
            $props->component->name = "paper-input";
            $props->component->valueProperty = "value";
            $props->component->slot =
                '<div slot="suffix">' . $value['description'] . '</div>';
            if ($key == 'pass') {
                $props->component->attributes = new stdClass();
                $props->component->attributes->type = 'password';
            }
            if ($key == 'pass' && isset($this->config->site->git->user)) {
                // keep moving but if we already have a user name we don't need this
                // we only ask for a password on the very first run through
                $schema->properties->publishing->properties->user->component->slot =
                    '<div slot="suffix">Set, to change this manually edit _config/config.json.</div>';
                $schema->properties->publishing->properties->user->component->attributes = new stdClass();
                $schema->properties->publishing->properties->user->component->attributes->disabled =
                    'disabled';
                $schema->properties->publishing->properties->email->component->attributes = new stdClass();
                $schema->properties->publishing->properties->email->component->attributes->disabled =
                    'disabled';
                $schema->properties->publishing->properties->email->component->slot =
                    '<div slot="suffix">Set, to change this manually edit _config/config.json.</div>';
            } else {
                $schema->properties->publishing->properties->{$key} = $props;
            }
        }
        // API keys
        $hax = new HAXAppStoreService();
        $apiDocs = $hax->baseSupportedApps();
        foreach ($apiDocs as $key => $value) {
            $props = new stdClass();
            $props->title = $key;
            $props->type = 'string';
            // if we have this value loaded internally then set it
            if (isset($this->config->appStore->apiKeys->{$key})) {
                $props->value = $this->config->appStore->apiKeys->{$key};
            }
            $props->component = new stdClass();
            // look for our documentation object name
            if (isset($apiDocs[$key])) {
                $props->title = $apiDocs[$key]['name'];
                $props->component->slot =
                    '<div slot="suffix"><a href="' .
                    $apiDocs[$key]['docs'] .
                    '" target="_blank">See ' .
                    $props->title .
                    ' developer docs.</a></div>';
            }
            $props->component->name = "paper-input";
            $props->component->valueProperty = "value";
            $schema->properties->apis->properties->{$key} = $props;
        }
        return $schema;
    }
    /**
     * Write configuration to the config file
     */
    private function saveConfigFile()
    {
        return @file_put_contents(
            $this->configDirectory . '/config.json',
            json_encode($this->config, JSON_PRETTY_PRINT)
        );
    }
    // russia strikes again
    // https://stackoverflow.com/questions/3872423/php-problem-with-russian-language
    public function html_to_obj($html) {
      $dom = new DOMDocument();
      if (function_exists('mb_encode_numericentity')) {
        $html = mb_encode_numericentity(
          $html,
          array(0x80, 0x10FFFF, 0, 0x10FFFF),
          'UTF-8'
        );
      }
      $dom->loadHTML($html);
      return $this->element_to_obj($dom->documentElement);
    }
    public function element_to_obj($element) {
      $obj = array( "tag" => $element->tagName );
      foreach ($element->attributes as $attribute) {
          $obj[$attribute->name] = $attribute->value;
      }
      foreach ($element->childNodes as $subElement) {
          if ($subElement->nodeType == XML_TEXT_NODE) {
              $obj["html"] = $subElement->wholeText;
          }
          else {
              $obj["children"][] = $this->element_to_obj($subElement);
          }
      }
      return $obj;
  }
    /**
     * parse attributes out of an HTML tag in a safer manner
     */
    public function parse_attributes($attr) {
      $atList = [];
      if (preg_match_all('/\s*(?:([a-z0-9-]+)\s*=\s*"([^"]*)")|(?:\s+([a-z0-9-]+)(?=\s*|>|\s+[a..z0-9]+))/i', $attr, $m)) {
        for ($i = 0; $i < count($m[0]); $i++) {
          if ($m[3][$i])
            $atList[$m[3][$i]] = null;
          else
            $atList[$m[1][$i]] = $m[2][$i];
        }
      }
      return $atList;
    }
    /**
     * Helper for parsing out and returning page-break's in a body of content
     * to help support HAX multi-page editing / outlining capabilities
     */
    public function pageBreakParser($body = '<page-break></page-break>') {
      $body .= '<page-break fakeendcap="fakeendcap"></page-break>';
      $pageData = [];
      // match all pages + content
      preg_match_all("/(<page-break([\s\S]*?)>([\s\S]*?)<\/page-break>)([\s\S]*?)(?=<page-break)/", $body, $matches);
      foreach($matches[0] as $i => $match) {
        // expand bare boolean attributes (published, locked) wherever they
        // sit in the tag, but never inside a quoted value such as a title,
        // and never when a value follows (published = "" stays as written).
        // Mirrors the NodeJS pageBreakParser fix (haxcms-nodejs PR #44).
        $attrText = preg_replace_callback(
          '/("[^"]*")|(\s)(published|locked)(?!\s*=)(?=\s|\/|$)/',
          function ($m) {
            if ($m[1] !== '') {
              return $m[1];
            }
            return $m[2] . $m[3] . '="' . $m[3] . '"';
          },
          $matches[2][$i]
        );
        $content = "<div " . $attrText . "></div>";
        $attrs = @$this->parse_attributes($content);
        $pageData[$i] = array(
            "content" => $matches[4][$i],
            // this assumes that the attributes are well formed; make sure front end did this
            // even for boolean attributes
            "attributes" => $attrs
        );
      }
      return $pageData;
    }
    /**
     * Generate a valid HAX App store specification schema for connecting to this site via JSON.
     */
    public function siteConnectionJSON($siteToken = '', $siteName = '')
    {
        $normalizedSiteName = trim((string) $siteName);
        $browseEndPoint = 'x/api/v1/files';
        if ($normalizedSiteName !== '' && !SingleSite::is($this, $normalizedSiteName)) {
          $browseEndPoint =
            $this->sitesDirectory .
            '/' .
            rawurlencode($normalizedSiteName) .
            '/x/api/v1/files';
        }
        $connection = array(
          'details' => array(
            'title' => 'Local files',
            // marks the site's own file store for the editor (the tray's
            // Files view, uploads, Merlin's media search order);
            // haxcms-nodejs sends it too
            'siteFiles' => true,
            'icon' => 'perm-media',
            'color' => 'light-blue',
            'author' => 'HAXCMS',
            'description' => 'HAXCMS integration for HAX',
            'tags' => array('media', 'hax'),
          ),
          'connection' => array(
            'protocol' => $this->protocol,
            'url' => $this->domain . $this->basePath,
            'headers' => array(
              'X-HAXCMS-Site-Token' => (string) $siteToken,
            ),
            'operations' => array(
              'browse' => array(
                'method' => 'GET',
                'endPoint' => $browseEndPoint,
                'pagination' => array(
                  'style' => 'link',
                  'props' => array(
                    'first' => 'page.first',
                    'next' => 'page.next',
                    'previous' => 'page.previous',
                    'last' => 'page.last',
                  ),
                ),
                'search' => array(
                  'filename' => array(
                    'title' => 'File name',
                    'type' => 'string',
                  ),
                ),
                'data' => array(
                  '__HAXAPPENDUPLOADENDPOINT__' => true,
                ),
                'resultMap' => array(
                  'defaultGizmoType' => 'image',
                  'items' => 'data.files',
                  'preview' => array(
                    'title' => 'name',
                    'details' => 'mimetype',
                    'image' => 'fullUrl',
                    'id' => 'uuid',
                  ),
                  'gizmo' => array(
                    'source' => 'url',
                    'id' => 'uuid',
                    'title' => 'name',
                    'mimetype' => 'mimetype',
                  ),
                ),
              ),
              'add' => array(
                'method' => 'POST',
                'endPoint' => $browseEndPoint,
                'acceptsGizmoTypes' => $this->acceptedHAXFileTypes,
                'resultMap' => array(
                  'item' => 'data.file',
                  'defaultGizmoType' => 'image',
                  'gizmo' => array(
                    'source' => 'url',
                    'id' => 'uuid',
                  ),
                ),
              ),
            ),
          ),
        );
        return json_encode($connection);
    }
    /**
     * Generate appstore connection information. This has to happen at run time.
     * to get into account _config / environmental overrides
     */
    public function appStoreConnection($siteToken = NULL, $siteName = '') {
        $connection = new stdClass();
        // support for remote appstores if a developer overrides the location
        // of the appstore then we can't assume it exists on this server
        if (
          $this->appStoreFile == $this->systemRequestBase . '/generateAppStore' ||
          $this->appStoreFile == $this->systemRequestBase . '/v1/integrations/app-store'
        ) {
          $normalizedBasePath = rtrim((string) $this->basePath, '/');
          $connection->url =
            ($normalizedBasePath === '' ? '' : $normalizedBasePath . '/') .
            'system/api/v1/integrations/app-store';
          $connection->params = new stdClass();
          $connection->params->siteName = trim((string) $siteName);
          $connection->headers = new stdClass();
          $connection->headers->{'X-HAXCMS-Site-Token'} = trim((string) $siteToken);
        }
        else {
          $connection->url = $this->appStoreFile;
        }
        return $connection;
    }
    /**
     * Return the active URI if it exists
     */
    public function getURI() {
      if (isset($_SERVER['SCRIPT_URI'])) {
        return $_SERVER['SCRIPT_URI'];
      }
    }
    /**
     * Return the active domain if it exists
     */
    public function getDomain() {
      // The request's host as resolved at bootstrap (resolveTrustedHost when
      // trustedProxies / allowedHosts are configured, else the Host header),
      // port included; null outside a web request. haxcms-nodejs
      // HAXCMS.getDomain resolves the same host (haxtheweb/issues#3394).
      if (is_string($this->domain) && $this->domain !== '') {
        return 'https://' . $this->domain;
      }
      return null;
    }
    /**
     * Load wc-registry.json relative to the site in question
     */
    public function getWCRegistryJson($site, $base = './') {
      $wcMap = &$GLOBALS['HAXCMS']->staticCache(__FUNCTION__ . $site->manifest->metadata->site->name . $base);
      if (!isset($wcMap)) {
        // need to make the request relative to site
        if ($base == './') {
          // possible this comes up empty
          if (file_exists($site->directory . '/' . $site->manifest->metadata->site->name . '/wc-registry.json')) {
            $wcPath = $site->directory . '/' . $site->manifest->metadata->site->name . '/wc-registry.json';
          }
          else {
            $wcPath = HAXCMS_ROOT . '/wc-registry.json';            
          }
        }
        else {
          $wcPath = $base . 'wc-registry.json';
        }
        // support private IP space by avoiding remote fetches while
        // still allowing local wc-registry.json reads
        $isRemoteWcPath = (preg_match('/^https?:\\/\\//', $wcPath) === 1);
        if (!$isRemoteWcPath || !defined('IAM_PRIVATE_ADDRESS_SPACE')) {
          $wcRegistryRaw = @file_get_contents($wcPath);
          if ($wcRegistryRaw !== false) {
            $decodedWcMap = json_decode($wcRegistryRaw);
            if (is_object($decodedWcMap)) {
              $wcMap = $decodedWcMap;
            }
          }
        }
        if (!is_object($wcMap)) {
          $wcMap = new stdClass();
        }
      }
      return $wcMap;
    }
    /**
     * Load wc-registry-graph.json relative to the site in question.
     *
     * Build artifact emitted by the ubiquity gulp `wc-autoloader` task; maps
     * every module path to an index and stores the static-import adjacency
     * so backends can emit accurate, capped modulepreload hints. Decoded as
     * an associative array: { paths: [...], adj: {"idx": [impIdx,...]},
     * tags: {"tagName": entryIdx} }. NOT fetched by the browser.
     */
    public function getWCRegistryGraphJson($site, $base = './') {
      $graph = &$GLOBALS['HAXCMS']->staticCache(__FUNCTION__ . $site->manifest->metadata->site->name . $base);
      if (!isset($graph)) {
        // need to make the request relative to site
        if ($base == './') {
          // possible this comes up empty
          if (file_exists($site->directory . '/' . $site->manifest->metadata->site->name . '/wc-registry-graph.json')) {
            $gPath = $site->directory . '/' . $site->manifest->metadata->site->name . '/wc-registry-graph.json';
          }
          else {
            $gPath = HAXCMS_ROOT . '/wc-registry-graph.json';
          }
        }
        else {
          $gPath = $base . 'wc-registry-graph.json';
        }
        // support private IP space by avoiding remote fetches while
        // still allowing local wc-registry-graph.json reads
        $isRemoteGPath = (preg_match('/^https?:\\/\\//', $gPath) === 1);
        if (!$isRemoteGPath || !defined('IAM_PRIVATE_ADDRESS_SPACE')) {
          $graphRaw = @file_get_contents($gPath);
          if ($graphRaw !== false) {
            $decodedGraph = json_decode($graphRaw, true);
            if (is_array($decodedGraph)) {
              $graph = $decodedGraph;
            }
          }
        }
        if (!is_array($graph)) {
          $graph = array();
        }
      }
      return $graph;
    }
    /**
     * Build the ordered, deduped list of registry-relative module paths to
     * modulepreload for the render-critical shell + active theme.
     *
     * Caps at $cap links (default 12) and depth <= 2 (entries + their direct
     * imports), per Google/web.dev guidance: preload entry points + direct
     * top-level chunks for above-the-fold render+hydrate only, never deep
     * sub-dependency graphs. Falls back to the fixed shell entry list when
     * the graph artifact is absent (older CDN builds / older backends), so
     * graceful degradation is automatic.
     *
     * @return string[] registry-relative paths (e.g. "@haxtheweb/.../x.js")
     */
    public function buildShellModulepreloadPaths($site, $base = './', $themePath = '', $cap = 12) {
      $shellEntries = array(
        '@haxtheweb/wc-autoload/wc-autoload.js',
        '@haxtheweb/dynamic-import-registry/dynamic-import-registry.js',
        '@haxtheweb/haxcms-elements/lib/core/haxcms-site-builder.js',
        '@haxtheweb/haxcms-elements/lib/core/haxcms-site-store.js',
        '@haxtheweb/haxcms-elements/lib/core/haxcms-site-router.js',
        '@haxtheweb/haxcms-elements/lib/core/HAXCMSThemeWiring.js',
        '@haxtheweb/haxcms-elements/lib/core/HAXCMSLitElementTheme.js',
      );
      if ($themePath) {
        $themePath = (string) $themePath;
        // only registry-relative theme paths (e.g. "@haxtheweb/...") belong
        // in this list; custom theme paths (./custom/build/custom.es6.js) are
        // site-relative and must never gain the build/es6/node_modules/ prefix
        if (
          strpos($themePath, '@') === 0 &&
          !in_array($themePath, $shellEntries, true)
        ) {
          $shellEntries[] = $themePath;
        }
      }
      $graph = $this->getWCRegistryGraphJson($site, $base);
      // graceful degradation: no graph artifact -> fixed shell list as before
      if (!isset($graph['paths']) || !isset($graph['adj'])) {
        return $shellEntries;
      }
      $paths = $graph['paths'];
      $adj = $graph['adj'];
      // map path -> index for O(1) lookup
      $pathToIdx = array();
      foreach ($paths as $i => $p) {
        $pathToIdx[(string) $p] = $i;
      }
      $result = array();
      $seen = array();
      // depth 0: entries in the prioritized order given (entry > all)
      foreach ($shellEntries as $e) {
        $e = (string) $e;
        if (!isset($seen[$e])) {
          $seen[$e] = true;
          $result[] = $e;
        }
      }
      // depth 1: direct imports of entries, deduped, until the cap is hit.
      // shared core (lit/DDD/mobx) naturally surfaces first since the earliest
      // entries import it, which matches the "entry > shared core > deps"
      // priority without an explicit sharedness pass.
      foreach ($shellEntries as $e) {
        if (count($result) >= $cap) {
          break;
        }
        $e = (string) $e;
        if (isset($pathToIdx[$e])) {
          $idx = (string) $pathToIdx[$e];
          if (isset($adj[$idx]) && is_array($adj[$idx])) {
            foreach ($adj[$idx] as $impIdx) {
              if (count($result) >= $cap) {
                break;
              }
              $impPath = isset($paths[$impIdx]) ? (string) $paths[$impIdx] : '';
              if ($impPath && !isset($seen[$impPath])) {
                $seen[$impPath] = true;
                $result[] = $impPath;
              }
            }
          }
        }
      }
      return $result;
    }
    /**
     * Resolve a content tag name to its registry-relative entry path via the
     * flat wc-registry.json. Returns false when the tag is not registered.
     * Centralizes the lookup so getSiteMetadata can dedup content-tag
     * preloads against the shell set without re-reading the registry.
     */
    public function getContentTagPath($site, $base, $tag) {
      $wcMap = $this->getWCRegistryJson($site, $base);
      $tag = (string) $tag;
      if (isset($wcMap->{$tag})) {
        return (string) $wcMap->{$tag};
      }
      return false;
    }
    /**
     * Request URI resolution
     */
    public function request_uri() {
      if (isset($_SERVER['REQUEST_URI'])) {
        $uri = $_SERVER['REQUEST_URI'];
      }
      else {
        if (isset($_SERVER['argv'])) {
          $uri = $_SERVER['SCRIPT_NAME'] . '?' . $_SERVER['argv'][0];
        }
        elseif (isset($_SERVER['QUERY_STRING'])) {
          $uri = $_SERVER['SCRIPT_NAME'] . '?' . $_SERVER['QUERY_STRING'];
        }
        else {
          $uri = $_SERVER['SCRIPT_NAME'];
        }
      }
      $uri = '/' . ltrim($uri, '/');
      return $uri;
    }
    // load a site based on the name at a path
    public function loadSiteFromConfig($dir) {
      // dir is the location of the config file which is sitting in a site
      // this means the basename is the name of the site and that the path
      // value is the directory that the base lives within
      $name = basename($dir);
      $path = dirname($dir);
      $site = new HAXCMSSite();
      // check for an environment variable dictating the <base> tag
      // this ensures the PWA nature of the system will load successfully based on
      // a vanity URL being supplied
      $base = getenv('HAXSITE_BASE_URL');
      // if no base supplied we need to assume to do the HAXcms /sites/{name} alignment
      // naming conventioin for the base
      if (!$base) {
        $base = $this->basePath . $this->sitesDirectory . '/';
      }
      $site->load($path, $base, $name);
      return $site;
    }
    /**
     * Load a site off the file system with option to create
     */
    public function loadSite($name, $create = false, $domain = null, $build = null)
    {
        $tmpname = urldecode($name);
        $tmpname = $this->cleanTitle($tmpname, false);
        // Security (SEC-PATH): mirrors haxcms-nodejs. A name
        // that collapses to the sites directory itself ("/", "//") is not a
        // site; cleanTitle already strips "..", so this is the only way a
        // cleaned name can fail to name a child folder
        if (trim($tmpname, '/') === '') {
            return false;
        }
        // check if this exists, load but fallback for creating on the fly
        if (
            is_dir(
                HAXCMS_ROOT . '/' . $this->sitesDirectory . '/' . $tmpname
            ) &&
            !$create
        ) {
            $site = new HAXCMSSite();
            $site->load(HAXCMS_ROOT . '/' . $this->sitesDirectory,
                $this->basePath . $this->sitesDirectory . '/',
                $tmpname);
            if ($site && isset($site->manifest->metadata->site->name)) {
              $siteDirectoryPath = $site->directory . '/' . $site->manifest->metadata->site->name;
              // sanity checks to ensure we'll actually deliver a site
              if (!is_link($siteDirectoryPath . '/wc-registry.json')) {
                @symlink(
                    '../../wc-registry.json',
                    $siteDirectoryPath . '/wc-registry.json'
                );
              }
              // make the graph artifact (server-side modulepreload hints)
              // available at the site level next to wc-registry.json
              if (!is_link($siteDirectoryPath . '/wc-registry-graph.json')) {
                @symlink(
                    '../../wc-registry-graph.json',
                    $siteDirectoryPath . '/wc-registry-graph.json'
                );
              }
              if (!is_link($siteDirectoryPath . '/build')) {
                if (is_dir($siteDirectoryPath . '/build')) {
                  $GLOBALS['fileSystem']->remove([$siteDirectoryPath . '/build']);
                }
                @symlink('../../build', $siteDirectoryPath . '/build');
                if (!is_link($siteDirectoryPath . '/dist')) {
                    @symlink('../../dist', $siteDirectoryPath . '/dist');
                }
                if (!is_link($siteDirectoryPath . '/node_modules')) {
                  @symlink(
                      '../../node_modules',
                      $siteDirectoryPath . '/node_modules'
                  );
                }
              }
            }
            // haxtheweb/issues#3549: refresh managed files once per HAXcms
            // change; runs first so a legacy bootstrap is usually replaced
            // by it already
            $site->maybeRefreshManagedFiles();
            $site->maybeUpgradeLegacyBootstrap();
            return $site;
        } elseif ($create) {
            // a HAXcms that holds one site never makes a second
            if (SingleSite::refusal($this) !== null) {
                return false;
            }
            // attempt to create site
            return $this->createSite($name, $domain, null, $build);
        } elseif (isset($GLOBALS["HAXcmsInDocker"]) && $name == "html") {
          // we're in a docker container, howay!
          $site = new HAXCMSSite();
          $site->loadInDocker(HAXCMS_ROOT);
          return $site;
        }
        return false;
    }
    /**
     * Attempt to create a new site on the file system
     *
     * @var $name name of the new site to create
     * @var $domain optional domain name to utilize during setup
     * @var $git git object details
     *
     * @return boolean true for success, false for failed
     */
    private function createSite($name, $domain = null, $git = null, $build = null)
    {
        // try and make the folder
        $site = new HAXCMSSite();
        // see if we can get a remote setup on the fly
        if (!isset($git->url) && isset($this->config->site->git)) {
            $git = $this->config->site->git;
            // getting really into fallback mode here
            if (isset($git->url)) {
                $git->url .= '/' . $name . '.git';
            }
        }

        if (
            $site->newSite(
                HAXCMS_ROOT . '/' . $this->sitesDirectory,
                $this->basePath . $this->sitesDirectory . '/',
                $name,
                $git,
                $domain,
                $build
            )
        ) {
            return $site;
        }
        return false;
    }
    /**
     * Validate a security token
     */
    public function validateRequestToken($token = null, $value = '')
    {
        if ($this->isCLI()) {
            return TRUE;
        }
        // default token is POST
        if ($token == null && isset($_POST['token'])) {
          $token = $_POST['token'];
        }
        if ($token != null) {
          $normalizedValue = $this->normalizeIAMTokenValue($value);
          // Security (SEC-SESSION): constant-time, type-strict compare.
          if ($this->safeStringCompare($this->getRequestToken($normalizedValue), is_string($token) ? $token : '')) {
            return TRUE;
          }
        }
        return FALSE;
    }
    /**
     * In IAM mode, bind user-scoped token checks to the authenticated principal
     * instead of fallback active-user values.
     */
    private function normalizeIAMTokenValue($value = '') {
      if (!(isset($this->config->iam) && $this->config->iam)) {
        return $value;
      }
      if (!is_string($value) || $value == '') {
        return $value;
      }
      $tokenUser = $this->getRequestTokenUserName();
      if (is_null($tokenUser) || $tokenUser == '') {
        return $value;
      }
      $activeUser = $this->getActiveUserName();
      if (is_null($activeUser) || $activeUser == '' || $activeUser === $tokenUser) {
        return $value;
      }
      if ($value === $activeUser) {
        return $tokenUser;
      }
      $activePrefix = $activeUser . ':';
      if (strpos($value, $activePrefix) === 0) {
        return $tokenUser . ':' . substr($value, strlen($activePrefix));
      }
      return $value;
    }
    /**
     * Generate machine name (for folder names, usernames - must be filesystem safe)
     */
    public function generateMachineName($name) {
        // Remove null bytes
        $name = str_replace(chr(0), '', $name);
        
        // URL decode to catch encoded traversal attempts
        $name = urldecode($name);
        
        // Remove any path traversal sequences completely
        $name = preg_replace('/\.{2,}/', '', $name);  // Remove .. sequences
        $name = preg_replace('/[\\/]/', '', $name);  // Remove all slashes
        
        // Only allow alphanumeric, hyphens, and underscores
        $name = preg_replace('/[^a-zA-Z0-9_-]+/', '-', $name);
        
        // Clean up multiple consecutive hyphens/underscores
        $name = preg_replace('/[-_]{2,}/', '-', $name);
        
        // Remove leading/trailing hyphens/underscores
        $name = trim($name, '-_');
        
        // Convert to lowercase
        $name = strtolower($name);
        
        // Fallback for empty result ("0" is a name, as in haxcms-nodejs;
        // empty() would treat it as empty)
        if ($name === '') {
            $name = 'default';
        }
        
        return $name;
    }
    /**
     * Generate slug name (for URLs - allows forward slashes but prevents path traversal)
     * Security (path traversal): null bytes, backslashes and dot segments
     * never survive (raw or %-encoded); only Unicode letters, digits, "_",
     * "-" and "/" remain, never at either end; empty becomes "blank".
     * Same rule as generateSlugName in haxcms-nodejs (src/lib/slugRules.js).
     */
    public function generateSlugName($name) {
      $name = is_scalar($name) ? (string) $name : '';
      // Remove null bytes
      $name = str_replace(chr(0), '', $name);
      // URL decode to catch encoded traversal attempts
      $name = urldecode($name);
      // decoded bytes may not be valid UTF-8; invalid sequences become "?"
      // (outside the allowed characters) instead of failing the /u regex
      $name = mb_scrub($name, 'UTF-8');
      // Remove ".." runs and the slashes after them, backslashes and "./"
      $name = preg_replace('/\.{2,}\/*/', '', $name);
      $name = str_replace('\\', '', $name);
      $name = str_replace('./', '', $name);
      return $this->finishSlug($name, true);
    }
    /**
     * Shared tail of cleanTitle / generateSlugName: anything but letters,
     * digits, "_", "-" and "/" becomes "-", repeated hyphens collapse,
     * lowercase, "-./" trimmed from both ends and an empty result becomes
     * "blank". Letters, digits and lowercase come from the fixed Unicode
     * tables (lib/UnicodeTables.php), not \p{L}/\p{N}/\w or mb_strtolower,
     * which follow the PCRE2 / mbstring build (haxtheweb/issues#3394).
     */
    private function finishSlug($value, $collapseSlashes)
    {
        $slug = preg_replace(UnicodeTables::notLetterOrNumberRun('_\-\/'), '-', $value);
        if (!is_string($slug)) {
            $slug = '';
        }
        $slug = preg_replace('/-{2,}/', '-', $slug);
        if ($collapseSlashes) {
            $slug = preg_replace('/\/{2,}/', '/', $slug);
        }
        $slug = trim(UnicodeTables::lowerCase($slug), '-./');
        // ensure we don't return an empty slug or it could break downstream things
        if ($slug === '') {
            $slug = 'blank';
        }
        return $slug;
    }
    /**
     * Clean up a title / sanitize the input string for file system usage
     * Security (path traversal): "./", "../" and "." never survive; only
     * Unicode letters, digits, "_", "-" and "/" remain, never at either end;
     * empty becomes "blank". Same rule as cleanTitle in haxcms-nodejs
     * (src/lib/slugRules.js).
     */
    public function cleanTitle($value, $stripPage = true)
    {
        $cleanTitle = trim(is_scalar($value) ? (string) $value : '');
        // strips off the identifies for a page on the file system
        if ($stripPage) {
            $cleanTitle = str_replace(
                'pages/',
                '',
                str_replace('/index.html', '', $cleanTitle)
            );
        }
        $cleanTitle = mb_scrub($cleanTitle, 'UTF-8');
        // remove path slashes as title cleaning is commonly used for filename purposes
        $cleanTitle = str_replace('./', '', $cleanTitle);
        $cleanTitle = str_replace('../', '', $cleanTitle);
        $cleanTitle = str_replace(' ', '-', $cleanTitle);
        return $this->finishSlug($cleanTitle, false);
    }
    /**
     * Convert configured integer values with fallback and bounds checking.
     */
    public function getIntConfigValue($value, $fallback, $min, $max)
    {
      if (!is_numeric($value)) {
        $value = $fallback;
      }
      $value = intval($value);
      if ($value < $min) {
        $value = $min;
      }
      if ($value > $max) {
        $value = $max;
      }
      return $value;
    }
    /**
     * Get validated login rate-limit settings from backend config.
     */
    public function getLoginRateLimitSettings()
    {
      $defaults = new stdClass();
      $defaults->enabled = TRUE;
      $defaults->windowMs = 15 * 60 * 1000;
      $defaults->maxAttempts = 5;
      $defaults->blockMs = 15 * 60 * 1000;
      $cfg = new stdClass();
      if (
        isset($this->config) &&
        isset($this->config->security) &&
        isset($this->config->security->loginRateLimit)
      ) {
        $cfg = $this->config->security->loginRateLimit;
      }
      $settings = new stdClass();
      $settings->enabled = $defaults->enabled;
      if (isset($cfg->enabled)) {
        $settings->enabled = $cfg->enabled === TRUE;
      }
      $settings->windowMs = $this->getIntConfigValue(
        isset($cfg->windowMs) ? $cfg->windowMs : null,
        $defaults->windowMs,
        10 * 1000,
        24 * 60 * 60 * 1000
      );
      $settings->maxAttempts = $this->getIntConfigValue(
        isset($cfg->maxAttempts) ? $cfg->maxAttempts : null,
        $defaults->maxAttempts,
        1,
        1000
      );
      $settings->blockMs = $this->getIntConfigValue(
        isset($cfg->blockMs) ? $cfg->blockMs : null,
        $defaults->blockMs,
        10 * 1000,
        24 * 60 * 60 * 1000
      );
      return $settings;
    }
    /**
     * Security (SEC-RATELIMIT): rate-limit settings for authenticated file-mutation
     * operations (saveFile / fileOperation). Mirrors getLoginRateLimitSettings
     * shape but uses `max` (count window) instead of `maxAttempts` (failed-
     * credit block). Defaults (500 ops / 5 min, 5-min block) accommodate a
     * realistic front-end bulk upload (N sequential single-file ops) while
     * bounding runaway loops / scripted abuse.
     * Config: config->security->fileOpsRateLimit.
     */
    public function getFileOpsRateLimitSettings()
    {
      $defaults = new stdClass();
      $defaults->enabled = TRUE;
      $defaults->windowMs = 5 * 60 * 1000;
      $defaults->max = 500;
      $defaults->blockMs = 5 * 60 * 1000;
      $cfg = new stdClass();
      if (
        isset($this->config) &&
        isset($this->config->security) &&
        isset($this->config->security->fileOpsRateLimit)
      ) {
        $cfg = $this->config->security->fileOpsRateLimit;
      }
      $settings = new stdClass();
      $settings->enabled = $defaults->enabled;
      if (isset($cfg->enabled)) {
        $settings->enabled = $cfg->enabled === TRUE;
      }
      $settings->windowMs = $this->getIntConfigValue(
        isset($cfg->windowMs) ? $cfg->windowMs : null,
        $defaults->windowMs,
        10 * 1000,
        24 * 60 * 60 * 1000
      );
      $settings->max = $this->getIntConfigValue(
        isset($cfg->max) ? $cfg->max : null,
        $defaults->max,
        1,
        100000
      );
      $settings->blockMs = $this->getIntConfigValue(
        isset($cfg->blockMs) ? $cfg->blockMs : null,
        $defaults->blockMs,
        10 * 1000,
        24 * 60 * 60 * 1000
      );
      return $settings;
    }
    /**
     * Budget of outside link checks (POST x/api/v1/site/check-links) per user
     * and site: `max` network checks per `windowMs`; cached answers do not
     * count. Defaults (1000 per 15 min) cover one full check of a large site
     * while keeping the server from being used to hammer other sites.
     * Config: config->security->linkCheckRateLimit { enabled, windowMs, max }.
     * Parity: haxcms-nodejs HAXCMS.getLinkCheckRateLimitSettings.
     */
    /**
     * Block changes per site per window (x/api/v1/content/:idOrSlug/blocks),
     * so a script or an AI agent driving the API cannot flood a site with
     * commits. Parity: haxcms-nodejs HAXCMS.getBlockOperationsRateLimitSettings.
     */
    public function getBlockOperationsRateLimitSettings()
    {
      $cfg = new stdClass();
      if (
        isset($this->config) &&
        isset($this->config->security) &&
        isset($this->config->security->blockOperationsRateLimit)
      ) {
        $cfg = $this->config->security->blockOperationsRateLimit;
      }
      $settings = new stdClass();
      $settings->enabled = TRUE;
      if (isset($cfg->enabled)) {
        $settings->enabled = $cfg->enabled === TRUE;
      }
      $settings->windowMs = $this->getIntConfigValue(
        isset($cfg->windowMs) ? $cfg->windowMs : null,
        60 * 1000,
        1000,
        24 * 60 * 60 * 1000
      );
      $settings->max = $this->getIntConfigValue(
        isset($cfg->max) ? $cfg->max : null,
        1000,
        1,
        100000
      );
      return $settings;
    }

    public function getLinkCheckRateLimitSettings()
    {
      $cfg = new stdClass();
      if (
        isset($this->config) &&
        isset($this->config->security) &&
        isset($this->config->security->linkCheckRateLimit)
      ) {
        $cfg = $this->config->security->linkCheckRateLimit;
      }
      $settings = new stdClass();
      $settings->enabled = TRUE;
      if (isset($cfg->enabled)) {
        $settings->enabled = $cfg->enabled === TRUE;
      }
      $settings->windowMs = $this->getIntConfigValue(
        isset($cfg->windowMs) ? $cfg->windowMs : null,
        15 * 60 * 1000,
        60 * 1000,
        24 * 60 * 60 * 1000
      );
      $settings->max = $this->getIntConfigValue(
        isset($cfg->max) ? $cfg->max : null,
        1000,
        1,
        100000
      );
      return $settings;
    }
    /**
     * Security best practice: read the trusted-proxy allowlist from
     * config->security->trustedProxies (array of IPs). When empty, no proxy
     * headers are trusted. Shared by client-IP resolution (rate limiting) and
     * Host / X-Forwarded-Proto / X-Forwarded-Host validation.
     */
    public function getTrustedProxies()
    {
      $proxies = array();
      if (
        isset($this->config) &&
        isset($this->config->security) &&
        isset($this->config->security->trustedProxies)
      ) {
        $raw = $this->config->security->trustedProxies;
        if (is_string($raw)) {
          $raw = array($raw);
        }
        if (is_array($raw)) {
          foreach ($raw as $p) {
            if (is_string($p) && trim($p) !== '') {
              $proxies[] = trim($p);
            }
          }
        }
      }
      return $proxies;
    }
    /**
     * Security best practice: return TRUE only if $ip is in the trusted-proxy
     * allowlist (exact match; list exact proxy IPs).
     */
    public function isTrustedProxy($ip)
    {
      if (!is_string($ip) || $ip === '') {
        return false;
      }
      $trusted = $this->getTrustedProxies();
      if (count($trusted) === 0) {
        return false;
      }
      return in_array($ip, $trusted, true);
    }
    /**
     * Security best practice: resolve the client IP without trusting
     * X-Forwarded-For unless the immediate peer (REMOTE_ADDR) is a configured
     * trusted proxy. Prevents header spoofing from bypassing the login
     * rate limiter. Walks XFF right-to-left past any chained trusted
     * proxies to find the first untrusted hop.
     */
    public function resolveClientIP()
    {
      $remote = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
      if (!$this->isTrustedProxy($remote)) {
        return $remote !== '' ? $remote : 'unknown';
      }
      $xff = isset($_SERVER['HTTP_X_FORWARDED_FOR']) ? (string) $_SERVER['HTTP_X_FORWARDED_FOR'] : '';
      if ($xff !== '') {
        $hops = array();
        foreach (explode(',', $xff) as $h) {
          $h = trim($h);
          if ($h !== '') {
            $hops[] = $h;
          }
        }
        for ($i = count($hops) - 1; $i >= 0; $i--) {
          if (!$this->isTrustedProxy($hops[$i])) {
            return $hops[$i];
          }
        }
        if (count($hops) > 0) {
          return $hops[0];
        }
      }
      return $remote !== '' ? $remote : 'unknown';
    }
    /**
     * Security (SEC-HEADERS): read the allowed-host allowlist from
     * config->security->allowedHosts (array of host strings, may include
     * port). When empty, host-header validation is not applied (existing
     * behavior preserved). Shared with the trusted-proxy logic.
     */
    public function getAllowedHosts()
    {
      $hosts = array();
      if (
        isset($this->config) &&
        isset($this->config->security) &&
        isset($this->config->security->allowedHosts)
      ) {
        $raw = $this->config->security->allowedHosts;
        if (is_string($raw)) {
          $raw = array($raw);
        }
        if (is_array($raw)) {
          foreach ($raw as $h) {
            if (is_string($h) && trim($h) !== '') {
              $hosts[] = trim($h);
            }
          }
        }
      }
      return $hosts;
    }
    /**
     * Security (SEC-HEADERS): resolve the request protocol trusting only
     * server-set signals (HTTPS env, REQUEST_SCHEME, the mod_rewrite `protossl`
     * env var) directly, and the client-controllable X-Forwarded-Proto header
     * ONLY when the immediate peer (REMOTE_ADDR) is a configured trusted proxy
     * (trustedProxies allowlist). Prevents an attacker who can set X-Forwarded-Proto from
     * forcing 'https' in generated URLs when not behind a proxy.
     */
    public function resolveTrustedProtocol()
    {
      $protocol = 'http';
      if (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] && !in_array(strtolower((string) $_SERVER['HTTPS']), array('off', 'no'))) {
        $protocol = 'https';
      }
      if ($protocol == 'http' && isset($_SERVER['REQUEST_SCHEME']) && strtolower((string) $_SERVER['REQUEST_SCHEME']) === 'https') {
        $protocol = 'https';
      }
      // `protossl` is set by the root .htaccess RewriteRule (server-side), so
      // it is safe to trust directly.
      // Security (SEC-SESSION): .htaccess sets protossl="" on http and "s"
      // on https, so only a non-empty value signals https (isset() was
      // always true under Apache and misdetected plain http).
      if ($protocol == 'http' && !empty($_SERVER['protossl'])) {
        $protocol = 'https';
      }
      if ($protocol == 'http') {
        $remote = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
        if (
          $this->isTrustedProxy($remote) &&
          isset($_SERVER['HTTP_X_FORWARDED_PROTO']) &&
          $_SERVER['HTTP_X_FORWARDED_PROTO'] != ''
        ) {
          $protoParts = explode(',', (string) $_SERVER['HTTP_X_FORWARDED_PROTO']);
          $candidate = strtolower(trim($protoParts[0]));
          if ($candidate === 'https') {
            $protocol = 'https';
          }
        }
      }
      return $protocol;
    }
    /**
     * Security (SEC-HEADERS): resolve the request Host, trusting
     * X-Forwarded-Host only behind a configured trusted proxy (trustedProxies allowlist)
     * and validating the resolved host against config->security->allowedHosts
     * when present (falling back to the first allowed host on mismatch).
     * When no allowlist is configured, existing behavior (use HTTP_HOST) is
     * preserved so deploys that haven't opted in are unaffected.
     */
    public function resolveTrustedHost()
    {
      $remote = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
      $trusted = $this->isTrustedProxy($remote);
      $candidate = '';
      if ($trusted && isset($_SERVER['HTTP_X_FORWARDED_HOST']) && $_SERVER['HTTP_X_FORWARDED_HOST'] != '') {
        $hostParts = explode(',', (string) $_SERVER['HTTP_X_FORWARDED_HOST']);
        $candidate = trim($hostParts[0]);
      }
      if ($candidate === '' && isset($_SERVER['HTTP_HOST']) && $_SERVER['HTTP_HOST'] != '') {
        $candidate = (string) $_SERVER['HTTP_HOST'];
      }
      $allowed = $this->getAllowedHosts();
      if (count($allowed) > 0) {
        // Security: validate the resolved host against the allowlist and fall
        // back to the first allowed host on mismatch, preventing host-header
        // injection into generated response URLs.
        if (in_array($candidate, $allowed, true)) {
          return $candidate;
        }
        return $allowed[0];
      }
      // no allowlist configured: preserve existing behavior (use the header
      // value), falling back to the bootstrap domain when no header is present.
      return $candidate !== '' ? $candidate : (is_string($this->domain) ? $this->domain : '');
    }
    /**
     * Security (SEC-SESSION): same-origin gate for cookie-authenticated,
     * state-changing session endpoints (session/refresh, session/connection-
     * test). Port of NodeJS isSameOriginRequest (refreshAccessToken.js) plus a
     * Sec-Fetch-Site check:
     *   - Sec-Fetch-Site: cross-site            -> reject (even with no Origin)
     *   - Origin (else Referer) absent          -> allow (non-browser clients;
     *                                              SameSite=Lax stays primary)
     *   - Origin/Referer unparseable / no host  -> reject
     *   - host[:port] != resolveTrustedHost()   -> reject (case-insensitive)
     * The scheme is deliberately NOT compared (parity with NodeJS): behind a
     * TLS-terminating proxy without trustedProxies config, or with protossl
     * misdetection, the server-side scheme differs from the browser's and
     * comparing it caused false 403s. A cross-site attacker can't forge the
     * host part of Origin.
     *   - otherwise                             -> allow
     * Sec-Fetch-Site values same-origin / same-site / none fall through to
     * the Origin/Referer comparison.
     */
    public function isSameOriginRequest() {
      if (isset($_SERVER['HTTP_SEC_FETCH_SITE']) && is_string($_SERVER['HTTP_SEC_FETCH_SITE'])) {
        if (strtolower(trim($_SERVER['HTTP_SEC_FETCH_SITE'])) === 'cross-site') {
          return false;
        }
      }
      return $this->isSameOriginByOriginOrReferer();
    }
    /**
     * Security (SEC-SESSION): stricter gate for a GET to a cookie-
     * authenticated, state-changing endpoint (session/refresh). The editor's
     * <jwt-login> refreshes with GET, and SameSite=Lax still sends the cookie
     * on a cross-site top-level GET navigation, which the POST rule above
     * lets through when no Origin arrives. Rule (identical in haxcms-nodejs):
     *   - Sec-Fetch-Site present  -> allow same-origin / none,
     *                                reject same-site / cross-site
     *   - absent, but Origin or Referer present -> isSameOriginRequest()
     *   - all absent              -> allow (non-browser client, e.g.
     *                                haxcms-mcp; every modern browser sends
     *                                Sec-Fetch-Site)
     */
    public function isSameOriginGetRequest() {
      if (isset($_SERVER['HTTP_SEC_FETCH_SITE']) && is_string($_SERVER['HTTP_SEC_FETCH_SITE']) && trim($_SERVER['HTTP_SEC_FETCH_SITE']) !== '') {
        $site = strtolower(trim($_SERVER['HTTP_SEC_FETCH_SITE']));
        return ($site === 'same-origin' || $site === 'none');
      }
      return $this->isSameOriginByOriginOrReferer();
    }
    /**
     * Origin (else Referer) host[:port] must match the trusted host; absent
     * both -> allow. Shared by the POST and GET gates above.
     */
    private function isSameOriginByOriginOrReferer() {
      $originHeader = '';
      if (isset($_SERVER['HTTP_ORIGIN']) && is_string($_SERVER['HTTP_ORIGIN'])) {
        $originHeader = trim($_SERVER['HTTP_ORIGIN']);
      }
      if ($originHeader === '' && isset($_SERVER['HTTP_REFERER']) && is_string($_SERVER['HTTP_REFERER'])) {
        $originHeader = trim($_SERVER['HTTP_REFERER']);
      }
      if ($originHeader === '') {
        return true;
      }
      $parsed = parse_url($originHeader);
      if (!is_array($parsed) || !isset($parsed['scheme']) || !isset($parsed['host']) || $parsed['host'] === '') {
        return false;
      }
      $originHost = $parsed['host'];
      if (isset($parsed['port'])) {
        $originHost .= ':' . $parsed['port'];
      }
      if (strtolower($originHost) !== strtolower((string) $this->resolveTrustedHost())) {
        return false;
      }
      return true;
    }
    /**
     * Timing-safe string comparison helper for credential checks.
     */
    public function safeStringCompare($stored, $submitted)
    {
      if (!is_string($stored) || !is_string($submitted)) {
        return false;
      }
      if (function_exists('hash_equals')) {
        return hash_equals($stored, $submitted);
      }
      if (strlen($stored) !== strlen($submitted)) {
        return false;
      }
      $result = 0;
      $max = strlen($stored);
      for ($i = 0; $i < $max; $i++) {
        $result |= ord($stored[$i]) ^ ord($submitted[$i]);
      }
      return $result === 0;
    }
    /**
     * Security best practice: verify a submitted password against a stored
     * credential, transparently supporting both hashed (password_hash) and
     * legacy plaintext storage. A stored value is treated as a hash when
     * password_get_info() reports a recognized algorithm; otherwise it is
     * compared in constant time as plaintext. IAM/HAXiam logins never reach
     * here (they authenticate via the haxcms-login-test event), so this only
     * governs self-hosted config.php credentials.
     */
    private function verifyStoredPassword($stored, $submitted)
    {
        if (!is_string($stored) || $stored === '' || !is_string($submitted)) {
            return false;
        }
        $info = password_get_info($stored);
        if (isset($info['algo']) && $info['algo'] !== null && $info['algo'] !== false) {
            // stored value is a password_hash() output -> verify properly
            return password_verify($submitted, $stored);
        }
        // legacy plaintext -> constant-time compare
        return $this->safeStringCompare($stored, $submitted);
    }
    /**
     * Security best practice (migration): opportunistically re-hash and
     * persist a legacy plaintext password from config.php as a password_hash
     * on the first successful plaintext login. Best-effort and non-fatal: if
     * the config file is read-only (e.g. managed/immutable deploys) the login
     * still succeeds and the value remains plaintext until it can be written.
     * Only the single password assignment line is rewritten; the rest of
     * config.php is left untouched. Called only from a verified-success path.
     */
    private function maybeUpgradePlaintextPassword($account, $submitted)
    {
        if (!is_string($account) || ($account !== 'user' && $account !== 'superUser')) {
            return;
        }
        if (!isset($this->configDirectory) || !is_string($this->configDirectory) || $this->configDirectory === '') {
            return;
        }
        if (!is_string($submitted) || $submitted === '') {
            return;
        }
        $stored = isset($this->{$account}->password) ? $this->{$account}->password : null;
        if (!is_string($stored) || $stored === '') {
            return;
        }
        // only upgrade legacy plaintext, never an existing hash
        $info = password_get_info($stored);
        if (isset($info['algo']) && $info['algo'] !== null && $info['algo'] !== false) {
            return;
        }
        $configPath = $this->configDirectory . '/config.php';
        if (!file_exists($configPath) || !is_writable($configPath)) {
            return;
        }
        $contents = @file_get_contents($configPath);
        if ($contents === false || $contents === '') {
            return;
        }
        $hash = password_hash($submitted, PASSWORD_DEFAULT);
        if ($hash === false || $hash === '') {
            return;
        }
        // Rewrite ONLY the single `$HAXCMS->{account}->password = '...';` line.
        // preg_replace_callback is used so the hash's `$` characters (bcrypt/
        // argon output) are not interpreted as regex backreferences in the
        // replacement. The hash alphabet (./A-Za-z0-9$) has no quotes, so a
        // single-quoted PHP string is safe.
        $pattern = '/^(\s*\$HAXCMS->' . preg_quote($account, '/') . '->password\s*=\s*)(["\'])(.*)\2(\s*;\s*)$/m';
        $count = 0;
        $rewritten = preg_replace_callback(
            $pattern,
            function ($m) use ($hash) {
                return $m[1] . "'" . $hash . "'" . $m[4];
            },
            $contents,
            1,
            $count
        );
        if ($count !== 1 || $rewritten === null || $rewritten === $contents) {
            return;
        }
        $ok = @file_put_contents($configPath, $rewritten, LOCK_EX);
        if ($ok !== false) {
            // keep in-memory state in sync so subsequent calls see the hash
            $this->{$account}->password = $hash;
        }
    }
    /**
     * test the active user login based on session.
     */
    public function testLogin($name, $pass, $adminFallback = false)
    {
        if (
            $this->safeStringCompare($this->user->name, $name) &&
            $this->verifyStoredPassword($this->user->password, $pass)
        ) {
            // Security best practice: migrate legacy plaintext to a hash.
            $this->maybeUpgradePlaintextPassword('user', $pass);
            return true;
        }
        // if fallback is allowed, meaning the super admin then let them in
        // the default is to strictly test for the login in question
        // the fallback being allowable is useful for managed environments
        elseif (
            $adminFallback &&
            $this->safeStringCompare($this->superUser->name, $name) &&
            $this->verifyStoredPassword($this->superUser->password, $pass)
        ) {
            // Security best practice: migrate legacy plaintext to a hash.
            $this->maybeUpgradePlaintextPassword('superUser', $pass);
            return true;
        }
        else {
            $usr = new stdClass();
            $usr->name = $name;
            $usr->password = $pass;
            $usr->adminFallback = $adminFallback;
            $usr->grantAccess = false;
            // fire custom event for things to respond to as needed
            $this->dispatchEvent('haxcms-login-test', $usr);
            return $usr->grantAccess;
        }
        return false;
    }
    /**
     * Validate that a user name that came across in a JWT decode is legit
     */
    public function validateUser($name)
    {
        if (
            $this->user->name === $name
        ) {
            return true;
        }
        elseif (
            $this->superUser->name === $name
        ) {
            return true;
        }
        else {
            $usr = new stdClass();
            $usr->name = $name;
            $usr->grantAccess = false;
            // fire custom event for things to respond to as needed
            // this is for SaaS providers to provide global validation
            $this->dispatchEvent('haxcms-validate-user', $usr);
            return $usr->grantAccess;
        }
        return false;
    }
    /**
     * Get the active user name for the current transaction: prefer the
     * authenticated principal (Bearer/Basic resolved by getAuthenticatedUserName)
     * and fall back to the configured user/superUser. Mirrors getRequestTokenUserName's
     * preference order so the internal request-token dual-gate on legacy ops
     * (listSites/cloneSite/archiveSite/downloadSite/downloadSiteSkeleton/
     * saveSiteAsTemplate) validates against the actual caller in HAXiam tenant
     * contexts, not the static config user.
     */
    public function getActiveUserName() {
      $authenticatedUser = $this->getAuthenticatedUserName();
      if (!is_null($authenticatedUser) && $authenticatedUser != '') {
        return $authenticatedUser;
      }
      if ($this->user->name != null && $this->user->name != '') {
        return $this->user->name;
      }
      elseif (isset($this->superUser->name)) {
        return $this->superUser->name;
      }
    }
    /**
     * Resolve the user identity to bind request tokens to.
     * Prefer authenticated principal and fallback to active user.
     */
    public function getRequestTokenUserName() {
      $authenticatedUser = $this->getAuthenticatedUserName();
      if (!is_null($authenticatedUser) && $authenticatedUser != '') {
        return $authenticatedUser;
      }
      return $this->getActiveUserName();
    }
    /**
     * Resolve authenticated username from refresh token or JWT without ending request.
     */
    public function getAuthenticatedUserName($raw = FALSE) {
      if ($this->isCLI()) {
        return null;
      }
      $name = function ($value) use ($raw) {
        return $raw ? (string) $value : $this->generateMachineName($value);
      };
      $refreshUser = null;
      if (isset($_COOKIE['haxcms_refresh_token']) && $_COOKIE['haxcms_refresh_token'] != '') {
        $refreshTokenDecoded = $this->validateRefreshToken(FALSE);
        // Security (SEC-SESSION): a signature-valid refresh cookie is not
        // enough on its own -- it must also pass the server-side session store
        // (revoked / rotated-away / reused families are rejected) so a cookie
        // exfiltrated before logout can't keep authenticating requests.
        if (
          is_object($refreshTokenDecoded) &&
          isset($refreshTokenDecoded->user) &&
          is_string($refreshTokenDecoded->user) &&
          $refreshTokenDecoded->user != '' &&
          $this->validateUser($refreshTokenDecoded->user) &&
          $this->validateRefreshSession(
            $refreshTokenDecoded->user,
            isset($refreshTokenDecoded->family) ? $refreshTokenDecoded->family : null,
            isset($refreshTokenDecoded->jti) ? $refreshTokenDecoded->jti : null,
            isset($refreshTokenDecoded->iat) ? $refreshTokenDecoded->iat : 0
          )
        ) {
          $refreshUser = $name($refreshTokenDecoded->user);
        }
      }
      $jwtUser = null;
      $request = FALSE;
      if (isset($this->sessionJwt) && $this->sessionJwt != null && $request = $this->decodeJWT($this->sessionJwt)) {
      }
      if (
        $request != FALSE &&
        isset($request->id) &&
        // Security (SEC-SESSION): constant-time, type-strict compare.
        $this->safeStringCompare($this->getRequestToken('user'), is_string($request->id) ? $request->id : '') &&
        isset($request->user) &&
        $request->user != '' &&
        $this->validateUser($request->user)
      ) {
        $jwtUser = $name($request->user);
      }
      // If both authentication mechanisms are present, they must agree.
      if (!is_null($jwtUser) && !is_null($refreshUser) && $jwtUser !== $refreshUser) {
        return null;
      }
      // If JWT user identity is present, always prefer it.
      if (!is_null($jwtUser) && $jwtUser != '') {
        return $jwtUser;
      }
      if (!is_null($refreshUser) && $refreshUser != '') {
        return $refreshUser;
      }
      return null;
    }
    /**
     * Resolve IAM path username from request URI (/<username>/system/api/...).
     */
    public function getRequestPathUserName($raw = FALSE) {
      if (!isset($_SERVER['REQUEST_URI'])) {
        return null;
      }
      $path = parse_url($this->request_uri(), PHP_URL_PATH);
      if (!is_string($path) || $path == '') {
        return null;
      }
      $basePath = trim((string) $this->basePath);
      if ($basePath != '' && $basePath != '/') {
        $normalizedBase = '/' . trim($basePath, '/');
        if (strpos($path, $normalizedBase) === 0) {
          $path = substr($path, strlen($normalizedBase));
        }
      }
      $path = '/' . ltrim($path, '/');
      $segments = explode('/', trim($path, '/'));
      if (!is_array($segments) || !isset($segments[0]) || $segments[0] == '') {
        return null;
      }
      // non-IAM routes like /system/api/* do not include a tenant user segment
      if ($segments[0] == 'system') {
        return null;
      }
      if ($raw) {
        // same reading of the segment as bootstrapHAX (IamTenant::fromRequestUri)
        return IamTenant::isValidName($segments[0]) ? $segments[0] : null;
      }
      return $this->generateMachineName($segments[0]);
    }
    /**
     * Resolve active IAM tenant username from loaded root path.
     */
    public function getIAMTenantUserName($raw = FALSE) {
      if (!(isset($this->config->iam) && $this->config->iam)) {
        return null;
      }
      if (defined('HAXCMS_ROOT')) {
        $root = str_replace('\\', '/', HAXCMS_ROOT);
        if (preg_match('/\\/users\\/([^\\/]+)/', $root, $matches) === 1) {
          if (isset($matches[1]) && $matches[1] != '') {
            return $raw ? $matches[1] : $this->generateMachineName($matches[1]);
          }
        }
      }
      return $this->getRequestPathUserName($raw);
    }
    /**
     * Validate IAM authorization by binding authenticated principal
     * to the resolved IAM tenant identity.
     */
    public function validateIAMRouteAuthorization($requireAuthenticatedUser = TRUE) {
      $allow = array(
        'allowed' => TRUE,
        'status' => 200,
        'message' => '',
      );
      if (!(isset($this->config->iam) && $this->config->iam)) {
        return $allow;
      }
      // Security (SEC-PATH, SEC-SESSION): tenant, path and signed-in names
      // are compared exactly as written, never after machine-name
      // normalization, which maps distinct accounts (jane.doe, jane-doe,
      // jane@doe) to one value
      $tenantUser = $this->getIAMTenantUserName(TRUE);
      $pathUser = $this->getRequestPathUserName(TRUE);
      // If both are present they must agree.
      if (!is_null($tenantUser) && $tenantUser != '' && !is_null($pathUser) && $pathUser != '' && $tenantUser !== $pathUser) {
        return array(
          'allowed' => FALSE,
          'status' => 403,
          'message' => 'Access denied',
        );
      }
      $authenticatedUser = $this->getAuthenticatedUserName(TRUE);
      if (
        $requireAuthenticatedUser &&
        (is_null($authenticatedUser) || $authenticatedUser == '')
      ) {
        return array(
          'allowed' => FALSE,
          'status' => 403,
          'message' => 'Access denied',
        );
      }
      if (
        !is_null($tenantUser) &&
        $tenantUser != '' &&
        (is_null($authenticatedUser) || $authenticatedUser == '' || $authenticatedUser !== $tenantUser)
      ) {
        return array(
          'allowed' => FALSE,
          'status' => 403,
          'message' => 'Access denied',
        );
      }
      return $allow;
    }
    /**
     * Security (SEC-ROUTE): object-level authorization on a
     * named site. Authentication (user_token / bearer) is verified upstream;
     * this method ensures the authenticated user actually owns or has been
     * granted access to the named site, preventing an authenticated user from
     * cloning / archiving / downloading / saving-as-template any site by name
     * (cross-tenant breach in HAXiam, arbitrary-site access in self-hosted
     * multi-user deployments).
     *
     * - Self-hosted (non-IAM): any authenticated user can access any existing
     *   site (mirrors listSites which lists all sites without ownership
     *   filtering).
     * - HAXiam (multi-tenant): the site must exist within the authenticated
     *   user's sites directory — a real directory means owned, a symlink means
     *   shared via haxiamAddUserAccess. Reuses the _validateUserOwnsSite path
     *   convention (/var/www/sites/{user}/sites/{site}) but allows symlinks
     *   (shared access), and falls back to a HAXCMS_ROOT-derived path for
     *   non-/var/www deployments.
     */
    public function userCanAccessSite($siteName) {
      if (!is_string($siteName) || trim($siteName) === '') {
        return false;
      }
      $site = $this->loadSite($siteName);
      if (!$site || !isset($site->manifest) || !isset($site->manifest->metadata->site->name)) {
        return false;
      }
      // Self-hosted (non-IAM) mode: any authenticated user can access any
      // existing site (mirrors listSites behavior).
      if (!(isset($this->config->iam) && $this->config->iam)) {
        return true;
      }
      // HAXiam (multi-tenant) mode: verify the site is accessible to the
      // authenticated user.
      $activeUser = $this->getActiveUserName();
      if (!is_string($activeUser) || $activeUser === '') {
        return false;
      }
      $siteMachineName = $site->manifest->metadata->site->name;
      $root = str_replace('\\', '/', HAXCMS_ROOT);
      // If HAXCMS_ROOT is already scoped to the active user (site-scoped route
      // in IAM), the loaded site is from the user's directory — access granted
      // (owned or shared via symlink).
      if (preg_match('#/users/' . preg_quote($activeUser, '#') . '(/|$)#', $root)) {
        return true;
      }
      // HAXCMS_ROOT is not scoped to the active user (e.g. system route in IAM
      // mode). Check the user's sites directory explicitly. Try the production
      // /var/www/sites convention first, then derive from HAXCMS_ROOT.
      $candidates = array(
        '/var/www/sites/' . $activeUser . '/sites/' . $siteMachineName,
      );
      if (preg_match('#/users/[^/]+#', $root)) {
        $userRoot = preg_replace('#/users/[^/]+#', '/users/' . $activeUser, $root);
        $candidates[] = $userRoot . '/' . $this->sitesDirectory . '/' . $siteMachineName;
      }
      foreach ($candidates as $candidate) {
        if (file_exists($candidate)) {
          return true;
        }
      }
      return false;
    }
    /**
     * The front-end context a site page prints as globalThis.HAXCMSContext.
     * Only "php" and "published" are allowed; anything else is "php", the
     * long-standing default, so a bad value can never inject script.
     */
    public function getFrontEndContext()
    {
        $context = is_string($this->frontEndContext) ? $this->frontEndContext : '';
        return in_array($context, array('php', 'published'), true) ? $context : 'php';
    }
    /**
     * The sign-in page a site's "Log in" link opens, with the way back to this
     * site, or '' when people sign in on the site itself. The same for every
     * visitor, so a page that prints it can be cached.
     */
    public function getSiteSignInUrl($siteName)
    {
        $tenant = $this->getIAMRootTenantUserName();
        if (
            $tenant === null ||
            !is_string($siteName) ||
            preg_match('/^[A-Za-z0-9._-]+$/D', $siteName) !== 1 ||
            !is_string($this->signInAddress) ||
            preg_match('#^https?://[A-Za-z0-9.:-]+/[A-Za-z0-9./_-]*$#D', $this->signInAddress) !== 1
        ) {
            return '';
        }
        return $this->signInAddress . '?return=' . rawurlencode('/' . $tenant . '/sites/' . $siteName . '/');
    }
    /**
     * True when the request identifies (or tries to identify) a user: an
     * Authorization header, a HAXcms request token header, or the refresh
     * cookie. Mirrors NodeJS src/lib/responseCache.js requestCarriesCredentials.
     */
    public static function requestCarriesCredentials()
    {
        $headers = array(
            'HTTP_AUTHORIZATION',
            'REDIRECT_HTTP_AUTHORIZATION',
            'HTTP_X_HAXCMS_USER_TOKEN',
            'HTTP_X_HAXCMS_SITE_TOKEN',
        );
        foreach ($headers as $header) {
            if (isset($_SERVER[$header]) && is_string($_SERVER[$header]) && trim($_SERVER[$header]) !== '') {
                return true;
            }
        }
        return isset($_COOKIE['haxcms_refresh_token']);
    }
    /**
     * The Cache-Control value sendUncachedResponseHeaders() sends.
     * @param bool $sensitive the body holds user-bound data
     */
    public static function uncachedCacheControl($sensitive = false)
    {
        if ($sensitive || self::requestCarriesCredentials()) {
            return 'no-store, no-cache, must-revalidate, proxy-revalidate';
        }
        return 'private, no-cache, must-revalidate';
    }
    /**
     * Cache headers for a response that must always come fresh from the
     * server (haxtheweb/issues#3244). Static: it depends only on the request,
     * not on site or user state. Mirrors NodeJS
     * src/lib/responseCache.js setUncachedResponseHeaders, same header values.
     *
     * `no-store` keeps a response out of every cache, and it also makes
     * Chrome refuse the page a back/forward cache entry: one no-store page or
     * fetch and Back always reloads. That is only worth it when the answer
     * can hold something about a user. A request with no credentials gets an
     * answer that cannot be about anyone, so `private, no-cache` (always
     * revalidated, never in shared caches) is enough.
     *
     * @param bool $sensitive the body holds user-bound data (tokens, a JWT)
     *   whatever the request carried: always no-store
     */
    public static function sendUncachedResponseHeaders($sensitive = false)
    {
        if (headers_sent()) {
            return;
        }
        header('Cache-Control: ' . self::uncachedCacheControl($sensitive));
        header('Pragma: no-cache');
        header('Expires: 0');
        header('Surrogate-Control: no-store');
    }
    /**
     * Get a secure key based on session and two private values
     */
    public function getRequestToken($value = '')
    {
        // Security (SEC-SESSION): domain-separated key. JWTs are signed with
        // privateKey . salt directly; request tokens use a key derived from it
        // so the same secret never MACs two different kinds of message.
        $requestTokenKey = hash_hmac('sha256', 'haxcms-request-token', $this->privateKey . $this->salt);
        return $this->hmacBase64($value, $requestTokenKey);
    }
    /**
     * Read Authorization header and extract Bearer token
     */
    public function getBearerTokenFromRequest()
    {
        $authorization = '';
        if (isset($_SERVER['HTTP_AUTHORIZATION']) && $_SERVER['HTTP_AUTHORIZATION'] != '') {
            $authorization = $_SERVER['HTTP_AUTHORIZATION'];
        }
        else if (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) && $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] != '') {
            $authorization = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }
        else if (function_exists('apache_request_headers')) {
            $headers = apache_request_headers();
            if (is_array($headers)) {
                if (isset($headers['Authorization']) && $headers['Authorization'] != '') {
                    $authorization = $headers['Authorization'];
                }
                else if (isset($headers['authorization']) && $headers['authorization'] != '') {
                    $authorization = $headers['authorization'];
                }
            }
        }
        if (preg_match('/Bearer\s+(\S+)/i', $authorization, $matches) === 1 && isset($matches[1])) {
            return $matches[1];
        }
        return '';
    }
    /**
     * Decode Bearer token and return username
     */
    public function getBearerTokenUserName($bearer = '')
    {
        if ($bearer === '') {
            $bearer = $this->getBearerTokenFromRequest();
        }
        if ($bearer === '') {
            return '';
        }
        try {
            $decoded = JWT::decode($bearer, $this->privateKey . $this->salt);
            // Security best practice: enforce exp/nbf/iat so a stolen access
            // bearer token cannot be replayed past its 15-minute lifetime.
            $this->validateAccessTokenClaims($decoded);
            // Security (SEC-SESSION): a signature-valid token is not enough;
            // its user must still be a user of this deployment (in HAXiam
            // that is the account signed in for this request)
            if (isset($decoded->user) && is_string($decoded->user) && $decoded->user != '' && $this->validateUser($decoded->user)) {
                return $this->generateMachineName($decoded->user);
            }
        }
        catch (Exception $e) {
        }
        return '';
    }
    /**
     * Security (SEC-SESSION): the user a valid access token was issued to,
     * exactly as written in the token ('' when the token is not valid).
     */
    public function getBearerTokenRawUserName($bearer = '')
    {
        if ($bearer === '') {
            $bearer = $this->getBearerTokenFromRequest();
        }
        if ($bearer === '') {
            return '';
        }
        try {
            $decoded = JWT::decode($bearer, $this->privateKey . $this->salt);
            $this->validateAccessTokenClaims($decoded);
            if (isset($decoded->user) && is_string($decoded->user) && $decoded->user !== '' && $this->validateUser($decoded->user)) {
                return $decoded->user;
            }
        }
        catch (Exception $e) {
        }
        return '';
    }
    /**
     * Security (SEC-ROUTE, SEC-PATH): the HAXiam tenant this request was
     * rooted in (users/<name>), exactly as written, or null outside one.
     */
    public function getIAMRootTenantUserName() {
      if (!defined('HAXCMS_ROOT')) {
        return null;
      }
      $root = str_replace('\\', '/', HAXCMS_ROOT);
      if (preg_match('#/users/([^/]+)(/|$)#', $root, $matches) === 1 && IamTenant::isValidName($matches[1])) {
        return $matches[1];
      }
      return null;
    }
    /**
     * Security (SEC-ROUTE): on a HAXiam deployment a site API credential
     * only works inside its own tenant. $rawUser is the user the request
     * authenticated as, exactly as written in the credential; it must equal
     * the tenant the request was rooted in. Outside HAXiam this always
     * allows (single-tenant installs authorize by credential alone).
     */
    public function siteRequestUserMatchesTenant($rawUser) {
      if (!(isset($this->config->iam) && $this->config->iam)) {
        return TRUE;
      }
      $tenant = $this->getIAMRootTenantUserName();
      if (is_null($tenant) || !is_string($rawUser) || $rawUser === '') {
        return FALSE;
      }
      return $rawUser === $tenant;
    }
    /**
     * Security: login brute-force throttle shared by the credential login
     * route and Basic authorization. Two counters are kept per attempt: one
     * keyed by client IP + username and one keyed by username alone, so a
     * distributed guess against one account is slowed even when every
     * request comes from a different address. The store is the shared file
     * cache when it is available, else APCu, else a per-process fallback
     * that fails CLOSED: each failed attempt sleeps loginThrottleFallbackSleepUs
     * and a single request may not try more than loginThrottleFallbackMaxPerRequest
     * times. Entries: firstAttempt / failedAttempts / blockedUntil (ms).
     */
    public static $loginThrottleFallbackSleepUs = 500000;
    public static $loginThrottleFallbackMaxPerRequest = 3;
    private static $loginThrottleRequestAttempts = 0;
    private static $loginThrottleApcuChecked = null;
    private static $loginThrottleBackendWarned = false;
    public function loginThrottleKeys($username)
    {
        $user = strval($username);
        return array(
            'login-rate:' . sha1($this->resolveClientIP() . '::' . $user),
            'login-rate-user:' . sha1('user::' . $user),
        );
    }
    private function loginThrottleApcuAvailable()
    {
        if (self::$loginThrottleApcuChecked === null) {
            self::$loginThrottleApcuChecked = function_exists('apcu_fetch') && function_exists('apcu_store') &&
                (PHP_SAPI !== 'cli' || ini_get('apc.enable_cli'));
        }
        return self::$loginThrottleApcuChecked;
    }
    /**
     * 'cache' | 'apcu' | 'none'
     */
    public function loginThrottleBackend()
    {
        if (isset($this->cache) && $this->cache) {
            return 'cache';
        }
        if ($this->loginThrottleApcuAvailable()) {
            return 'apcu';
        }
        return 'none';
    }
    public function loginThrottleRead($key)
    {
        $backend = $this->loginThrottleBackend();
        try {
            if ($backend === 'cache') {
                return $this->cache->retrieve($key);
            }
            if ($backend === 'apcu') {
                $ok = false;
                $value = apcu_fetch($key, $ok);
                return $ok ? $value : null;
            }
        }
        catch (Exception $e) {}
        return null;
    }
    public function loginThrottleWrite($key, $entry, $ttlSeconds)
    {
        $backend = $this->loginThrottleBackend();
        try {
            if ($backend === 'cache') {
                $this->cache->store($key, $entry, $ttlSeconds);
            }
            else if ($backend === 'apcu') {
                apcu_store($key, $entry, $ttlSeconds);
            }
        }
        catch (Exception $e) {}
    }
    public function loginThrottleDelete($key)
    {
        $backend = $this->loginThrottleBackend();
        try {
            if ($backend === 'cache') {
                $this->cache->erase($key);
            }
            else if ($backend === 'apcu') {
                apcu_delete($key);
            }
        }
        catch (Exception $e) {}
    }
    /**
     * Security (SEC-RATELIMIT): change one throttle entry as a single step.
     * $fn gets the stored entry (null when there is none) and returns the
     * entry to store. Reading and writing separately lets requests that
     * arrive together all read the same count, so a burst of parallel
     * guesses was counted as one failure. The file cache does this under its
     * lock (Cache::mutate); APCu under a short-lived lock key.
     */
    public function loginThrottleUpdate($key, $ttlSeconds, $fn)
    {
        $backend = $this->loginThrottleBackend();
        try {
            if ($backend === 'cache' && method_exists($this->cache, 'mutate')) {
                return $this->cache->mutate($key, $fn, $ttlSeconds);
            }
            if ($backend === 'apcu' && function_exists('apcu_add') && function_exists('apcu_delete')) {
                $lockKey = $key . ':lock';
                $locked = false;
                // the lock expires on its own, so a request that dies holding
                // it cannot stop the counter; after 100ms count anyway
                for ($i = 0; $i < 50 && !($locked = apcu_add($lockKey, 1, 5)); $i++) {
                    usleep(2000);
                }
                try {
                    $entry = call_user_func($fn, $this->loginThrottleRead($key));
                    apcu_store($key, $entry, $ttlSeconds);
                    return $entry;
                }
                finally {
                    if ($locked) {
                        apcu_delete($lockKey);
                    }
                }
            }
        }
        catch (Exception $e) {
            return null;
        }
        // a store with no atomic update (a test double)
        $entry = call_user_func($fn, $this->loginThrottleRead($key));
        $this->loginThrottleWrite($key, $entry, $ttlSeconds);
        return $entry;
    }
    /**
     * Normalise a stored entry against the window; a fresh entry when none.
     */
    public function loginThrottleEntry($key, $nowMs, $settings)
    {
        return $this->loginThrottleNormalise($this->loginThrottleRead($key), $nowMs, $settings);
    }
    public function loginThrottleNormalise($entry, $nowMs, $settings)
    {
        if (!is_array($entry) || !isset($entry['firstAttempt'])) {
            $entry = array(
                'firstAttempt' => $nowMs,
                'failedAttempts' => 0,
                'blockedUntil' => 0,
            );
        }
        if (($nowMs - intval($entry['firstAttempt'])) > intval($settings->windowMs)) {
            $entry['firstAttempt'] = $nowMs;
            $entry['failedAttempts'] = 0;
            if (intval($entry['blockedUntil']) <= $nowMs) {
                $entry['blockedUntil'] = 0;
            }
        }
        return $entry;
    }
    /**
     * Is this username (from this client) currently blocked? Returns 0 when
     * allowed, else the number of seconds until the block lifts. With no
     * store at all, a request that already made the per-request maximum of
     * attempts is blocked for the rest of the request.
     */
    public function loginThrottleRetryAfter($username, $nowMs = null)
    {
        $settings = $this->getLoginRateLimitSettings();
        if (!$settings->enabled) {
            return 0;
        }
        if ($nowMs === null) {
            $nowMs = intval(round(microtime(true) * 1000));
        }
        if ($this->loginThrottleBackend() === 'none') {
            if (!self::$loginThrottleBackendWarned) {
                self::$loginThrottleBackendWarned = true;
                error_log('HAXcms: no shared store for the login throttle (cache unavailable, APCu missing); failing closed with a fixed delay per failed attempt');
            }
            if (self::$loginThrottleRequestAttempts >= intval(self::$loginThrottleFallbackMaxPerRequest)) {
                return max(1, intval(ceil(intval($settings->blockMs) / 1000)));
            }
            return 0;
        }
        $retryAfter = 0;
        $keys = $this->loginThrottleKeys($username);
        $clientEntry = $this->loginThrottleEntry($keys[0], $nowMs, $settings);
        if (intval($clientEntry['blockedUntil']) > $nowMs) {
            $retryAfter = intval(ceil((intval($clientEntry['blockedUntil']) - $nowMs) / 1000));
        }
        // Security (SEC-RATELIMIT): a blocked account only refuses clients
        // that have already failed against it in this window. A client with
        // no failures for the account (the owner on their own connection)
        // can still sign in, so failed guesses alone can never lock the
        // owner out; while the account is under attack every guessing
        // client gets one attempt per block.
        $accountEntry = $this->loginThrottleEntry($keys[1], $nowMs, $settings);
        if (
            intval($accountEntry['blockedUntil']) > $nowMs &&
            intval($clientEntry['failedAttempts']) > 0
        ) {
            $retryAfter = max($retryAfter, intval(ceil((intval($accountEntry['blockedUntil']) - $nowMs) / 1000)));
        }
        return $retryAfter;
    }
    /**
     * Security (SEC-RATELIMIT): the per-username counter trips after this many
     * failed attempts in a window, whatever maxAttempts (the per-IP limit) is
     * set to. Same value as haxcms-nodejs loginRateLimiter
     * DEFAULT_USERNAME_SETTINGS.maxAttempts.
     */
    public static $loginThrottleUsernameMaxAttempts = 20;
    /**
     * Record a failed attempt on both counters. The per-username counter
     * tolerates more failures than the per-IP one (several people can
     * legitimately mistype the same account from different places) and
     * trips after loginThrottleUsernameMaxAttempts; once tripped it refuses
     * only clients that have failed against the account themselves (see
     * loginThrottleRetryAfter).
     */
    public function loginThrottleRecordFailure($username, $nowMs = null)
    {
        $settings = $this->getLoginRateLimitSettings();
        if (!$settings->enabled) {
            return;
        }
        if ($nowMs === null) {
            $nowMs = intval(round(microtime(true) * 1000));
        }
        self::$loginThrottleRequestAttempts++;
        if ($this->loginThrottleBackend() === 'none') {
            if (intval(self::$loginThrottleFallbackSleepUs) > 0) {
                usleep(intval(self::$loginThrottleFallbackSleepUs));
            }
            return;
        }
        $ttlSeconds = intval(ceil((intval($settings->windowMs) + intval($settings->blockMs)) / 1000)) + 60;
        $keys = $this->loginThrottleKeys($username);
        $limits = array(intval($settings->maxAttempts), intval(self::$loginThrottleUsernameMaxAttempts));
        foreach ($keys as $i => $key) {
            $limit = $limits[$i];
            // Security (SEC-RATELIMIT): read, count and write in one step, so
            // failures that arrive together are each counted
            $this->loginThrottleUpdate($key, $ttlSeconds, function ($stored) use ($limit, $nowMs, $settings) {
                $entry = $this->loginThrottleNormalise($stored, $nowMs, $settings);
                $entry['failedAttempts'] = intval($entry['failedAttempts']) + 1;
                if (intval($entry['failedAttempts']) >= $limit) {
                    $entry['blockedUntil'] = $nowMs + intval($settings->blockMs);
                    $entry['failedAttempts'] = 0;
                    $entry['firstAttempt'] = $nowMs;
                }
                return $entry;
            });
        }
    }
    /**
     * Successful authentication: clear both counters, the per-IP one and the
     * per-username one (parity with haxcms-nodejs getLoginAttempt().clear()).
     */
    public function loginThrottleClear($username)
    {
        $keys = $this->loginThrottleKeys($username);
        foreach ($keys as $key) {
            $this->loginThrottleDelete($key);
        }
    }
    /**
     * Authenticate Basic Authorization header
     */
    public function authenticateBasicAuthorization()
    {
        $authorization = '';
        if (isset($_SERVER['HTTP_AUTHORIZATION']) && $_SERVER['HTTP_AUTHORIZATION'] != '') {
            $authorization = $_SERVER['HTTP_AUTHORIZATION'];
        }
        else if (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) && $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] != '') {
            $authorization = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }
        else if (function_exists('apache_request_headers')) {
            $headers = apache_request_headers();
            if (is_array($headers)) {
                if (isset($headers['Authorization']) && $headers['Authorization'] != '') {
                    $authorization = $headers['Authorization'];
                }
                else if (isset($headers['authorization']) && $headers['authorization'] != '') {
                    $authorization = $headers['authorization'];
                }
            }
        }
        $result = array(
            'attempted' => false,
            'authenticated' => false,
            'userName' => '',
            'blocked' => false,
            'retryAfterSeconds' => 0,
        );
        if (strpos($authorization, 'Basic ') !== 0) {
            return $result;
        }
        $credentials = base64_decode(substr($authorization, 6));
        if ($credentials === false || strpos($credentials, ':') === false) {
            $result['attempted'] = true;
            return $result;
        }
        list($name, $pass) = explode(':', $credentials, 2);
        $name = is_string($name) ? $name : '';
        $pass = is_string($pass) ? $pass : '';
        if ($name === '' || $pass === '') {
            $result['attempted'] = true;
            return $result;
        }
        $result['attempted'] = true;
        // Brute-force throttle shared with the username/password login route
        // (parity with Node loginRateLimiter). Reuses the same IP::username
        // cache key as OperationsRouteLogin so basic-auth and login attempts
        // share counters and an attacker cannot dodge the limiter by alternating.
        // (shared helpers: loginThrottleRetryAfter / RecordFailure / Clear;
        // they also keep a per-username counter and fail closed when no
        // shared store exists).
        $retryAfter = $this->loginThrottleRetryAfter($name);
        if ($retryAfter > 0) {
            $result['blocked'] = true;
            $result['retryAfterSeconds'] = $retryAfter;
            return $result;
        }
        if ($this->testLogin($name, $pass, true) && $this->validateUser($name)) {
            $this->loginThrottleClear($name);
            $result['authenticated'] = true;
            $result['userName'] = $this->generateMachineName($name);
            $result['rawUserName'] = $name;
            return $result;
        }
        $this->loginThrottleRecordFailure($name);
        return $result;
    }
    /**
     * Generate site token for a given site name
     */
    public function getSiteTokenForSiteName($siteName)
    {
        $requestTokenUser = $this->getRequestTokenUserName();
        return $this->getRequestToken($requestTokenUser . ':' . $siteName);
    }
    /**
     * Validate a site token against a site name
     */
    public function validateSiteToken($siteName, $siteToken)
    {
        return $this->safeStringCompare($siteToken, $this->getSiteTokenForSiteName($siteName));
    }
    /**
     * Get user's JWT
     */
    public function getJWT($name = null)
    {
        $token = array();
        $token['id'] = $this->getRequestToken('user');
        // used at time
        $token['iat'] = time();
        // expiration time, 15 minutes
        $token['exp'] = time() + (15 * 60);
        // if the user was supplied then add to token, if not it's relatively worthless but oh well :)
        if (!is_null($name)) {
            $token['user'] = $name;
        }
        $this->dispatchEvent('haxcms-jwt-get', $token);
        return JWT::encode($token, $this->privateKey . $this->salt);
    }
    /**
     * Security best practice: enforce JWT temporal claims (exp/nbf/iat) on
     * access tokens so a stolen bearer token cannot be replayed indefinitely.
     * The exp/iat claims are set at issue time in getJWT() but were previously
     * never validated server-side, making the 15-minute expiry cosmetic.
     * Throws on any validation failure; callers (decodeJWT /
     * getBearerTokenUserName) catch Exception and treat the token as invalid.
     */
    private function validateAccessTokenClaims($payload)
    {
        if (!is_object($payload)) {
            throw new UnexpectedValueException('Invalid token payload');
        }
        $now = time();
        // small clock-skew leeway so tokens issued near a boundary still validate
        $leeway = 60;
        // exp is mandatory for access tokens; without it expiry is unenforceable
        if (!isset($payload->exp) || !is_numeric($payload->exp)) {
            throw new UnexpectedValueException('Token missing expiration');
        }
        if ($now >= ((int) $payload->exp + $leeway)) {
            throw new UnexpectedValueException('Token has expired');
        }
        // nbf (not-before): reject tokens not yet active (with leeway)
        if (isset($payload->nbf) && is_numeric($payload->nbf)) {
            if (($now + $leeway) < (int) $payload->nbf) {
                throw new UnexpectedValueException('Token is not yet valid');
            }
        }
        // iat (issued-at): reject tokens issued in the future (with leeway)
        if (isset($payload->iat) && is_numeric($payload->iat)) {
            if (($now + $leeway) < (int) $payload->iat) {
                throw new UnexpectedValueException('Token issued in the future');
            }
        }
    }
    /**
     * Decode the JWT to ensure accuracy, return false if an error happens
     */
    public function decodeJWT($key) {
      if (!is_string($key) || $key === '') {
        return FALSE;
      }
      try {
        $payload = JWT::decode($key, $this->privateKey . $this->salt);
        $this->validateAccessTokenClaims($payload);
        return $payload;
      }
      catch (Exception $e) {
        return FALSE;
      }
    }
    /**
     * Get user's Refresh Token.
     * Security (SEC-SESSION): when $storeRefreshSession is true the token is
     * given a `family` (per login session) and `jti` (per issuance) and the jti
     * hash is recorded server-side so a stolen old refresh token can be
     * invalidated by the next rotation / logout. Mirrors NodeJS getRefreshToken.
     */
    public function getRefreshToken($name = null, $storeRefreshSession = true) {
      $token = array();
      $token['user'] = $name;
      $token['iat'] = time();
      $token['exp'] = time() + (24 * 60 * 60);
      if ($storeRefreshSession && $name !== null && $name !== '') {
        $token['family'] = $this->generateUUID();
        $token['jti'] = $this->generateUUID();
        $recorded = false;
        try {
          $recorded = $this->recordRefreshSession($name, $token['family'], $token['jti'], $token['exp']);
        }
        catch (Exception $e) {
          $recorded = false;
        }
        // Security (SEC-SESSION): family-bearing tokens are only accepted when
        // the store knows the family. If the store cannot be written (e.g. a
        // read-only config dir) fall back to a legacy no-family token so login
        // keeps working (parity with NodeJS getRefreshToken).
        if (!$recorded) {
          unset($token['family']);
          unset($token['jti']);
        }
      }
      $this->dispatchEvent('haxcms-refresh-token-get', $token);
      return JWT::encode($token, $this->refreshPrivateKey . $this->salt);
    }
    /**
     * Security (SEC-SESSION): centralize the haxcms_refresh_token cookie
     * so the Secure and SameSite flags are applied consistently at every call
     * site (login, logout, refresh, connection-test, invalid-session clear).
     *
     * D56: production (NODE_ENV=production) always gets Secure cookies
     * regardless of whether PHP sees the request as HTTP behind a
     * TLS-terminating proxy. The config.security.forceSecureCookie override
     * remains for environments that need Secure cookies unconditionally.
     * Security (SEC-SESSION): requests PHP sees as HTTPS are ALSO marked Secure,
     * since PHP hosts rarely set NODE_ENV (see refreshCookieShouldBeSecure).
     *
     * D56: the default cookie lifetime is now 24 hours (matching Node's
     * maxAge=24*60*60*1000) instead of a session cookie (expires=0). Pass a
     * small value (e.g. 1) to clear the cookie.
     */
    public function isProductionRuntime()
    {
        // D56: mirrors Node's isProductionRuntime() (HAXCMS.js:2952-2954) so
        // both backends share the same production-mode detection: true only
        // when NODE_ENV is explicitly set to 'production'.
        $nodeEnv = getenv('NODE_ENV');
        return is_string($nodeEnv) && strtolower(trim($nodeEnv)) === 'production';
    }
    /**
     * Security (SEC-SESSION): Secure flag decision for the refresh cookie. TRUE when
     * NODE_ENV=production, when the request is HTTPS ($this->protocol only
     * honours X-Forwarded-Proto from trusted proxies), or when
     * config.security.forceSecureCookie is TRUE. Plain-HTTP dev installs
     * stay non-Secure so login keeps working there.
     */
    public function refreshCookieShouldBeSecure()
    {
        if ($this->isProductionRuntime()) {
            return TRUE;
        }
        if (isset($this->protocol) && $this->protocol === 'https') {
            return TRUE;
        }
        return (
            isset($this->config) &&
            isset($this->config->security) &&
            isset($this->config->security->forceSecureCookie) &&
            $this->config->security->forceSecureCookie === TRUE
        );
    }
    public function setRefreshTokenCookie($value, $expires = null)
    {
        $secure = $this->refreshCookieShouldBeSecure();
        // D56: default to a 24-hour cookie (matching Node's maxAge=24*60*60*1000)
        // instead of a session cookie. When $expires is null, compute the
        // expiry as now + 24h. Pass a small value (e.g. 1) to clear the cookie.
        if ($expires === null) {
            $expires = time() + (24 * 60 * 60);
        }
        return setcookie(
            'haxcms_refresh_token',
            (string) $value,
            array(
                'expires' => (int) $expires,
                'path' => '/',
                'domain' => '',
                'secure' => $secure,
                'httponly' => true,
                'samesite' => 'Lax',
            )
        );
    }
    /**
     * Security (SEC-SESSION): refresh-session store, v2 shape
     * (parity with NodeJS):
     *   {"version":2,"users":{"<user>":{"families":{"<family>":
     *     {currentJtiHash, previousJtiHash, previousValidUntil, exp}
     *     | {revoked:true, revokedAt, exp}},
     *    "legacyRevokedAt"?:N, "legacyRevokedExp"?:N}}}
     * File-backed JSON under the protected _config/settings directory. Only
     * SHA-256 hashes of jti are stored, never raw token ids. Families are
     * tracked per login so several devices can be signed in at once.
     * Revocation writes a tombstone instead of deleting, so a revoked (or
     * never-recorded) family can never be re-seeded by presenting an old
     * token. The v1 shape ({<user>: {family, currentJtiHash, ...}}) is
     * migrated on load so live sessions survive the upgrade. Grace window:
     * the immediately previous jti stays valid for
     * HAXCMS_REFRESH_GRACE_SECONDS so concurrent multi-tab refreshes don't
     * mutually invalidate.
     */
    protected function getRefreshSessionsPath() {
      $dir = isset($this->configDirectory) ? $this->configDirectory : (HAXCMS_ROOT . '/_config');
      return rtrim((string) $dir, '/') . '/settings/refreshSessions.json';
    }
    protected function hashJti($jti) {
      return hash('sha256', (string) $jti);
    }
    /**
     * Security (SEC-SESSION): lifetime (seconds) of a refresh token; matches
     * getRefreshToken / rotateRefreshTokenAndCookie (24h).
     */
    protected function getRefreshTokenLifetime() {
      return 24 * 60 * 60;
    }
    protected function isSafeRefreshStoreKey($key) {
      return is_string($key) && $key !== '' &&
        $key !== '__proto__' && $key !== 'constructor' && $key !== 'prototype';
    }
    protected function emptyRefreshStore() {
      return array('version' => 2, 'users' => array());
    }
    /**
     * Normalize any parsed store (v1 or v2) into the v2 shape (arrays).
     */
    protected function normalizeRefreshStore($parsed) {
      $store = $this->emptyRefreshStore();
      if (!is_array($parsed)) {
        return $store;
      }
      if (isset($parsed['version']) && (int) $parsed['version'] === 2 && isset($parsed['users']) && is_array($parsed['users'])) {
        foreach ($parsed['users'] as $userKey => $userEntry) {
          $userKey = (string) $userKey;
          if (!$this->isSafeRefreshStoreKey($userKey) || !is_array($userEntry)) {
            continue;
          }
          $normalizedUser = array('families' => array());
          $families = (isset($userEntry['families']) && is_array($userEntry['families'])) ? $userEntry['families'] : array();
          foreach ($families as $familyKey => $familyEntry) {
            $familyKey = (string) $familyKey;
            if ($this->isSafeRefreshStoreKey($familyKey) && is_array($familyEntry)) {
              $normalizedUser['families'][$familyKey] = $familyEntry;
            }
          }
          if (isset($userEntry['legacyRevokedAt']) && (is_int($userEntry['legacyRevokedAt']) || is_float($userEntry['legacyRevokedAt']))) {
            $normalizedUser['legacyRevokedAt'] = (int) $userEntry['legacyRevokedAt'];
            $normalizedUser['legacyRevokedExp'] = isset($userEntry['legacyRevokedExp']) ? (int) $userEntry['legacyRevokedExp'] : 0;
          }
          $store['users'][$userKey] = $normalizedUser;
        }
        return $store;
      }
      // v1 migration: {<user>: {family, currentJtiHash, previousJtiHash, previousValidUntil, exp}}
      foreach ($parsed as $userKey => $entry) {
        $userKey = (string) $userKey;
        if (
          !$this->isSafeRefreshStoreKey($userKey) ||
          !is_array($entry) ||
          !isset($entry['family']) ||
          !$this->isSafeRefreshStoreKey($entry['family'])
        ) {
          continue;
        }
        $store['users'][$userKey] = array('families' => array());
        $store['users'][$userKey]['families'][$entry['family']] = array(
          'currentJtiHash' => (isset($entry['currentJtiHash']) && $entry['currentJtiHash']) ? $entry['currentJtiHash'] : null,
          'previousJtiHash' => (isset($entry['previousJtiHash']) && $entry['previousJtiHash']) ? $entry['previousJtiHash'] : null,
          'previousValidUntil' => isset($entry['previousValidUntil']) ? (int) $entry['previousValidUntil'] : 0,
          'exp' => isset($entry['exp']) ? (int) $entry['exp'] : 0,
        );
      }
      return $store;
    }
    /**
     * Security (SEC-SESSION): refresh-store concurrency control. PHP serves
     * requests from parallel workers, so every mutating path holds ONE
     * exclusive flock() on a dedicated lock file across load -> check/rotate
     * -> save, and read-only checks hold a shared lock. Nested calls (rotate
     * -> check -> revoke) reuse the outer lock. Writes go to a temp file in
     * the same directory and are rename()d into place, so a reader never sees
     * a truncated/empty store. $refreshStoreError is set when the store could
     * not be read or written during the last outermost store operation so
     * callers can answer 503 instead of treating the user as logged out.
     */
    protected $refreshStoreLockHandle = null;
    protected $refreshStoreLockDepth = 0;
    protected $refreshStoreLockExclusive = false;
    public $refreshStoreError = false;
    protected function getRefreshSessionsLockPath() {
      return $this->getRefreshSessionsPath() . '.lock';
    }
    protected function withRefreshStoreLock($exclusive, $fn) {
      if ($this->refreshStoreLockDepth > 0) {
        // nested call: the outer lock already covers this operation. (No
        // shared -> exclusive upgrade path exists: read-only checks never
        // call mutators.)
        $this->refreshStoreLockDepth++;
        try {
          return $fn();
        }
        finally {
          $this->refreshStoreLockDepth--;
        }
      }
      $this->refreshStoreError = false;
      $handle = null;
      $lockPath = $this->getRefreshSessionsLockPath();
      $dir = dirname($lockPath);
      if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
      }
      if (is_dir($dir)) {
        $opened = @fopen($lockPath, 'c');
        if ($opened !== false) {
          @chmod($lockPath, 0600);
          if (@flock($opened, $exclusive ? LOCK_EX : LOCK_SH)) {
            $handle = $opened;
          }
          else {
            @fclose($opened);
          }
        }
      }
      // If the lock can't be taken (e.g. read-only config dir) proceed
      // without it: reads still work and writes fail cleanly.
      $this->refreshStoreLockHandle = $handle;
      $this->refreshStoreLockExclusive = (bool) $exclusive;
      $this->refreshStoreLockDepth = 1;
      try {
        return $fn();
      }
      finally {
        $this->refreshStoreLockDepth = 0;
        if ($handle !== null) {
          @flock($handle, LOCK_UN);
          @fclose($handle);
        }
        $this->refreshStoreLockHandle = null;
        $this->refreshStoreLockExclusive = false;
      }
    }
    /**
     * Load the store. A missing file is an empty store; an unreadable,
     * empty or non-JSON file is an ERROR (retried once) -- never silently an
     * empty store, which would reject every family as no_entry.
     * @throws RuntimeException (code 503)
     */
    protected function loadRefreshSessions() {
      $path = $this->getRefreshSessionsPath();
      for ($attempt = 0; $attempt < 2; $attempt++) {
        clearstatcache(true, $path);
        if (!file_exists($path)) {
          return $this->emptyRefreshStore();
        }
        $raw = @file_get_contents($path);
        if (is_string($raw) && trim($raw) !== '') {
          $decoded = json_decode($raw, true);
          if (is_array($decoded)) {
            return $this->normalizeRefreshStore($decoded);
          }
        }
        if ($attempt === 0) {
          usleep(50000);
        }
      }
      throw new RuntimeException('haxcms refresh session store unreadable', 503);
    }
    /**
     * Persist the store, pruning expired live entries, expired tombstones,
     * expired legacy tombstones and users left empty. Atomic: temp file in
     * the same directory + rename(). Returns true when the store was
     * written, false on any failure.
     */
    protected function saveRefreshSessions($sessions) {
      $path = $this->getRefreshSessionsPath();
      try {
        $store = $this->normalizeRefreshStore($sessions);
        $dir = dirname($path);
        if (!is_dir($dir)) {
          @mkdir($dir, 0700, true);
        }
        if (!is_dir($dir)) {
          return false;
        }
        $now = time();
        $cleanedUsers = new stdClass();
        foreach ($store['users'] as $userKey => $userEntry) {
          $keptFamilies = new stdClass();
          $keep = false;
          foreach ($userEntry['families'] as $familyKey => $familyEntry) {
            if (is_array($familyEntry) && isset($familyEntry['exp']) && is_numeric($familyEntry['exp']) && (int) $familyEntry['exp'] > $now) {
              $keptFamilies->{$familyKey} = $familyEntry;
              $keep = true;
            }
          }
          $keptUser = array('families' => $keptFamilies);
          if (isset($userEntry['legacyRevokedAt']) && (int) $userEntry['legacyRevokedExp'] > $now) {
            $keptUser['legacyRevokedAt'] = (int) $userEntry['legacyRevokedAt'];
            $keptUser['legacyRevokedExp'] = (int) $userEntry['legacyRevokedExp'];
            $keep = true;
          }
          if ($keep) {
            $cleanedUsers->{$userKey} = $keptUser;
          }
        }
        $json = json_encode(array('version' => 2, 'users' => $cleanedUsers));
        if (!is_string($json)) {
          return false;
        }
        // the shared config adapter's atomic write (haxtheweb/issues#3467):
        // 0600 from the temp file's first byte, renamed over the store in the
        // same folder, so a reader never sees half a file
        ConfigStorage::writeFileAtomic($path, $json, 0600, 0700);
        return true;
      }
      catch (Exception $e) {
        return false;
      }
    }
    /**
     * Tombstones outlive every refresh token the family could have issued:
     * any token in the family expires at most the refresh lifetime after now
     * (+60s clock tolerance, parity with NodeJS).
     */
    protected function refreshTombstoneExp($existingExp = 0) {
      return max((int) $existingExp, time() + $this->getRefreshTokenLifetime() + 60);
    }
    /**
     * Fetch (or create) a user's entry key; returns null for unsafe keys or
     * when the user is absent and $create is false.
     */
    protected function refreshUserKey(&$store, $user, $create = false) {
      if ($user === null || !is_scalar($user)) {
        return null;
      }
      $key = (string) $user;
      if (!$this->isSafeRefreshStoreKey($key)) {
        return null;
      }
      if (!isset($store['users'][$key])) {
        if (!$create) {
          return null;
        }
        $store['users'][$key] = array('families' => array());
      }
      return $key;
    }
    /**
     * Record a new refresh session (called on login / institutional issuance).
     * Adds a live family for the user without touching the user's other
     * families (other devices stay signed in). Returns true when persisted.
     */
    public function recordRefreshSession($user, $family, $jti, $exp) {
      if ($user === null || $user === '' || $family === null || $family === '' || $jti === null || $jti === '' || !$this->isSafeRefreshStoreKey((string) $family)) {
        return false;
      }
      try {
        return $this->withRefreshStoreLock(true, function () use ($user, $family, $jti, $exp) {
          $store = $this->loadRefreshSessions();
          $key = $this->refreshUserKey($store, $user, true);
          if ($key === null) {
            return false;
          }
          $store['users'][$key]['families'][(string) $family] = array(
            'currentJtiHash' => $this->hashJti($jti),
            'previousJtiHash' => null,
            'previousValidUntil' => 0,
            'exp' => (int) $exp,
          );
          if (!$this->saveRefreshSessions($store)) {
            $this->refreshStoreError = true;
            return false;
          }
          return true;
        });
      }
      catch (RuntimeException $e) {
        $this->refreshStoreError = true;
        return false;
      }
    }
    /**
     * Security (SEC-SESSION): pure (non-mutating) store check for a decoded
     * refresh token. Truth table (parity contract with NodeJS
     * checkRefreshSession):
     *   - no family claim (legacy token):  accept, unless iat <= the user's
     *                                      legacyRevokedAt tombstone
     *   - family claim but no jti:         reject ('invalid')
     *   - family with no store entry:      reject ('no_entry')
     *   - family tombstoned:               reject ('revoked')
     *   - jti == current:                  accept
     *   - jti == previous within grace:    accept
     *   - any other jti:                   reject ('stale_jti'); callers
     *                                      tombstone the family
     * PHP-only: an unreadable store yields reject ('store_error') and sets
     * $refreshStoreError; callers answer 503 and must not tombstone/clear.
     * Returns array('ok' => bool, 'reason' => string, 'legacy' => bool).
     */
    public function checkRefreshSession($decoded) {
      if (is_array($decoded)) {
        $decoded = (object) $decoded;
      }
      if (!is_object($decoded) || !isset($decoded->user) || !is_scalar($decoded->user) || (string) $decoded->user === '') {
        return array('ok' => false, 'reason' => 'invalid', 'legacy' => false);
      }
      try {
        return $this->withRefreshStoreLock(false, function () use ($decoded) {
          $store = $this->loadRefreshSessions();
          $key = $this->refreshUserKey($store, $decoded->user, false);
          $userEntry = ($key !== null) ? $store['users'][$key] : null;
          $hasFamily = isset($decoded->family) && $decoded->family !== '';
          if (!$hasFamily) {
            $iat = (isset($decoded->iat) && is_numeric($decoded->iat)) ? (int) $decoded->iat : 0;
            if (is_array($userEntry) && isset($userEntry['legacyRevokedAt']) && $iat <= (int) $userEntry['legacyRevokedAt']) {
              return array('ok' => false, 'reason' => 'revoked', 'legacy' => true);
            }
            return array('ok' => true, 'reason' => 'legacy', 'legacy' => true);
          }
          if (!isset($decoded->jti) || !is_string($decoded->jti) || $decoded->jti === '' || !is_string($decoded->family)) {
            return array('ok' => false, 'reason' => 'invalid', 'legacy' => false);
          }
          if (!is_array($userEntry) || !isset($userEntry['families'][$decoded->family])) {
            return array('ok' => false, 'reason' => 'no_entry', 'legacy' => false);
          }
          $entry = $userEntry['families'][$decoded->family];
          if (!is_array($entry) || (isset($entry['revoked']) && $entry['revoked'] === true)) {
            return array('ok' => false, 'reason' => 'revoked', 'legacy' => false);
          }
          $now = time();
          $hash = $this->hashJti($decoded->jti);
          if (isset($entry['currentJtiHash']) && $entry['currentJtiHash'] === $hash) {
            return array('ok' => true, 'reason' => 'current', 'legacy' => false);
          }
          if (isset($entry['previousJtiHash']) && $entry['previousJtiHash'] === $hash
            && $now < (int) (isset($entry['previousValidUntil']) ? $entry['previousValidUntil'] : 0)) {
            return array('ok' => true, 'reason' => 'previous', 'legacy' => false);
          }
          return array('ok' => false, 'reason' => 'stale_jti', 'legacy' => false);
        });
      }
      catch (RuntimeException $e) {
        $this->refreshStoreError = true;
        return array('ok' => false, 'reason' => 'store_error', 'legacy' => false);
      }
    }
    /**
     * Security (SEC-SESSION): deterministic successor of a jti within a
     * family (HMAC with the refresh signing key; identical to NodeJS
     * successorJti). Rotating from the same jti always yields the same
     * successor, so two tabs that refresh concurrently with the same cookie
     * both receive the SAME new jti and whichever Set-Cookie the browser
     * keeps stays valid.
     */
    public function successorJti($family, $jti) {
      return substr(
        hash_hmac('sha256', 'haxcms-refresh-successor:' . (string) $family . ':' . (string) $jti, $this->refreshPrivateKey . $this->salt),
        0,
        32
      );
    }
    /**
     * Rotate a refresh session: validate family/jti against the store, then
     * move the current jti to previous (with a grace window) and record a new
     * current. Returns true if the rotation was accepted and persisted.
     * Security (SEC-SESSION): a missing store entry is NO LONGER accepted +
     * seeded (that made revocation a no-op); a stale/reused jti tombstones
     * the family. Grace-path accept (presented jti == previous) whose
     * deterministic successor is already current re-issues the current jti
     * and leaves current/previous untouched (NodeJS parity). Legacy
     * no-family tokens never reach this method.
     */
    public function rotateRefreshSession($user, $family, $oldJti, $newJti, $newExp) {
      if ($user === null || $user === '' || $family === null || $family === '' || $oldJti === null || $oldJti === '' || $newJti === null || $newJti === '') {
        return false;
      }
      try {
        return $this->withRefreshStoreLock(true, function () use ($user, $family, $oldJti, $newJti, $newExp) {
          $check = $this->checkRefreshSession((object) array(
            'user' => $user,
            'family' => (string) $family,
            'jti' => (string) $oldJti,
          ));
          if (!$check['ok']) {
            if ($check['reason'] === 'stale_jti') {
              // possible token theft / replay of an older jti -> revoke the family
              $this->revokeRefreshSession($user, (string) $family);
            }
            return false;
          }
          $store = $this->loadRefreshSessions();
          $key = $this->refreshUserKey($store, $user, false);
          if ($key === null || !isset($store['users'][$key]['families'][(string) $family])) {
            return false;
          }
          $next = $store['users'][$key]['families'][(string) $family];
          $newHash = $this->hashJti($newJti);
          if ($check['reason'] === 'previous' && isset($next['currentJtiHash']) && $next['currentJtiHash'] === $newHash) {
            // grace-path accept: a sibling tab already rotated from this jti
            // and received $newJti; re-issue it, don't rotate again
            $next['exp'] = max((int) (isset($next['exp']) ? $next['exp'] : 0), (int) $newExp);
          }
          else {
            // normal rotation from the current jti (or a grace accept on a
            // family whose current jti wasn't derived deterministically, e.g.
            // migrated from the v1 store)
            $next['previousJtiHash'] = $this->hashJti($oldJti);
            $next['previousValidUntil'] = time() + (int) HAXCMS_REFRESH_GRACE_SECONDS;
            $next['currentJtiHash'] = $newHash;
            $next['exp'] = (int) $newExp;
          }
          $store['users'][$key]['families'][(string) $family] = $next;
          if (!$this->saveRefreshSessions($store)) {
            $this->refreshStoreError = true;
            return false;
          }
          return true;
        });
      }
      catch (RuntimeException $e) {
        $this->refreshStoreError = true;
        return false;
      }
    }
    /**
     * Revoke a refresh family (logout / theft detection). Writes a tombstone
     * rather than deleting, so the family can never be re-seeded. Only the
     * given family is touched (other devices stay signed in). When no family
     * is given (legacy no-family token) a per-user legacy tombstone is
     * written instead: every legacy token issued up to now is rejected.
     * Best-effort; sets $refreshStoreError on failure.
     */
    public function revokeRefreshSession($user, $family = null) {
      if ($user === null || !is_scalar($user) || (string) $user === '') {
        return;
      }
      if ($family !== null && $family !== '' && (!is_scalar($family) || !$this->isSafeRefreshStoreKey((string) $family))) {
        return;
      }
      try {
        $this->withRefreshStoreLock(true, function () use ($user, $family) {
          $store = $this->loadRefreshSessions();
          $key = $this->refreshUserKey($store, $user, true);
          if ($key === null) {
            return;
          }
          $now = time();
          if ($family !== null && $family !== '') {
            $familyKey = (string) $family;
            $existing = isset($store['users'][$key]['families'][$familyKey]) ? $store['users'][$key]['families'][$familyKey] : null;
            $store['users'][$key]['families'][$familyKey] = array(
              'revoked' => true,
              'revokedAt' => $now,
              'exp' => $this->refreshTombstoneExp((is_array($existing) && isset($existing['exp'])) ? $existing['exp'] : 0),
            );
          }
          else {
            $store['users'][$key]['legacyRevokedAt'] = $now;
            $store['users'][$key]['legacyRevokedExp'] = $this->refreshTombstoneExp(
              isset($store['users'][$key]['legacyRevokedExp']) ? $store['users'][$key]['legacyRevokedExp'] : 0
            );
          }
          if (!$this->saveRefreshSessions($store)) {
            $this->refreshStoreError = true;
          }
        });
      }
      catch (RuntimeException $e) {
        $this->refreshStoreError = true;
      }
    }
    /**
     * Security (SEC-SESSION): revoke EVERY refresh session of a user (sign out
     * everywhere). Every family currently in the store is tombstoned and a
     * legacy tombstone is written, so no refresh token issued up to now (with
     * or without a family claim) can mint another access token. Tokens issued
     * afterwards start new families and are unaffected. Used where the caller
     * knows the user but not which family to revoke, e.g. a HAXiam logout
     * that runs on a different host than the one holding the refresh cookie.
     * Same store shape as revokeRefreshSession (parity with NodeJS
     * revokeAllRefreshSessions). Best-effort; sets $refreshStoreError on
     * failure.
     */
    public function revokeAllRefreshSessions($user) {
      if ($user === null || !is_scalar($user) || (string) $user === '') {
        return;
      }
      try {
        $this->withRefreshStoreLock(true, function () use ($user) {
          $store = $this->loadRefreshSessions();
          $key = $this->refreshUserKey($store, $user, true);
          if ($key === null) {
            return;
          }
          $now = time();
          if (!isset($store['users'][$key]['families']) || !is_array($store['users'][$key]['families'])) {
            $store['users'][$key]['families'] = array();
          }
          foreach ($store['users'][$key]['families'] as $familyKey => $existing) {
            if (is_array($existing) && isset($existing['revoked']) && $existing['revoked'] === true) {
              continue;
            }
            $store['users'][$key]['families'][$familyKey] = array(
              'revoked' => true,
              'revokedAt' => $now,
              'exp' => $this->refreshTombstoneExp((is_array($existing) && isset($existing['exp'])) ? $existing['exp'] : 0),
            );
          }
          $store['users'][$key]['legacyRevokedAt'] = $now;
          $store['users'][$key]['legacyRevokedExp'] = $this->refreshTombstoneExp(
            isset($store['users'][$key]['legacyRevokedExp']) ? $store['users'][$key]['legacyRevokedExp'] : 0
          );
          if (!$this->saveRefreshSessions($store)) {
            $this->refreshStoreError = true;
          }
        });
      }
      catch (RuntimeException $e) {
        $this->refreshStoreError = true;
      }
    }
    /**
     * Validate a refresh token's family/jti against the store WITHOUT
     * rotating (pure; never writes). Used by connection-test recovery and
     * getAuthenticatedUserName. Only legacy tokens with NO family claim are
     * accepted without a store entry (see checkRefreshSession).
     */
    public function validateRefreshSession($user, $family, $jti, $iat = 0) {
      $check = $this->checkRefreshSession((object) array(
        'user' => $user,
        'family' => $family,
        'jti' => $jti,
        'iat' => $iat,
      ));
      return $check['ok'];
    }
    /**
     * Issue a rotated refresh token + cookie for a validated decoded refresh
     * token, returning the new access JWT. Used by refreshAccessToken and
     * connection-test recovery. On any rotation failure returns null so
     * callers can clear the cookie and 401 (or 503 when $refreshStoreError).
     * Family tokens rotate to the deterministic successorJti; legacy tokens
     * (no family claim) that are not tombstoned are upgraded into a brand new
     * family with a random jti; if the store can't be written they get
     * another legacy token instead (parity with NodeJS).
     */
    public function rotateRefreshTokenAndCookie($decodedRefresh) {
      if (!is_object($decodedRefresh) || !isset($decodedRefresh->user) || !is_scalar($decodedRefresh->user) || (string) $decodedRefresh->user === '') {
        return null;
      }
      $user = $decodedRefresh->user;
      $isLegacy = !isset($decodedRefresh->family) || $decodedRefresh->family === '';
      $newIat = time();
      $newExp = $newIat + $this->getRefreshTokenLifetime();
      $family = $isLegacy ? null : $decodedRefresh->family;
      if ($isLegacy) {
        $newJti = $this->generateUUID();
        $legacyCheck = $this->checkRefreshSession($decodedRefresh);
        if (!$legacyCheck['ok']) {
          return null;
        }
        $family = $this->generateUUID();
        if (!$this->recordRefreshSession($user, $family, $newJti, $newExp)) {
          // store not writable: keep the session alive with another legacy
          // (no-family) token rather than logging the user out
          $family = null;
        }
      }
      else {
        $oldJti = (isset($decodedRefresh->jti) && is_scalar($decodedRefresh->jti)) ? (string) $decodedRefresh->jti : '';
        if ($oldJti === '') {
          return null;
        }
        $newJti = $this->successorJti($family, $oldJti);
        if (!$this->rotateRefreshSession($user, $family, $oldJti, $newJti, $newExp)) {
          return null;
        }
      }
      $newPayload = array(
        'user' => $user,
        'iat' => $newIat,
        'exp' => $newExp,
      );
      if ($family) {
        $newPayload['family'] = $family;
        $newPayload['jti'] = $newJti;
      }
      $rotated = JWT::encode($newPayload, $this->refreshPrivateKey . $this->salt);
      $this->setRefreshTokenCookie($rotated);
      return $this->getJWT($user);
    }
    /**
     * Security (SEC-SESSION): resolve the site context of a session request
     * so an authenticated session response can carry a fresh siteToken
     * (NodeJS resolveSessionSiteName order):
     *   1. request body: site.name, then siteName
     *   2. query: siteName
     *   3. request path: <basePath><sitesDirectory>/<name>/... (also the
     *      public /sites/<name>/ alias PHP serves)
     *   4. Referer path, same rule (path only)
     *   5. single-site context (HAXCMS_ROOT/site.json metadata.site.name / name)
     * Returns '' when nothing resolves. Only [A-Za-z0-9_-] values.
     */
    public function resolveSessionSiteName($body = array()) {
      $safe = function ($value) {
        if (!is_string($value)) {
          return '';
        }
        $v = rawurldecode(trim($value));
        return preg_match('/^[A-Za-z0-9_-]+$/', $v) ? $v : '';
      };
      if (is_array($body)) {
        if (isset($body['site']) && is_array($body['site']) && isset($body['site']['name']) && $safe($body['site']['name']) !== '') {
          return $safe($body['site']['name']);
        }
        if (isset($body['site']) && is_object($body['site']) && isset($body['site']->name) && $safe($body['site']->name) !== '') {
          return $safe($body['site']->name);
        }
        if (isset($body['siteName']) && $safe($body['siteName']) !== '') {
          return $safe($body['siteName']);
        }
      }
      if (isset($_GET['siteName']) && $safe($_GET['siteName']) !== '') {
        return $safe($_GET['siteName']);
      }
      if (SingleSite::name($this) !== '') {
        return $safe(SingleSite::name($this));
      }
      $base = '/' . trim((string) $this->basePath, '/');
      $base = ($base === '/') ? '/' : $base . '/';
      $prefixes = array($base . trim((string) $this->sitesDirectory, '/') . '/', $base . 'sites/');
      $fromPath = function ($pathValue) use ($prefixes, $safe) {
        if (!is_string($pathValue) || $pathValue === '') {
          return '';
        }
        foreach ($prefixes as $prefix) {
          if ($prefix !== '' && strpos($pathValue, $prefix) === 0) {
            $parts = explode('/', substr($pathValue, strlen($prefix)));
            $name = $safe($parts[0]);
            if ($name !== '') {
              return $name;
            }
          }
        }
        return '';
      };
      if (isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI'])) {
        $name = $fromPath((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
        if ($name !== '') {
          return $name;
        }
      }
      if (isset($_SERVER['HTTP_REFERER']) && is_string($_SERVER['HTTP_REFERER']) && $_SERVER['HTTP_REFERER'] !== '') {
        $name = $fromPath((string) parse_url($_SERVER['HTTP_REFERER'], PHP_URL_PATH));
        if ($name !== '') {
          return $name;
        }
      }
      $singleSiteJsonPath = HAXCMS_ROOT . '/site.json';
      if (file_exists($singleSiteJsonPath)) {
        $singleSite = json_decode((string) @file_get_contents($singleSiteJsonPath));
        if ($singleSite && isset($singleSite->metadata->site->name) && is_string($singleSite->metadata->site->name)) {
          return $safe($singleSite->metadata->site->name);
        }
        if ($singleSite && isset($singleSite->name) && is_string($singleSite->name)) {
          return $safe($singleSite->name);
        }
      }
      return '';
    }
    /**
     * Security (SEC-SESSION): request tokens to hand back on a SUCCESSFUL,
     * authenticated session response (refresh / connection-test) so an
     * editor that booted anonymously (connection-settings omits tokens for
     * anonymous callers) can pick them up without a page reload. Returns
     * array('userToken' => ..., 'siteToken'? => ...). Tokens bind to the
     * authenticated principal, which is what getActiveUserName() resolves to
     * on the editor's following Bearer requests.
     */
    public function getSessionRequestTokens($user, $body = array()) {
      $tokens = array(
        'userToken' => $this->getRequestToken($user),
      );
      $siteName = $this->resolveSessionSiteName($body);
      if ($siteName !== '') {
        $tokens['siteToken'] = $this->getRequestToken($user . ':' . $siteName);
      }
      return $tokens;
    }
    /**
     * Decode the JWT to ensure accuracy, return false if an error happens
     */
    public function decodeRefreshToken($key) {
      if (!is_string($key) || $key === '') {
        return FALSE;
      }
      try {
        return JWT::decode($key, $this->refreshPrivateKey . $this->salt);
      }
      catch (Exception $e) {
        return FALSE;
      }
    }
    /**
     * Validate a JTW during POST
     */
    public function validateRefreshToken($endOnInvalid = TRUE) {
      if ($this->isCLI()) {
        return TRUE;
      }
      // get the refresh token from cookie
      $refreshToken = isset($_COOKIE['haxcms_refresh_token']) ? $_COOKIE['haxcms_refresh_token'] : '';
      // if there isn't one then we have to bail hard
      if (!$refreshToken) {
        if ($endOnInvalid) {
          header('Status: 401');
          print 'haxcms_refresh_token:not_found';
          exit();
        }
        return FALSE;
      }
      // if there is a refresh token then decode it
      $refreshTokenDecoded = $this->decodeRefreshToken($refreshToken);
      // validate the token
      // make sure token has issued and expiration dates
      if (isset($refreshTokenDecoded->iat) && isset($refreshTokenDecoded->exp)) {
        // issued at date is less than or equal to now
        if ($refreshTokenDecoded->iat <= time()) {
          // expiration date is greater than now
          if (time() < $refreshTokenDecoded->exp) {
            // it's valid
            return $refreshTokenDecoded;
          }
        }
      }
      // kick back the end if its invalid
      if ($endOnInvalid) {
        $this->setRefreshTokenCookie('', 1);
        header('Status: 401');
        print 'haxcms_refresh_token:invalid:end_on_invalid_flag';
        exit();
      }
      return FALSE;
    }
    /**
     * Security (SEC-SESSION): whether the connection-settings caller may
     * receive request tokens: CLI, a valid Bearer JWT, or a valid
     * (store-checked) refresh-cookie session.
     */
    public function connectionSettingsCallerIsAuthenticated() {
      if ($this->isCLI()) {
        return TRUE;
      }
      $authenticatedUser = $this->getAuthenticatedUserName();
      return (!is_null($authenticatedUser) && $authenticatedUser !== '');
    }
    /**
     * Security (SEC-SESSION): config->security->requireSessionForRequestTokens,
     * overridable by env HAXCMS_REQUIRE_SESSION_FOR_REQUEST_TOKENS (truthy:
     * 1/true/yes; any other non-empty value means false).
     * Security (SEC-SESSION): default TRUE now that the front-end (jwt-login /
     * session-request-tokens.js) picks up the tokens returned by login,
     * refresh and connection-test, so anonymous connection-settings callers
     * no longer receive request tokens. Opt out with config FALSE or a
     * falsy string (0/false/no/off), or a non-truthy env value.
     * NOTE: the NodeJS backend default must be flipped to match.
     */
    public function getRequireSessionForRequestTokens() {
      $truthy = function ($value) {
        return in_array(strtolower(trim((string) $value)), array('1', 'true', 'yes'), TRUE);
      };
      $envValue = getenv('HAXCMS_REQUIRE_SESSION_FOR_REQUEST_TOKENS');
      if (is_string($envValue) && trim($envValue) !== '') {
        return $truthy($envValue);
      }
      if (
        isset($this->config) &&
        isset($this->config->security) &&
        isset($this->config->security->requireSessionForRequestTokens)
      ) {
        $configured = $this->config->security->requireSessionForRequestTokens;
        if ($configured === FALSE) {
          return FALSE;
        }
        if (is_string($configured)) {
          return !in_array(strtolower(trim($configured)), array('0', 'false', 'no', 'off'), TRUE);
        }
      }
      return TRUE;
    }
    /**
     * Security (SEC-SESSION): should connection-settings include siteToken /
     * userToken (and the token header entries)? Evaluated in this order
     * (parity contract with NodeJS HAXCMS.shouldIncludeRequestTokens):
     *   1. Sec-Fetch-Site present and 'cross-site' or 'same-site' -> omit,
     *      whatever the flag says (blocks cross-site script inclusion of the
     *      JS payload).
     *   2. caller authenticated (CLI, a valid bearer, or a refresh cookie that
     *      passes the session store check) -> include.
     *   3. requireSessionForRequestTokens is true (the default) -> omit;
     *      the front-end picks tokens up from login/refresh/connection-test.
     *   4. otherwise (explicit opt-out) -> include (legacy behaviour).
     * Returns array('include' => bool, 'reason' => string).
     */
    public function shouldIncludeRequestTokens() {
      $fetchSite = '';
      if (isset($_SERVER['HTTP_SEC_FETCH_SITE']) && is_string($_SERVER['HTTP_SEC_FETCH_SITE'])) {
        $fetchSite = strtolower(trim($_SERVER['HTTP_SEC_FETCH_SITE']));
      }
      if ($fetchSite === 'cross-site' || $fetchSite === 'same-site') {
        return array('include' => FALSE, 'reason' => 'sec-fetch-site');
      }
      if ($this->connectionSettingsCallerIsAuthenticated()) {
        return array('include' => TRUE, 'reason' => 'authenticated');
      }
      if ($this->getRequireSessionForRequestTokens()) {
        return array('include' => FALSE, 'reason' => 'session-required');
      }
      return array('include' => TRUE, 'reason' => 'anonymous-allowed');
    }
    /**
     * Get Front end JWT based connection settings
     */
    public function appJWTConnectionSettings($base = '/')
    {
        $sitename = '';
        $multisiteUrlName = '';
        $refererPath = '';
        if (isset($_SERVER['HTTP_REFERER']) && is_string($_SERVER['HTTP_REFERER'])) {
          $referer = trim($_SERVER['HTTP_REFERER']);
          $parsedRefererPath = parse_url($referer, PHP_URL_PATH);
          if (is_string($parsedRefererPath)) {
            $refererPath = $parsedRefererPath;
          }
        }
        $requestPath = '';
        if (isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI'])) {
          $parsedRequestPath = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
          if (is_string($parsedRequestPath)) {
            $requestPath = $parsedRequestPath;
          }
        }
        $normalizedBasePath = '/' . trim((string) $this->basePath, '/');
        if ($normalizedBasePath !== '/') {
          $normalizedBasePath .= '/';
        }
        $basePathPrefix = ($normalizedBasePath === '/')
          ? ''
          : rtrim($normalizedBasePath, '/');
        $systemRequestBase = trim((string) $this->systemRequestBase, '/');
        if ($systemRequestBase === '') {
          $systemRequestBase = 'system/api';
        }
        $sitesDirectorySegment = '/' . trim((string) $this->sitesDirectory, '/') . '/';
        $sitePathSegments = array(
          $sitesDirectorySegment,
          '/sites/',
          '/_sites/',
        );
        $extractSiteNameFromPath = function ($pathValue = '') use ($sitePathSegments) {
          if (!is_string($pathValue) || $pathValue === '') {
            return '';
          }
          foreach ($sitePathSegments as $segment) {
            if ($segment === '' || strpos($pathValue, $segment) === FALSE) {
              continue;
            }
            $sitepath = substr($pathValue, strpos($pathValue, $segment) + strlen($segment));
            $siteparts = explode('/', trim($sitepath, '/'));
            if (
              isset($siteparts[0]) &&
              is_string($siteparts[0]) &&
              trim($siteparts[0]) !== ''
            ) {
              return trim($siteparts[0]);
            }
          }
          return '';
        };
        $singleSiteName = SingleSite::name($this);
        $multisiteUrlName = $singleSiteName === '' ? $extractSiteNameFromPath($refererPath) : '';
        $sitename = $singleSiteName === '' ? $multisiteUrlName : $singleSiteName;
        // D6: single-site mode resolution mirroring Node connectionSettings.js
        // (179-196). In single-site mode the referer has no /_sites/<name>/
        // segment so $sitename is blank. Resolve from the single-site manifest
        // (HAXCMS_ROOT/site.json) so the siteToken mints for user:sitename
        // instead of 'user:' (which wouldn't validate against the site API).
        if ($sitename === '') {
            $singleSiteJsonPath = HAXCMS_ROOT . '/site.json';
            if (file_exists($singleSiteJsonPath)) {
                $singleSiteJson = @file_get_contents($singleSiteJsonPath);
                if ($singleSiteJson !== false) {
                    $singleSite = json_decode($singleSiteJson);
                    if (
                        $singleSite &&
                        isset($singleSite->metadata) &&
                        isset($singleSite->metadata->site) &&
                        isset($singleSite->metadata->site->name) &&
                        is_string($singleSite->metadata->site->name) &&
                        $singleSite->metadata->site->name !== ''
                    ) {
                        $sitename = (string) $singleSite->metadata->site->name;
                    }
                    else if (
                        $singleSite &&
                        isset($singleSite->name) &&
                        is_string($singleSite->name) &&
                        $singleSite->name !== ''
                    ) {
                        $sitename = (string) $singleSite->name;
                    }
                }
            }
        }
        // Security (SEC-SESSION): connection-settings is an open route (the
        // editor boots from it before login). Whether request tokens are
        // minted is decided by shouldIncludeRequestTokens (ordered rules:
        // Sec-Fetch-Site cross-site/same-site -> omit; authenticated (CLI,
        // valid Bearer JWT or store-checked refresh session) -> include;
        // security.requireSessionForRequestTokens -> omit; else include).
        $includeRequestTokens = $this->shouldIncludeRequestTokens()['include'];
        $siteToken = '';
        $userToken = '';
        if ($includeRequestTokens) {
          $requestTokenUser = $this->getRequestTokenUserName();
          // user token includes user and site name of the request
          $siteToken = $this->getRequestToken($requestTokenUser . ':' . $sitename);
          // user token is just the name of the logged in user
          $userToken = $this->getRequestToken($requestTokenUser);
        }
        $isDashboardRequest = FALSE;
        if ($this->getDeploymentProfile() !== 'single-site') {
          $pathContainsSiteSegment = function ($pathValue = '') use ($sitePathSegments) {
            if (!is_string($pathValue) || $pathValue === '') {
              return FALSE;
            }
            foreach ($sitePathSegments as $segment) {
              if ($segment !== '' && strpos($pathValue, $segment) !== FALSE) {
                return TRUE;
              }
            }
            return FALSE;
          };
          $systemRequestSegment = '/' . trim((string) $systemRequestBase, '/') . '/';
          $requestLooksSystemApi = (
            is_string($requestPath) &&
            $requestPath !== '' &&
            strpos($requestPath, $systemRequestSegment) !== FALSE
          );
          if (is_string($requestPath) && $requestPath !== '' && !$requestLooksSystemApi) {
            $isDashboardRequest = !$pathContainsSiteSegment($requestPath);
          }
          else if (is_string($refererPath) && $refererPath !== '') {
            $isDashboardRequest = !$pathContainsSiteSegment($refererPath);
          }
          else if (is_string($requestPath) && $requestPath !== '') {
            $isDashboardRequest = !$pathContainsSiteSegment($requestPath);
          }
        }
        if ($isDashboardRequest) {
          $sitename = '';
          $multisiteUrlName = '';
        }
        // For the system API, strip any site-specific path segments (sites/{siteName}).
        // The system API always lives at the HAXcms installation root, never under
        // a sites/{siteName} subdirectory.
        $systemOnlyBasePath = $normalizedBasePath;
        foreach ($sitePathSegments as $segment) {
          if ($segment !== '' && ($pos = strpos($systemOnlyBasePath, $segment)) !== FALSE) {
            $stripped = rtrim(substr($systemOnlyBasePath, 0, $pos), '/');
            $systemOnlyBasePath = ($stripped === '') ? '/' : $stripped . '/';
            break;
          }
        }
        $baseApiPath = $systemRequestBase . '/';
        // Always prepend the installation base path (with any sites/{siteName}
        // segments already stripped via $systemOnlyBasePath). This matters for
        // HAXiam / subdirectory deployments where the install lives at e.g.
        // /bto108/ — the system API is at /bto108/system/api/v1, not at the
        // server root. Dashboard requests need this prefix just as much as
        // site requests; the dashboard vs site distinction only affects the
        // site-segment stripping which has already happened above.
        if ($systemOnlyBasePath !== '/') {
          $baseApiPath = rtrim($systemOnlyBasePath, '/') . '/' . $baseApiPath;
        }
        else {
          $baseApiPath = '/' . $baseApiPath;
        }
        // Always ensure the system API path is absolute so the browser never
        // resolves it relative to the current page URL.
        if ($baseApiPath === '' || $baseApiPath[0] !== '/') {
          $baseApiPath = '/' . $baseApiPath;
        }
        $systemApiV1BasePath = $baseApiPath . 'v1/';
        $systemApiBase = rtrim($systemApiV1BasePath, '/');
        $siteApiBase = $basePathPrefix . '/x/api';
        if ($multisiteUrlName !== '') {
          $siteApiBase =
            $basePathPrefix .
            '/' .
            trim((string) $this->sitesDirectory, '/') .
            '/' .
            rawurlencode($multisiteUrlName) .
            '/x/api';
        }
        $settings = new stdClass();
        // Core v1 connection tokens (minimal, mirror NodeJS output)
        $settings->token = $this->getRequestToken();
        // Security (SEC-SESSION): siteToken / userToken keys are OMITTED (not
        // empty) for unauthenticated callers; the front-end registries treat a
        // missing key as "no token".
        if ($includeRequestTokens) {
          $settings->siteToken = $siteToken;
          $settings->userToken = $userToken;
        }
        $settings->siteApiBasePath = $siteApiBase;
        $settings->siteOpenApiPath = $siteApiBase . '/openapi.json';
        $settings->systemApiBasePath = $systemApiBase;
        $settings->systemOpenApiPath = $systemApiBase . '/openapi.json';
        // Resolve system API paths from OpenAPI spec by operationId (mirrors NodeJS behavior)
        $settings->login = $this->resolveSystemOperationPath(
          'sessionLogin', $systemApiV1BasePath, 'session/login'
        );
        $settings->refreshUrl = $this->resolveSystemOperationPath(
          'sessionRefreshGet', $systemApiV1BasePath, 'session/refresh'
        );
        $settings->logout = $this->resolveSystemOperationPath(
          'sessionLogout', $systemApiV1BasePath, 'session/logout'
        );
        $settings->connectionTest = $this->resolveSystemOperationPath(
          'sessionConnectionTestGet', $systemApiV1BasePath, 'session/connection-test'
        );
        $settings->getUserDataPath = $this->resolveSystemOperationPath(
          'sessionUserGet', $systemApiV1BasePath, 'session/user'
        );
        $settings->getUserDataHeaders = new stdClass();
        if ($includeRequestTokens) {
          $settings->getUserDataHeaders->{'X-HAXCMS-User-Token'} = $userToken;
        }
        $settings->userTokenHeader = 'X-HAXCMS-User-Token';
        $settings->redirectUrl = $this->basePath;
        // v1 appStore (match NodeJS structure: url, params, headers)
        $appStorePath = $this->resolveSystemOperationPath(
          'generateAppStore', $systemApiV1BasePath, 'integrations/app-store'
        );
        $settings->appStore = new stdClass();
        $settings->appStore->url = $appStorePath;
        $settings->appStore->params = new stdClass();
        $settings->appStore->params->siteName = $sitename;
        $settings->appStore->headers = new stdClass();
        if ($includeRequestTokens) {
          $settings->appStore->headers->{'X-HAXCMS-Site-Token'} = $siteToken;
        }
        // one site at the web root: the editor's user menu links to the
        // system's screens instead of a list of sites. Same as haxcms-nodejs.
        if (SingleSite::isOn($this)) {
          $settings->singleSite = true;
          $settings->backLink = SingleSite::workbench($this) . '?admin=admin';
        }
        // HAXIAM specific endpoints - only add if HAXIAM mode is enabled
        if (isset($this->config->iam) && $this->config->iam) {
            $settings->haxiamAddUserAccess = $this->resolveSystemOperationPath(
              'haxiamAddUserAccess', $systemApiV1BasePath, 'haxiamAddUserAccess'
            );
            $settings->haxiamListUserAccess = $this->resolveSystemOperationPath(
              'haxiamListUserAccess', $systemApiV1BasePath, 'haxiamListUserAccess'
            );
            // haxtheweb/issues#3508: the user scope is one folder for every
            // user here (until haxtheweb/issues#2479) and entity scope=user is
            // refused; saying so lets the editor skip it instead of getting a
            // 400. Same as haxcms-nodejs connectionSettings.js.
            $settings->sharedUserScope = true;
        }
        // haxtheweb/issues#3548: the workbench offers "Change address" only
        // where this server allows it. Same as haxcms-nodejs.
        include_once dirname(__FILE__) . '/SiteAddress.php';
        if (SiteAddress::isRenameEnabled($this)) {
            $settings->siteRename = true;
        }
        // haxtheweb/issues#3335: the sign-in screen offers "Email me a
        // sign-in link" only where one can be sent. Same as haxcms-nodejs.
        include_once dirname(__FILE__) . '/HAXCMSAccountEmail.php';
        if (HAXCMSAccountEmail::canSendLinks($this)) {
            $settings->emailSignIn = true;
        }
        // allow for overrides in config.php
        if (isset($this->config->appJWTConnectionSettings)) {
            foreach ($this->config->appJWTConnectionSettings as $key => $value) {
                if (isset($this->config->appJWTConnectionSettings->{$key})) {
                    // defer to the config.php setting
                    $settings->{$key} = $value;
                }
            }
        }
        $this->dispatchEvent('haxcms-connection-settings', $settings);
        return $settings;
    }
    /**
     * Resolve a system API path by operationId from the OpenAPI spec.
     * Mirrors NodeJS resolveSystemOperationPath behavior.
     */
    private function resolveSystemOperationPath(
        $operationId = '',
        $systemApiV1BasePath = '',
        $fallbackRelativePath = ''
    ) {
        $normalizedSystemBasePath = rtrim($systemApiV1BasePath, '/') . '/';
        $fallbackPath = ltrim($fallbackRelativePath, '/');
        $fallbackRoute = $normalizedSystemBasePath . $fallbackPath;
        $operationPaths = $this->getSystemOpenApiOperationPaths();
        if (!is_array($operationPaths) || !isset($operationPaths[$operationId])) {
            return $fallbackRoute;
        }
        $configuredPath = trim($operationPaths[$operationId]);
        if ($configuredPath === '') {
            return $fallbackRoute;
        }
        $normalizedConfiguredPath = $this->normalizePath($configuredPath);
        $normalizedSpecBasePath = '/system/api/v1';
        if ($normalizedConfiguredPath === $normalizedSpecBasePath) {
            return rtrim($normalizedSystemBasePath, '/');
        }
        if (strpos($normalizedConfiguredPath, $normalizedSpecBasePath . '/') === 0) {
            $routeSuffix = ltrim(
                substr($normalizedConfiguredPath, strlen($normalizedSpecBasePath)),
                '/'
            );
            return $normalizedSystemBasePath . $routeSuffix;
        }
        return $fallbackRoute;
    }
    /**
     * Normalize a path string for safe comparison.
     */
    private function normalizePath($pathValue = '') {
        $normalized = (string) $pathValue;
        if ($normalized === '') {
            return '/';
        }
        $normalized = preg_replace('/\/+/', '/', $normalized);
        if ($normalized[0] !== '/') {
            $normalized = '/' . $normalized;
        }
        if (strlen($normalized) > 1 && substr($normalized, -1) === '/') {
            $normalized = substr($normalized, 0, -1);
        }
        return $normalized;
    }
    /**
     * Parse system OpenAPI spec and return operationId => path map.
     * Parsed once per request and cached in a static variable.
     */
    private function getSystemOpenApiOperationPaths() {
        static $cachedPaths = null;
        if ($cachedPaths !== null) {
            return $cachedPaths;
        }
        $operationPaths = array();
        $specFile = dirname(__FILE__) . '/systemRoutes/openapi/system-spec.yaml';
        if (!file_exists($specFile)) {
            $cachedPaths = $operationPaths;
            return $cachedPaths;
        }
        $raw = @file_get_contents($specFile);
        if ($raw === false) {
            $cachedPaths = $operationPaths;
            return $cachedPaths;
        }
        $lines = explode("\n", $raw);
        $currentPath = '';
        $httpMethods = array('get', 'post', 'put', 'patch', 'delete');
        foreach ($lines as $line) {
            $trimmed = rtrim($line);
            // Detect path lines: they start with "  /path:" or "  /path:"
            if (preg_match('/^(\s*)\/\S+:\s*$/', $trimmed, $matches)) {
                $indent = strlen($matches[1]);
                // Only treat as a new path if indent is 2 (top-level under paths)
                if ($indent === 2) {
                    $currentPath = trim(substr($trimmed, 0, strpos($trimmed, ':')));
                }
                continue;
            }
            // Detect method lines under the current path: 4-space indent
            if ($currentPath !== '' && preg_match('/^    (get|post|put|patch|delete):\s*$/', $trimmed, $methodMatches)) {
                $currentMethod = $methodMatches[1];
                continue;
            }
            // Detect operationId lines under a method
            if ($currentPath !== '' && preg_match('/^      operationId:\s*(\S+)\s*$/', $trimmed, $opMatches)) {
                $opId = $opMatches[1];
                if ($opId !== '' && !isset($operationPaths[$opId])) {
                    $operationPaths[$opId] = $currentPath;
                }
            }
        }
        $cachedPaths = $operationPaths;
        return $cachedPaths;
    }
    /**
     * Security (SEC-RATELIMIT): the shared store throttles and budgets keep
     * their counters in, or null when it could not be set up.
     */
    public function getCacheStore() {
      return $this->cache ? $this->cache : null;
    }
    /**
     * Get cache data from file system
     */
    public function getCache($key) {
      // sanity check that we can cache data locally
      if (is_null($this->cache)) {
        return null;
      }
      return $this->cache->retrieve($key);
    }
    /**
     * Set cache data on file system
     */
    public function setCache($key, $data, $expiration = 86400) {
      // sanity check that we can cache data locally
      if (is_null($this->cache)) {
        return null;
      }
      return $this->cache->store($key, $data, $expiration);
    }
    /**
     * Static cache a variable that may be called multiple times
     * in one transaction yet has same result
     */
    public function &staticCache($name, $default_value = NULL, $reset = FALSE) {
      static $data = array(), $default = array();
      if (isset($data[$name]) || array_key_exists($name, $data)) {
        if ($reset) {
          $data[$name] = $default[$name];
        }
        return $data[$name];
      }
      if (isset($name)) {
        if ($reset) {
          return $data;
        }
        $default[$name] = $data[$name] = $default_value;
        return $data[$name];
      }
      foreach ($default as $name => $value) {
        $data[$name] = $value;
      }
      return $data;
    }
    /**
     * Return the link to the cdn to use for serving dynamic pages
     * if $site defines a dynamicCDN endpoint then this overrides
     * any global setting. Useful for locally developed custom builds.
     */
    public function getCDNForDynamic($site = null) {
      if ($site && isset($site->manifest->metadata->site->dynamicCDN)) {
        return $site->manifest->metadata->site->dynamicCDN;
      }
      return $this->cdn;
    }
    /**
     * generate a hash based on the SHA of the git commit
     */
    public function cacheBusterHash($prepend = '?') {
      $buster = &$this->staticCache(__FUNCTION__);
      if (!isset($buster)) {
        $buster = $this->getCache('git-sha');
        if (is_null($buster)) {
          $buster = $prepend;
          // for NON .git deploys or they brick
          if (file_exists(HAXCMS_ROOT . '\/.git\/')) {
            // open the system itself
            $git = new Git();
            $repo = $git->open(HAXCMS_ROOT, false);
            $buster .= $this->getRequestToken($repo->currentSHA());
          }
          else {
            $buster .= $this->getRequestToken($this->getHAXCMSVersion());
          }
          $this->setCache('git-sha', $buster);
        }
      }
      return $buster;
    }
    /**
     * Test and ensure the name being returned is a location currently unused
     */
    public function getUniqueName($name)
    {
        $location = $name;
        $loop = 0;
        $original = $location;
        while (
            file_exists(HAXCMS_ROOT . '/' . $this->sitesDirectory . '/' . $location)
        ) {
            $loop++;
            $location = $original . '-' . $loop;
        }
        return $location;
    }
    /**
     * Validate a JTW during POST
     */
    public function validateJWT($endOnInvalid = TRUE)
    {
      if ($this->isCLI()) {
        return TRUE;
      }
      $request = FALSE;
      if (isset($this->sessionJwt) && $this->sessionJwt != null && $request = $this->decodeJWT($this->sessionJwt)) {
      }
      // if we were able to find a valid JWT in that mess, try and validate it
      if (  
          $request != FALSE &&
          isset($request->id) &&
          // Security (SEC-SESSION): constant-time, type-strict compare.
          $this->safeStringCompare($this->getRequestToken('user'), is_string($request->id) ? $request->id : '') &&
          isset($request->user) &&
          $this->validateUser($request->user)) {
        return TRUE;
      }
      $code = 403;
      // allow for rewriting this
      if ($code == 403 && $endOnInvalid) {
        header('Status: 403');
        print '{"status": 403, "data": "Invalid token"}';
        exit();
      }
      return FALSE;
    }
    /**
     * Deployment profile controls platform-level MCP defaults.
     */
    public function getDeploymentProfile() {
      // one site, however the rest of config.json was filled in
      if (SingleSite::isOn($this)) {
        return 'single-site';
      }
      if (!isset($this->config->deploymentProfile) || $this->config->deploymentProfile == '') {
        return 'single-site';
      }
      $profile = strtolower((string) $this->config->deploymentProfile);
      $validProfiles = array('single-site', 'self-hosted-multi-site', 'haxiam-managed');
      if (in_array($profile, $validProfiles)) {
        return $profile;
      }
      return 'single-site';
    }
    /**
     * MCP availability policy.
     */
    public function isMCPEnabled() {
      if (!isset($this->config->mcp) || !isset($this->config->mcp->enabled)) {
        return FALSE;
      }
      return ($this->config->mcp->enabled === TRUE);
    }
    /**
     * MCP write-protection policy (true means write calls must be blocked).
     */
    public function isMCPReadOnly() {
      if (!$this->isMCPEnabled()) {
        return TRUE;
      }
      if (!isset($this->config->mcp) || !isset($this->config->mcp->readOnly)) {
        return TRUE;
      }
      return ($this->config->mcp->readOnly !== FALSE);
    }
    /**
     * MCP write capability helper.
     */
    public function isMCPWriteEnabled() {
      return ($this->isMCPEnabled() && !$this->isMCPReadOnly());
    }

    /**
     * Generate a base 64 hash
     */
    private function hmacBase64($data, $key)
    {
        // generate the hash
        $hmac = base64_encode(
            hash_hmac('sha256', (string) $data, (string) $key, true)
        );
        // strip unsafe content post encoding
        return strtr($hmac, array(
            '+' => '-',
            '/' => '_',
            '=' => ''
        ));
    }
    /**
     * Add an event listener
     */
    public function addEventListener($event, $callback = NULL) {
        // Adding or removing a callback
        if ($callback !== NULL) {
            if ($callback) {
                $this->events[$event][] = $callback;
            }
            else {
                unset($this->events[$event]);
            }
        }
    }
    /**
     * Tell an event to fire so that things can respond to it.
     * This will pass value around by reference and each event invoking
     * has a chance to modify the value in place
     */
    public function dispatchEvent($event, &$value = NULL) {
        if (isset($this->events[$event])) // Fire a callback
        {
            foreach($this->events[$event] as $function)
            {
                call_user_func_array($function, array(&$value));
            }
            return $value;
        }
    }
}

class DirFilter extends RecursiveFilterIterator
{
    protected $exclude;
    public function __construct($iterator, array $exclude)
    {
        parent::__construct($iterator);
        $this->exclude = $exclude;
    }
    public function accept(): bool
    {
        return !($this->isDir() && in_array($this->getFilename(), $this->exclude));
    }
    public function getChildren(): ?\RecursiveFilterIterator
    {
        return new DirFilter($this->getInnerIterator()->getChildren(), $this->exclude);
    }
}