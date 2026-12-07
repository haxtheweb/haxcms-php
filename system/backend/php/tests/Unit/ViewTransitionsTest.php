<?php
use PHPUnit\Framework\TestCase;

/**
 * haxtheweb/issues#3468: cross-document view transitions between HAX
 * documents. One snippet (lib/viewTransitions.html, byte-identical with
 * haxcms-nodejs src/lib/viewTransitions.html) goes into every site shell
 * through getSiteMetadata; the dashboard shell (index.html at the root) and
 * the single-site config.php carry the same bytes. haxcms-nodejs
 * test/unit/view-transitions.test.cjs checks its copies the same way.
 */
class ViewTransitionsTest extends TestCase
{
    private function repoFile(string $rel): string
    {
        return (string) file_get_contents(dirname(__DIR__, 5) . '/' . $rel);
    }

    public function testMarkupIsTheSnippetFileWithoutItsTrailingNewline(): void
    {
        $this->assertSame(
            rtrim($this->repoFile('system/backend/php/lib/viewTransitions.html'), "\n"),
            HAXCMSSite::viewTransitionsMarkup()
        );
    }

    public function testOptsInOnlyWithoutReducedMotionWithAClassicInlineScript(): void
    {
        $markup = HAXCMSSite::viewTransitionsMarkup();
        $this->assertMatchesRegularExpression(
            '/@media \(prefers-reduced-motion: no-preference\) \{\s*@view-transition \{ navigation: auto; \}/',
            $markup
        );
        $this->assertStringContainsString('<script id="haxcms-view-transitions-script">', $markup);
        $this->assertStringNotContainsString('type="module"', $markup);
    }

    public function testTheDashboardShellCarriesTheSameBytes(): void
    {
        $shell = $this->repoFile('index.html');
        $markup = HAXCMSSite::viewTransitionsMarkup();
        $this->assertSame(1, substr_count($shell, $markup));
        $this->assertLessThan(strpos($shell, '</head>'), strpos($shell, $markup));
    }

    public function testTheSingleSiteConfigCarriesTheSameBytes(): void
    {
        $config = $this->repoFile('system/boilerplate/site/config.php');
        $this->assertSame(
            1,
            preg_match("/<<<'HAXCMS_VIEW_TRANSITIONS'\n([\s\S]*?)\nHAXCMS_VIEW_TRANSITIONS;/", $config, $m)
        );
        $this->assertSame(HAXCMSSite::viewTransitionsMarkup(), $m[1]);
        $this->assertStringContainsString("' . self::viewTransitionsMarkup() . '", $config);
    }
}
