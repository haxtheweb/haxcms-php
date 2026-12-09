<?php
/**
 * Read-only entity adapters (haxtheweb/issues#3055) and
 * GET /system/api/v1/entities/{type}[/{key}]. haxcms-nodejs has the same
 * tests in test/unit/read-only-storage.test.cjs.
 */
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/EntityRegistry.php';
require_once __DIR__ . '/../../lib/ReadOnlyStorage.php';
require_once __DIR__ . '/../../lib/ConfigStorage.php';
require_once __DIR__ . '/../../lib/NotImplementedStorage.php';

/**
 * Stands in for Operations: the same record methods, fixed data.
 */
class ReadOnlyStorageTestOperations
{
    public function themeEntityRecords()
    {
        return array(array('machineName' => 'theme-a', 'element' => 'theme-a', 'name' => 'Theme A', 'enabled' => true, 'hidden' => false));
    }

    public function skeletonEntityRecords()
    {
        return array(array('machineName' => 'blog', 'name' => 'blog', 'enabled' => true));
    }

    public function siteEntityRecords()
    {
        return array($this->siteEntityRecord('alpha'), $this->siteEntityRecord('beta'));
    }

    public function siteEntityRecord($folder)
    {
        if ($folder !== 'alpha' && $folder !== 'beta') {
            return null;
        }
        return (object) array(
            'id' => 'uuid-' . $folder,
            'metadata' => (object) array('site' => (object) array('name' => $folder), 'pageCount' => $folder === 'alpha' ? 2 : 0),
        );
    }
}

class ReadOnlyStorageTest extends TestCase
{
    private function registryWith($context)
    {
        $registry = new EntityRegistry();
        ReadOnlyStorageRegistry::registerOn($registry, $context);
        return $registry;
    }

    private function operationsContext()
    {
        return array('operations' => new ReadOnlyStorageTestOperations());
    }

    public function testEveryReadOnlyTypeDeclaresEnabledStorage()
    {
        $registry = new EntityRegistry();
        foreach (array('item', 'theme', 'skeleton', 'site', 'system') as $type) {
            $definition = $registry->getDefinition($type);
            $storage = $definition->getStorageBlock();
            $this->assertTrue($storage['enabled'], $type);
            $this->assertTrue($definition->isReadOnly(), $type);
        }
    }

    public function testThemeListsAndLoadsByElement()
    {
        $storage = $this->registryWith($this->operationsContext())->getStorage('theme');
        $this->assertCount(1, $storage->list());
        $this->assertSame('Theme A', $storage->load('theme-a')->get('name'));
        $this->assertNull($storage->load('theme-zzz'));
    }

    public function testSkeletonListsAndLoadsByName()
    {
        $storage = $this->registryWith($this->operationsContext())->getStorage('skeleton');
        $this->assertSame('blog', $storage->load('blog')->get('name'));
        $this->assertNull($storage->load('nope'));
    }

    public function testSiteListsAndLoadsByMachineName()
    {
        $storage = $this->registryWith($this->operationsContext())->getStorage('site');
        $this->assertCount(2, $storage->list());
        $this->assertSame(2, $storage->load('alpha')->get('metadata')['pageCount']);
        $this->assertNull($storage->load('../alpha'));
        $this->assertNull($storage->load('.git'));
        $this->assertNull($storage->load('gamma'));
    }

    public function testItemListsAndLoadsByIdOrSlug()
    {
        $site = (object) array('manifest' => (object) array('items' => array(
            (object) array('id' => 'item-1', 'slug' => 'welcome', 'title' => 'Welcome'),
            (object) array('id' => 'item-2', 'slug' => 'about', 'title' => 'About'),
        )));
        $storage = $this->registryWith(array('site' => $site))->getStorage('item');
        $this->assertCount(2, $storage->list());
        $this->assertSame('About', $storage->load('item-2')->get('title'));
        $this->assertSame('item-1', $storage->load('welcome')->get('id'));
        $this->assertNull($storage->load('missing'));
    }

    public function testItemHasNoAdapterWithoutASite()
    {
        $this->assertInstanceOf('NotImplementedStorage', $this->registryWith(array())->getStorage('item'));
    }

    public function testSystemAnswersOneRecordWithNoSecrets()
    {
        $haxcms = new class {
            public function getHAXCMSVersion()
            {
                return '26.0.0';
            }
        };
        $storage = $this->registryWith(array('haxcms' => $haxcms))->getStorage('system');
        $records = $storage->list();
        $this->assertCount(1, $records);
        $fields = $records[0]->getFields();
        ksort($fields);
        $this->assertSame(array('backend', 'name', 'version'), array_keys($fields));
        $this->assertSame('php', $storage->load('haxcms')->get('backend'));
    }

    public function testSaveAndDeleteRefuseWithReadOnly()
    {
        $storage = $this->registryWith(array('site' => array('manifest' => array('items' => array()))))->getStorage('item');
        try {
            $storage->delete('x');
            $this->fail('expected read-only');
        }
        catch (ReadOnlyStorageException $e) {
            $this->assertSame('read-only', $e->errorCode);
        }
    }

    public function testRouteListsAndLoadsSites()
    {
        include_once __DIR__ . '/../../lib/systemRoutes/v1/settings.php';
        $ops = new ReadOnlyStorageTestOperations();
        $list = haxcmsSystemEntityRecords('site', null, $ops);
        $this->assertSame(200, $list['status']);
        $this->assertSame('site', $list['data']['type']);
        $this->assertSame(2, $list['data']['count']);
        $one = haxcmsSystemEntityRecords('site', 'beta', $ops);
        $this->assertSame('beta', $one['data']['metadata']['site']['name']);
    }

    public function testRouteAnswers404ForMissingUnknownSiteLevelAndBadKeys()
    {
        include_once __DIR__ . '/../../lib/systemRoutes/v1/settings.php';
        $ops = new ReadOnlyStorageTestOperations();
        foreach (array(
            array('site', 'nope'),
            array('nope', null),
            array('item', null),
            array('file', null),
            array('plugin', '../escape'),
            array('config', 'apiKeys'),
        ) as $case) {
            $result = haxcmsSystemEntityRecords($case[0], $case[1], $ops);
            $this->assertSame(404, $result['__failed']['status'], json_encode($case));
        }
    }

    public function testRouteNeverServesATypeWhoseRecordsHaveAnOwner()
    {
        include_once __DIR__ . '/../../lib/systemRoutes/v1/settings.php';
        $ops = new ReadOnlyStorageTestOperations();
        foreach (array(array('job', null), array('job', 'job-0123456789abcdef0123')) as $case) {
            $result = haxcmsSystemEntityRecords($case[0], $case[1], $ops);
            $this->assertSame(404, $result['__failed']['status'], json_encode($case));
            $this->assertSame('entity type not found', $result['__failed']['message']);
        }
    }

    public function testRoutesAreMappedForGet()
    {
        include_once __DIR__ . '/../../lib/systemRoutes/SystemRoutesMap.php';
        include_once __DIR__ . '/../../lib/systemRoutes/SystemApiRouter.php';
        $routes = SystemRoutesMap::getRoutesForMethod('GET');
        $list = SystemApiRouter::matchRoute('v1/entities/site', $routes);
        $this->assertSame('v1/entities/:type', $list['route']);
        $this->assertSame(array('type' => 'site'), $list['params']);
        $one = SystemApiRouter::matchRoute('v1/entities/plugin/hax-analytics', $routes);
        $this->assertSame('v1/entities/:type/:key', $one['route']);
        $this->assertSame(array('type' => 'plugin', 'key' => 'hax-analytics'), $one['params']);
        // the descriptor list still answers at v1/entities
        $this->assertSame('v1/entities', SystemApiRouter::matchRoute('v1/entities', $routes)['route']);
    }
}
