<?php
/**
 * Entity storage conformance (haxtheweb/issues#3447, #3055 Phase 4).
 *
 * tests/conformance/ is this repo's copy of the cases in
 * https://github.com/haxtheweb/json-outline-schema/tree/master/conformance/entities
 * haxcms-nodejs runs the same cases (test/conformance/,
 * test/unit/entity-conformance.test.cjs); a case id names the same behavior
 * in both backends.
 */
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/EntityRegistry.php';
require_once __DIR__ . '/../../lib/ConfigStorage.php';
require_once __DIR__ . '/../../lib/StorageResolver.php';
require_once __DIR__ . '/../../lib/SiteWriteLock.php';

class EntityConformanceWorkFailed extends RuntimeException
{
    public $errorCode = 'work-failed';
}

class EntityConformanceTest extends TestCase
{
    const SITE_UUID = '3c2f6a1e-8b7d-4e55-9f0a-5d1b2c3e4f60';

    private $base;
    private $held = array();

    protected function tearDown(): void
    {
        foreach ($this->held as $handle) {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
        $this->held = array();
        if ($this->base && is_dir($this->base)) {
            self::rrmdir($this->base);
        }
        $this->base = null;
    }

    private static function cases($name)
    {
        return json_decode(file_get_contents(__DIR__ . '/../conformance/entities/' . $name . '.json'), true);
    }

    private static function rrmdir($dir)
    {
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                self::rrmdir($path);
            }
            else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    // a fresh {system} and {site} for one case
    private function roots($systemInsideSite = false, $siteUuid = self::SITE_UUID)
    {
        $this->base = sys_get_temp_dir() . '/hax-entity-conf-' . bin2hex(random_bytes(6));
        $siteDirectory = $this->base . '/sites/demo';
        mkdir($siteDirectory, 0777, true);
        $system = $systemInsideSite ? $siteDirectory . '/_private' : $this->base . '/_config';
        @mkdir($system, 0777, true);
        $fill = function ($template) use ($system, $siteDirectory, $siteUuid) {
            return str_replace(array('{system}', '{site}', '{siteUuid}'), array($system, $siteDirectory, $siteUuid), $template);
        };
        return array(
            'system' => $system,
            'siteDirectory' => $siteDirectory,
            'site' => array('siteDirectory' => $siteDirectory, 'id' => $siteUuid),
            // a second site folder that carries the same id
            'otherSite' => array('siteDirectory' => $this->base . '/sites/demo-copy', 'id' => $siteUuid),
            'fill' => $fill,
        );
    }

    private static function siteFiles($dir, $prefix = '')
    {
        $out = array();
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (is_dir($dir . '/' . $entry)) {
                $out = array_merge($out, self::siteFiles($dir . '/' . $entry, $prefix . $entry . '/'));
            }
            else {
                $out[] = $prefix . $entry;
            }
        }
        return $out;
    }

    private function assertSiteFolderHasNo($roots, $suffix)
    {
        foreach (self::siteFiles($roots['siteDirectory']) as $file) {
            $this->assertFalse(substr($file, -strlen($suffix)) === $suffix, $suffix . ' is under the site folder');
        }
    }

    // the change a conformance "update" step makes
    private static function merge($step)
    {
        return function ($current) use ($step) {
            return array_merge($current === null ? array() : $current, $step['merge']);
        };
    }

    private static function errorCodeOf($e)
    {
        return isset($e->errorCode) ? $e->errorCode : null;
    }

    public static function resolverCases()
    {
        $out = array();
        foreach (self::cases('resolver')['cases'] as $case) {
            $out[$case['id'] . ' ' . $case['title']] = array($case);
        }
        return $out;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('resolverCases')]
    public function testResolver($case)
    {
        $roots = $this->roots(!empty($case['systemInsideSite']), array_key_exists('siteUuid', $case) ? $case['siteUuid'] : self::SITE_UUID);
        $context = array('systemDirectory' => $roots['system'], 'site' => $case['withSite'] ? $roots['site'] : null);
        if (isset($case['expect']['error'])) {
            try {
                StorageResolver::resolve($case['scope'], $context);
                $this->fail('expected ' . $case['expect']['error']);
            }
            catch (StorageResolverException $e) {
                $this->assertSame($case['expect']['error'], $e->errorCode);
            }
            return;
        }
        $resolved = StorageResolver::resolve($case['scope'], $context);
        $this->assertSame($roots['fill']($case['expect']['directory']), $resolved['directory']);
        $this->assertSame($case['expect']['public'], $resolved['public']);
    }

    public static function configCases()
    {
        $out = array();
        foreach (array('config', 'document') as $file) {
            foreach (self::cases($file)['cases'] as $case) {
                $out[$case['id'] . ' ' . $case['title']] = array($case, $file);
            }
        }
        return $out;
    }

    private function configStorage($roots, $scope = null, $secret = false, $lockTimeoutMs = null, $pattern = false, $file = 'config', $site = 'site')
    {
        $entry = self::cases($file)[$pattern ? 'patternDefinition' : 'definition'];
        if ($scope !== null) {
            $entry['scope'] = $scope;
            $entry['storage']['scope'] = $scope;
        }
        if ($secret) {
            $entry['storage']['secret'] = true;
        }
        $context = array('systemDirectory' => $roots['system'], 'site' => $roots[$site]);
        if ($lockTimeoutMs !== null) {
            $context['lockTimeoutMs'] = $lockTimeoutMs;
        }
        return new ConfigStorage(new EntityDefinition($entry), $context);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('configCases')]
    public function testConfig($case, $file)
    {
        $type = self::cases($file)['definition']['type'];
        foreach (isset($case['upgrades']) ? $case['upgrades'] : array() as $upgrade) {
            ConfigStorage::registerUpgrade($type, $upgrade['from'], function ($document) use ($upgrade) {
                return array_merge($document, $upgrade['set']);
            });
        }
        try {
            $this->runConfigCase($case, $file);
        }
        finally {
            ConfigStorage::clearUpgrades($type);
        }
    }

    private function runConfigCase($case, $file)
    {
        if ((!empty($case['secret']) || !empty($case['modes'])) && DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('file modes are not kept on Windows');
        }
        if (!empty($case['links']) && DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('making a link needs a privilege on Windows');
        }
        $roots = $this->roots();
        $fill = $roots['fill'];
        $storages = array();
        foreach (array('site', 'otherSite') as $site) {
            $storages[$site] = $this->configStorage($roots, isset($case['scope']) ? $case['scope'] : null, !empty($case['secret']), null, !empty($case['pattern']), $file, $site);
        }
        foreach ($case['steps'] as $step) {
            $storage = $storages[isset($step['as']) ? $step['as'] : 'site'];
            if (isset($step['fill'])) {
                $step['value'][$step['fill']['field']] = str_repeat('x', $step['fill']['length']);
            }
            $expect = isset($step['expect']) ? $step['expect'] : array();
            $scoped = isset($step['scope']) ? array('scope' => $step['scope']) : array();
            $run = function () use ($storage, $step, $scoped) {
                switch ($step['op']) {
                    case 'save':
                        return $storage->write($step['key'], $step['value'], $scoped);
                    case 'load':
                        return $storage->read($step['key'], $scoped);
                    case 'delete':
                        return $storage->remove($step['key'], $scoped);
                    case 'update':
                        return $storage->update($step['key'], self::merge($step), $scoped);
                    case 'resave':
                        return $storage->write($step['key'], $storage->read($step['key'], $scoped), $scoped);
                    case 'list':
                        return array_map(function ($entity) use ($storage) {
                            return $entity->get($storage->primaryKey);
                        }, $storage->list($scoped));
                }
                return null;
            };
            if (isset($expect['error'])) {
                try {
                    $run();
                    $this->fail('expected ' . $expect['error']);
                }
                catch (RuntimeException $e) {
                    $this->assertSame($expect['error'], self::errorCodeOf($e));
                }
                continue;
            }
            switch ($step['op']) {
                case 'readFile':
                    $this->assertSame($expect['bytes'], file_get_contents($fill($step['path'])));
                    break;
                case 'writeFile':
                    @mkdir(dirname($fill($step['path'])), 0777, true);
                    file_put_contents($fill($step['path']), $step['bytes']);
                    break;
                case 'renameSite':
                    $this->assertTrue(rename($roots['siteDirectory'], $roots['otherSite']['siteDirectory']));
                    break;
                case 'symlink':
                    @mkdir(dirname($fill($step['path'])), 0777, true);
                    $this->assertTrue(symlink($fill($step['target']), $fill($step['path'])));
                    break;
                case 'fileExists':
                    $this->assertSame($expect['exists'], file_exists($fill($step['path'])));
                    break;
                case 'listDir':
                    $names = array_values(array_diff(scandir($fill($step['path'])), array('.', '..')));
                    sort($names);
                    $this->assertSame($expect['names'], $names);
                    break;
                case 'fileMode':
                    clearstatcache();
                    $this->assertSame($expect['mode'], sprintf('%04o', fileperms($fill($step['path'])) & 0777));
                    break;
                case 'siteFolderHasNo':
                    $this->assertSiteFolderHasNo($roots, $step['path']);
                    break;
                default:
                    $result = $run();
                    if (array_key_exists('value', $expect)) {
                        $this->assertSame($expect['value'], $result);
                    }
                    if (isset($expect['keys'])) {
                        $this->assertSame($expect['keys'], $result);
                    }
            }
        }
    }

    public static function lockCases()
    {
        $out = array();
        foreach (self::cases('lock')['cases'] as $case) {
            $out[$case['id'] . ' ' . $case['title']] = array($case);
        }
        return $out;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('lockCases')]
    public function testLock($case)
    {
        $doc = self::cases('lock');
        $roots = $this->roots();
        $options = array(
            'systemDirectory' => $roots['system'],
            'timeoutMs' => isset($case['timeoutMs']) ? $case['timeoutMs'] : 2000,
        );
        $site = $roots['site'];
        $this->assertSame($roots['fill']($doc['lockFile']), SiteWriteLock::lockPathFor($site, $options));
        $this->assertSame($roots['fill']($doc['systemLockFile']), SiteWriteLock::systemLockPathFor($options));
        foreach ($case['steps'] as $step) {
            $expect = isset($step['expect']) ? $step['expect'] : array();
            if ($step['op'] === 'holdLockElsewhere') {
                // a second open file description: its flock conflicts with
                // the one transaction() takes, as another request's would
                $lockPath = isset($step['lock']) && $step['lock'] === 'system'
                    ? SiteWriteLock::systemLockPathFor($options)
                    : SiteWriteLock::lockPathFor($site, $options);
                @mkdir(dirname($lockPath), 0700, true);
                $handle = fopen($lockPath, 'c');
                $this->assertTrue(flock($handle, LOCK_EX | LOCK_NB));
                $this->held[] = $handle;
                continue;
            }
            if ($step['op'] === 'leaveLock') {
                // a lock file nobody holds: with flock the file by itself
                // means nothing, whatever it names and however old it is
                $lockPath = SiteWriteLock::lockPathFor($site, $options);
                @mkdir(dirname($lockPath), 0700, true);
                $owners = array('gone' => '2147483646', 'earlier-self' => (string) getmypid(), 'running' => (string) getmypid());
                file_put_contents($lockPath, $owners[$step['owner']] . ' 0123456789abcdef');
                if (isset($step['ageSeconds'])) {
                    touch($lockPath, time() - $step['ageSeconds']);
                }
                continue;
            }
            if ($step['op'] === 'siteFolderHasNo') {
                $this->assertSiteFolderHasNo($roots, $step['path']);
                continue;
            }
            $run = null;
            if ($step['op'] === 'transaction') {
                $run = function () use ($site, $options) {
                    return SiteWriteLock::transaction($site, function () {
                        return true;
                    }, $options);
                };
            }
            else if ($step['op'] === 'nestedTransaction') {
                $run = function () use ($site, $options) {
                    return SiteWriteLock::transaction($site, function () use ($site, $options) {
                        return SiteWriteLock::transaction($site, function () {
                            return true;
                        }, $options);
                    }, $options);
                };
            }
            else if ($step['op'] === 'transactionThrows') {
                $run = function () use ($site, $options) {
                    return SiteWriteLock::transaction($site, function () {
                        throw new EntityConformanceWorkFailed('work failed');
                    }, $options);
                };
            }
            else if ($step['op'] === 'configSave' || $step['op'] === 'configUpdate') {
                $storage = $this->configStorage($roots, $step['scope'], false, $step['timeoutMs']);
                $run = function () use ($storage, $step) {
                    return $step['op'] === 'configUpdate'
                        ? $storage->update($step['key'], self::merge($step))
                        : $storage->write($step['key'], $step['value']);
                };
            }
            if (isset($expect['error'])) {
                try {
                    $run();
                    $this->fail('expected ' . $expect['error']);
                }
                catch (RuntimeException $e) {
                    $this->assertSame($expect['error'], self::errorCodeOf($e));
                }
            }
            else {
                $this->assertSame($expect['ran'], $run());
            }
        }
    }

    public function testEntitiesYamlDeclaresConfigEntitiesTheSpecAccepts()
    {
        $registry = new EntityRegistry();
        $places = array();
        foreach ($registry->getDefinitions() as $definition) {
            $storage = $definition->getStorageBlock();
            $this->assertContains($definition->getScope(), StorageResolver::SCOPES);
            if ($definition->getStorageType() !== 'config' || isset($storage['source'])) {
                continue;
            }
            $this->assertTrue(
                (!empty($storage['keys']) && !isset($storage['keyPattern'])) ||
                (isset($storage['keyPattern']) && $storage['keyPattern'] === 'machine-name' && !isset($storage['keys'])),
                $definition->getType() . ' declares its keys or the machine-name pattern'
            );
            if (isset($storage['scopes'])) {
                $this->assertContains($storage['scope'], $storage['scopes']);
                foreach ($storage['scopes'] as $scope) {
                    $this->assertContains($scope, StorageResolver::SCOPES);
                }
            }
            $this->assertStringContainsString('{key}', $storage['location']);
            $this->assertStringNotContainsString('..', $storage['location']);
            $this->assertFalse(!empty($storage['secret']) && $storage['scope'] === 'site', 'no secret entity in the public site scope');
            $this->assertFalse($definition->isReadOnly());
            // locations stay out of each other's way (ENTITIES.md)
            $this->assertDoesNotMatchRegularExpression('#(^|/)\\.#', $storage['location']);
            $this->assertStringStartsNotWith('entities/', $storage['location']);
            if ($storage['scope'] === 'system') {
                $this->assertDoesNotMatchRegularExpression('#^(siteData|user)(/|$)#', $storage['location']);
            }
            if ($storage['scope'] === 'user') {
                $this->assertStringStartsNotWith('files/', $storage['location']);
            }
            if (!empty($storage['secret'])) {
                $this->assertSame('internal', $definition->getAuth());
            }
            $place = $storage['scope'] . ':' . $storage['location'];
            $this->assertArrayNotHasKey($place, $places, 'two config entities share ' . $place);
            $places[$place] = true;
        }
    }

    // a secret is never readable by another user, not even while it is
    // being written: the temp file is 0600 before its first byte
    public function testSecretTempFileIsPrivateBeforeItIsWritten()
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('file modes are not kept on Windows');
        }
        $source = file_get_contents(__DIR__ . '/../../lib/ConfigStorage.php');
        $this->assertLessThan(strpos($source, '@fwrite($handle, $contents)'), strpos($source, '@chmod($temp, $mode)'));
        $roots = $this->roots();
        $old = umask(0022);
        try {
            ConfigStorage::writeFileAtomic($roots['system'] . '/secret.json', "{}\n", 0600);
        }
        finally {
            umask($old);
        }
        clearstatcache();
        $this->assertSame('0600', sprintf('%04o', fileperms($roots['system'] . '/secret.json') & 0777));
    }

    // public means safe to publish, not served raw: the managed site
    // .htaccess answers 404 for any _config path (haxcms-nodejs app.js does
    // the same for every request)
    public function testSiteHtaccessNeverServesConfigRaw()
    {
        $htaccess = file_get_contents(__DIR__ . '/../../../../boilerplate/site/.htaccess');
        $this->assertStringContainsString('RewriteRule "(^|/)_config(/|$)" - [R=404,L]', $htaccess);
    }
}
