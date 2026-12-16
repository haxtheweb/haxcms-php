<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every core Kit (system/coreConfig/skeletons) makes a new site that passes
 * the page check's accessibility rules before anyone edits it
 * (haxtheweb/issues#3508): headings never skip a level under the page title
 * (the page's H1), every image has alt text, and the theme colour reads
 * against white at 4.5:1 or better. Same checks as haxcms-nodejs
 * test/unit/core-kits-a11y.test.cjs, on the same Kit files.
 */
final class CoreKitsAccessibilityTest extends TestCase
{
    private static function skeletonDir(): string
    {
        return dirname(__DIR__, 4) . '/coreConfig/skeletons';
    }

    public static function kitProvider(): array
    {
        $cases = array();
        foreach (glob(self::skeletonDir() . '/*.json') as $file) {
            $cases[basename($file)] = array($file);
        }
        return $cases;
    }

    public function testEveryCoreKitIsChecked(): void
    {
        $this->assertGreaterThanOrEqual(10, count(self::kitProvider()));
    }

    #[DataProvider('kitProvider')]
    public function testHeadingsNeverSkipALevel(string $file): void
    {
        $problems = array();
        foreach (self::pages($file) as $page) {
            preg_match_all('/<h([1-6])\b/i', (string)($page['content'] ?? ''), $m);
            $previous = 1;
            foreach ($m[1] as $level) {
                $level = (int)$level;
                if ($level > $previous + 1) {
                    $problems[] = ($page['title'] ?? '?') . ": h{$level} after h{$previous}";
                }
                $previous = $level;
            }
        }
        $this->assertSame(array(), $problems);
    }

    #[DataProvider('kitProvider')]
    public function testEveryImageHasAltText(string $file): void
    {
        $problems = array();
        foreach (self::pages($file) as $page) {
            preg_match_all('/<(?:img|media-image|simple-img)\b[^>]*>/i', (string)($page['content'] ?? ''), $m);
            foreach ($m[0] as $tag) {
                if (!preg_match('/\salt\s*=/i', $tag)) {
                    $problems[] = ($page['title'] ?? '?') . ': ' . substr($tag, 0, 60);
                }
            }
        }
        $this->assertSame(array(), $problems);
    }

    #[DataProvider('kitProvider')]
    public function testThemeColourReadsAgainstWhite(string $file): void
    {
        preg_match_all('/"hexCode":\s*"(#[0-9a-fA-F]{3}|#[0-9a-fA-F]{6})"/', (string)file_get_contents($file), $m);
        // a Kit without a theme colour of its own uses the site default
        $this->addToAssertionCount(1);
        foreach (array_unique($m[1]) as $hex) {
            $ratio = self::contrastWithWhite($hex);
            $this->assertGreaterThanOrEqual(4.5, $ratio, "$hex is " . round($ratio, 2) . ':1 with white');
        }
    }

    private static function pages(string $file): array
    {
        $kit = json_decode((string)file_get_contents($file), true);
        return isset($kit['build']['items']) && is_array($kit['build']['items']) ? $kit['build']['items'] : array();
    }

    private static function contrastWithWhite(string $hex): float
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        $channel = function (string $pair): float {
            $c = hexdec($pair) / 255;
            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        };
        $l = 0.2126 * $channel(substr($hex, 0, 2)) + 0.7152 * $channel(substr($hex, 2, 2)) + 0.0722 * $channel(substr($hex, 4, 2));
        return 1.05 / ($l + 0.05);
    }
}
