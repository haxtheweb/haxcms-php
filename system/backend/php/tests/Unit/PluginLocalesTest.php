<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/lib/plugins/HAXCMSPluginSystem.php';

/**
 * What plugins say about themselves in the reader's language (lib/plugins/HAXCMSPluginLocales.php, haxcms-plugins
 * spec/07). Mirrors haxcms-nodejs test/unit/plugin-locales.test.cjs: the same fixture plugin, the same answers.
 */
class PluginLocalesTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../fixtures/plugin-locales/locale-sample';
    private $root;
    private $haxcms;
    private $opts;

    protected function setUp(): void
    {
        if (!is_file(HAXCMSPluginEngine::defaultSpecDir() . '/schema/plugin.schema.json')) {
            $this->markTestSkipped('plugin spec not found (set HAXCMS_PLUGIN_SPEC_DIR)');
        }
        putenv('HAXCMS_PLUGIN_DIRS');
        putenv('HAXCMS_PLUGINS');
        $this->haxcms = $GLOBALS['HAXCMS'] ?? null;
        $GLOBALS['HAXCMS'] = new class {
            public function getDeploymentProfile()
            {
                return 'self-hosted-multi-site';
            }
        };
        $this->root = HAXCMSPluginEngine::tempDir('haxcms-plugin-locales-');
        mkdir("$this->root/_config", 0775, true);
        mkdir("$this->root/_sites", 0775, true);
        self::copyTree(self::FIXTURE, "$this->root/_plugins/locale-sample");
        HAXCMSPluginSystem::reset();
        HAXCMSPluginSystem::configure(['root' => $this->root]);
        $this->opts = ['root' => $this->root, 'user' => HAXCMSPluginSystem::userRecord('locale-user')];
    }

    protected function tearDown(): void
    {
        $GLOBALS['HAXCMS'] = $this->haxcms;
        HAXCMSPluginSystem::configure([]);
        HAXCMSPluginSystem::reset();
        if ($this->root) {
            self::removeTree($this->root);
        }
    }

    private static function copyTree($from, $to)
    {
        mkdir($to, 0775, true);
        foreach (array_diff(scandir($from), ['.', '..']) as $e) {
            is_dir("$from/$e") ? self::copyTree("$from/$e", "$to/$e") : copy("$from/$e", "$to/$e");
        }
    }

    private static function removeTree($dir)
    {
        if (!is_dir($dir) || is_link($dir)) {
            @unlink($dir);
            return;
        }
        foreach (array_diff(scandir($dir), ['.', '..']) as $e) {
            self::removeTree("$dir/$e");
        }
        @rmdir($dir);
    }

    private function sample($lang = '')
    {
        foreach (HAXCMSPluginSystem::registry(null, $this->opts + ['lang' => $lang]) as $entry) {
            if ($entry['id'] === 'locale-sample') {
                return $entry;
            }
        }
        $this->fail('locale-sample is not installed');
    }

    /** PLC-01 the registry answers in the language asked for */
    public function testTheRegistryAnswersInTheLanguage()
    {
        $entry = $this->sample('fr');
        $this->assertSame('Exemple de langue', $entry['title']);
        $this->assertSame('Dit quelques mots sur lui-même.', $entry['description']);
        $this->assertSame('Emplacement', $entry['enableOptions'][0]['title']);
        $this->assertSame(['top' => 'En haut', 'bottom' => 'Bottom'], $entry['enableOptions'][0]['options']);
        $this->assertSame(['title' => 'Exemple', 'group' => 'Content'], $entry['admin']['panel']);
    }

    /** PLC-02 only text changes: ids, keys and shape are the English entry's */
    public function testOnlyTextChanges()
    {
        $english = $this->sample();
        $french = $this->sample('fr');
        $this->assertSame('Locale sample', $english['title']);
        $this->assertSame('locale-sample', $french['id']);
        $this->assertSame(array_keys($english), array_keys($french));
        $this->assertArrayNotHasKey('nothing', $french);
        $this->assertEquals($english, $this->sample());
    }

    /** PLC-03 a regional code reads its language; YAML works; unknown and unsafe codes are English */
    public function testLanguageCodes()
    {
        $this->assertSame('Exemple de langue', $this->sample('fr-CA')['title']);
        $this->assertSame('Exemple de langue', $this->sample('fr_FR')['title']);
        $this->assertSame('Beispiel', $this->sample('de')['title']);
        foreach (['en', 'en-GB', 'xx', '', '../../secret', 'constructor', 'fr/../de', ['fr'], str_repeat('f', 99)] as $lang) {
            $this->assertSame('Locale sample', $this->sample($lang)['title'], json_encode($lang));
        }
    }

    /** PLC-04 the settings form is translated by property, nested ones too; values never */
    public function testTheSettingsForm()
    {
        $r = HAXCMSPluginSystem::settings(null, 'locale-sample', $this->opts + ['lang' => 'fr']);
        $this->assertSame(200, $r['status']);
        list($limit, $reasons, $level) = $r['body']['fields'];
        $this->assertSame('Combien', $limit['title']);
        $this->assertSame('The most to show', $limit['description']);
        $this->assertSame('number', $limit['inputMethod']);
        $this->assertSame('Reasons', $reasons['title']);
        $this->assertSame('Id', $reasons['properties'][0]['title']);
        $this->assertSame('Libellé', $reasons['properties'][1]['title']);
        $this->assertSame(['low' => 'Low', 'high' => 'Élevé'], $level['options']);
    }

    /** PLC-05 a broken or missing file leaves English */
    public function testABrokenFileLeavesEnglish()
    {
        $dir = "$this->root/broken";
        mkdir("$dir/registries/locales", 0775, true);
        file_put_contents("$dir/registries/locales/fr.json", '{ nope');
        file_put_contents("$dir/registries/locales/es.json", '["a"]');
        $log = ini_set('error_log', '/dev/null');
        foreach (['fr', 'es', 'it'] as $lang) {
            $this->assertSame([], HAXCMSPluginLocales::wordsOf($dir, $lang));
        }
        ini_set('error_log', (string) $log);
    }

    /** PLC-06 contributions: dashboard entries by id, Merlin by program name, choices and providers by plugin */
    public function testContributions()
    {
        $plugins = [
            (object) ['id' => 'locale-sample', 'dir' => self::FIXTURE, 'manifest' => ['title' => 'Locale sample']],
            (object) ['id' => 'other', 'dir' => '/nowhere', 'manifest' => ['title' => 'Other']],
        ];
        $data = [
            'contributions' => [
                ['plugin' => 'locale-sample', 'id' => 'sample-tour', 'label' => 'Take a look', 'action' => ['kind' => 'tour', 'steps' => [['title' => 'First'], ['title' => 'Second']]]],
                ['plugin' => 'other', 'id' => 'sample-tour', 'label' => 'Take a look'],
            ],
            'choices' => ['import.platform' => [['id' => 'locale-sample', 'title' => 'Locale sample', 'input' => 'url']]],
            'contracts' => ['insights.check' => ['provides' => ['link.status'], 'providers' => [
                ['title' => 'Locale sample', 'provides' => ['link.status']],
                ['title' => 'Other', 'provides' => []],
            ]]],
            'merlin' => [['plugin' => 'locale-sample', 'option' => ['title' => 'Do the sample', 'value' => ['machineName' => 'do-sample', 'placeholder' => 'Find one']]]],
            'admin' => [],
            'webmcp' => [],
        ];
        $french = HAXCMSPluginLocales::localizeContributions($data, $plugins, 'fr');
        $this->assertSame('Jeter un œil', $french['contributions'][0]['label']);
        $this->assertSame([['title' => 'First'], ['title' => 'Deuxième']], $french['contributions'][0]['action']['steps']);
        $this->assertSame('Take a look', $french['contributions'][1]['label']);
        $this->assertSame('Exemple de langue', $french['choices']['import.platform'][0]['title']);
        $this->assertSame(['Exemple de langue', 'Other'], array_column($french['contracts']['insights.check']['providers'], 'title'));
        $this->assertSame("Faire l'exemple", $french['merlin'][0]['option']['title']);
        $this->assertSame('En trouver un', $french['merlin'][0]['option']['value']['placeholder']);
        $this->assertSame('do-sample', $french['merlin'][0]['option']['value']['machineName']);
        $this->assertSame($data, HAXCMSPluginLocales::localizeContributions($data, $plugins, 'en'));
    }
}
