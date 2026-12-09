<?php
/**
 * The attribution notice is built from the lineage file on disk and stamped into every page, so its links are checked
 * again when it is built: an http(s) address is a link, anything else is shown as its text. Mirrors haxcms-nodejs
 * test/unit/lineage-notice-links.test.cjs; the same cases, the same ids.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/HAXCMSLineage.php';

class LineageNoticeLinksTest extends TestCase
{
    private function entry(array $over = array())
    {
        return array_merge(array(
            'title' => 'Biology 2e',
            'source' => 'https://openstax.org/details/books/biology-2e',
            'author' => array('name' => 'OpenStax', 'url' => 'https://openstax.org'),
            'license' => array('id' => 'CC-BY-4.0', 'url' => 'https://creativecommons.org/licenses/by/4.0/'),
            'modified' => true,
        ), $over);
    }

    public function testLNL01HttpAddressesAreLinksAsBefore(): void
    {
        $this->assertSame(
            '<aside class="haxcms-attribution" data-haxcms-attribution aria-label="Attribution">'
            . '<p>This site is a remix of:</p><ul>'
            . '<li><a href="https://openstax.org/details/books/biology-2e">Biology 2e</a> by '
            . '<a href="https://openstax.org">OpenStax</a>, '
            . '<a href="https://creativecommons.org/licenses/by/4.0/" rel="license">CC-BY-4.0</a>, changed</li>'
            . '</ul></aside>',
            HAXCMSLineage::notice(array($this->entry()))
        );
    }

    public function testLNL02ASourceThatIsNotHttpIsShownAsText(): void
    {
        $html = HAXCMSLineage::notice(array($this->entry(array('source' => 'javascript:alert(1)'))));
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringContainsString('<li>Biology 2e by ', $html);
    }

    public function testLNL03AnAuthorAddressThatIsNotHttpIsShownAsText(): void
    {
        $html = HAXCMSLineage::notice(array($this->entry(array(
            'author' => array('name' => 'OpenStax', 'url' => 'javascript:alert(1)'),
        ))));
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringContainsString(' by OpenStax, ', $html);
    }

    public function testLNL04ALicenseAddressThatIsNotHttpIsShownAsText(): void
    {
        $html = HAXCMSLineage::notice(array($this->entry(array(
            'license' => array('id' => 'CC-BY-4.0', 'url' => 'data:text/html,x'),
        ))));
        $this->assertStringNotContainsString('data:', $html);
        $this->assertStringContainsString(', CC-BY-4.0, changed</li>', $html);
    }

    public function testLNL05AnEntryThatIsNotAnObjectDoesNotBreakTheNotice(): void
    {
        $html = HAXCMSLineage::notice(array(null, $this->entry()));
        $this->assertStringContainsString('<a href="https://openstax.org">OpenStax</a>', $html);
    }
}
