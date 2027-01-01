<?php
include_once dirname(__FILE__) . '/../SingleSite.php';
/**
 * Plugin front-end delivery (haxcms-plugins spec/07 8.3): what enabled plugins add to the editor and pages, merged
 * into payloads core already serves. The engine's frontEnd() computes the lists; this supplies the site's absolute
 * base URL and merges them. Every plugin file is an absolute same-origin URL, because the editor and
 * dynamic-import-registry otherwise resolve a path against the CDN base path. Parity: haxcms-nodejs
 * src/lib/plugins/pluginFrontEnd.js.
 */
include_once __DIR__ . '/HAXCMSPluginSystem.php';

class HAXCMSPluginFrontEnd
{
    const EMPTY_LISTS = ['autoloader' => [], 'registry' => [], 'apps' => [], 'stax' => [], 'merlin' => [], 'admin' => [], 'webmcp' => [], 'xapi' => []];

    /** The absolute base URL of a site (https://host/sites/demo/), or of the HAXcms root when $siteName is empty. */
    public static function baseUrl($haxcms, $siteName = '')
    {
        if (!is_object($haxcms) || empty($haxcms->domain)) {
            throw new RuntimeException('HAXcms has no domain to build plugin URLs from');
        }
        $protocol = rtrim((string) ($haxcms->protocol ?: 'https'), ':');
        $base = '/' . trim((string) ($haxcms->basePath ?: '/'), '/') . '/';
        $base = $base === '//' ? '/' : $base;
        $name = trim((string) $siteName);
        if ($name !== '' && !\SingleSite::is($haxcms, $name)) {
            $base .= $haxcms->sitesDirectory . '/' . rawurlencode($name) . '/';
        }
        return $protocol . '://' . $haxcms->domain . $base;
    }

    /**
     * What the plugins enabled for a site (or, with no site, the system) add to the front end; the empty lists when
     * the platform is off or nothing is enabled. Never throws: a failure here must not break the editor.
     */
    public static function frontEndFor($haxcms, $site, array $opts = [])
    {
        if (!is_object($haxcms)) {
            return self::EMPTY_LISTS;
        }
        try {
            // every served page asks (the shell's plugin registry tag): with no plugin on, no engine is built
            if (!HAXCMSPluginSystem::enabled() || !HAXCMSPluginSystem::anyOn($site)) {
                return self::EMPTY_LISTS;
            }
            $h = $site ? HAXCMSPluginSystem::host($site, ['user' => null]) : HAXCMSPluginSystem::systemHost(['user' => null]);
            if (!$h || !method_exists($h, 'frontEnd')) {
                return self::EMPTY_LISTS;
            }
            $name = $site && isset($site->manifest->metadata->site->name) ? (string) $site->manifest->metadata->site->name : '';
            return $h->frontEnd(self::baseUrl($haxcms, $name), $opts);
        } catch (\Throwable $e) {
            error_log('plugin front end: ' . $e->getMessage());
            return self::EMPTY_LISTS;
        }
    }

    /**
     * The tools an agent in anyone's tab may use (spec/07 7.3): tier 0 of what frontEndFor gives. A private site
     * offers none, as core registers none there.
     */
    public static function publicTools(array $fe, $site)
    {
        if (!$site || !empty($site->manifest->metadata->site->settings->private)) {
            return [];
        }
        return array_values(array_filter($fe['webmcp'] ?? [], function ($tool) {
            return $tool['tier'] === 0;
        }));
    }

    /**
     * Core's appstore payload with the plugins' blocks, apps and stax added after core's own. Plugin blocks go
     * through the same enabledBlocks filter as core's ($enabled: tag => true, or null when there is no filter).
     * Core's autoloader keeps its shape (a list of tags) unless a plugin adds a block.
     */
    public static function mergeAppStore(array $payload, array $fe, $enabled = null)
    {
        $blocks = [];
        foreach ($fe['autoloader'] ?? [] as $tag => $entry) {
            if ($enabled === null || isset($enabled[$tag])) {
                $blocks[$tag] = $entry;
            }
        }
        $payload['apps'] = array_merge(array_values((array) ($payload['apps'] ?? [])), $fe['apps'] ?? []);
        $payload['stax'] = array_merge(array_values((array) ($payload['stax'] ?? [])), $fe['stax'] ?? []);
        if (count($blocks)) {
            // HAX reads both shapes: an object's numeric keys are tags, like the list's entries
            $payload['autoloader'] = (object) (((array) ($payload['autoloader'] ?? [])) + $blocks);
        }
        return $payload;
    }
}
