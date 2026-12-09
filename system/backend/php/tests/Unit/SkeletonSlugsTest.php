<?php
use PHPUnit\Framework\TestCase;

/**
 * Every Kit (core skeleton) ships starter pages whose slugs follow the
 * canonical slug rule: a child's slug is its parent's slug, then its own
 * segment. A Kit that did not (online-course shipped lesson-1-introduction
 * under lesson-1) had its addresses rewritten by the first outline save on
 * every new site (haxtheweb/issues#3466).
 *
 * Parity: haxcms-nodejs carries the same check in skeleton-slugs.test.cjs.
 */
class SkeletonSlugsTest extends TestCase
{
    public static function skeletonFiles(): array
    {
        $dir = dirname(__DIR__, 5) . '/system/coreConfig/skeletons';
        $files = array();
        foreach (glob($dir . '/*.json') as $file) {
            $files[basename($file)] = array($file);
        }
        return $files;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('skeletonFiles')]
    public function testChildSlugsFollowTheCanonicalSlugRule(string $file): void
    {
        $skeleton = json_decode(file_get_contents($file));
        $items = isset($skeleton->build->items) && is_array($skeleton->build->items)
            ? $skeleton->build->items
            : array();
        $this->assertIsArray($items, basename($file) . ' has a build.items list');
        $byId = array();
        foreach ($items as $item) {
            $byId[$item->id] = $item;
        }
        foreach ($items as $item) {
            if (empty($item->parent) || !isset($item->slug) || !is_string($item->slug)) {
                continue;
            }
            $this->assertArrayHasKey($item->parent, $byId, $item->id . ': parent is in the Kit');
            $segments = explode('/', $item->slug);
            array_pop($segments);
            $this->assertSame(
                $byId[$item->parent]->slug,
                implode('/', $segments),
                $item->id . ': slug "' . $item->slug . '" starts with its parent\'s slug'
            );
        }
    }
}
