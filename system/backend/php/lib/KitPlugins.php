<?php
/**
 * The plugins a Kit turns on for a site made from it (haxtheweb/issues#3521).
 * A skeleton names them in site.plugins (json-outline-schema
 * skeleton.schema.json); the Workbench offers them as checkboxes that start
 * checked and sends the ids the person kept in build.plugins. Mirrors
 * haxcms-nodejs src/lib/kitPlugins.js.
 *
 * Invariants:
 * - for a Kit, only the one the backend resolved names plugins, never the request:
 *   build.plugins can only narrow the Kit's own list, an id the Kit doesn't
 *   name is skipped (not-in-kit);
 * - with no build.plugins every plugin the Kit names is asked for, as the
 *   skeleton spec says (a starting point decided by the skeleton);
 * - each one goes through the same enable as POST /x/api/v1/plugins/<id>/enable
 *   for that site (install hooks, requirements, blocked, enable choices at
 *   their defaults), so nothing here can turn on what the site API couldn't;
 * - dependencies the Kit also names are turned on first; one the Kit
 *   doesn't name is never turned on for it, the plugin is skipped with the
 *   engine's refusal and its missing dependencies;
 * - an imported site (haxtheweb/issues#3521) carries the ids it had on in its
 *   own _config; the import answers them and the person is asked. Only the ids
 *   build.plugins then names are turned on: with none sent, none is, so
 *   importing alone never turns a plugin on (haxcms-plugins spec/03);
 * - nothing here fails site creation: what can't be turned on is reported
 *   and the site is still made.
 */
include_once dirname(__FILE__) . '/plugins/HAXCMSPluginSystem.php';

class KitPlugins
{
    const ID = '/^[a-z][a-z0-9]*(-[a-z0-9]+)*$/';
    const MAX_PLUGINS = 50;

    /** The plugin ids a skeleton names in site.plugins, in order, each once. */
    public static function declaredPlugins($skeleton)
    {
        $skeleton = json_decode(json_encode($skeleton), true);
        $list = (is_array($skeleton) && isset($skeleton['site']) && is_array($skeleton['site'])
            && isset($skeleton['site']['plugins']) && is_array($skeleton['site']['plugins'])
            && array_is_list($skeleton['site']['plugins']))
            ? $skeleton['site']['plugins'] : array();
        $out = array();
        foreach ($list as $id) {
            if (is_string($id) && preg_match(self::ID, $id) && !in_array($id, $out, true)) {
                $out[] = $id;
            }
            if (count($out) >= self::MAX_PLUGINS) {
                break;
            }
        }
        return $out;
    }

    /**
     * Whether a createSite request's build.plugins has an acceptable shape:
     * absent, or a list of strings. Anything else is a 400 before anything is
     * made, the same as any other malformed build field.
     */
    public static function validRequest($value)
    {
        if ($value === null) {
            return true;
        }
        if (!is_array($value) || !array_is_list($value) || count($value) > self::MAX_PLUGINS) {
            return false;
        }
        foreach ($value as $id) {
            if (!is_string($id)) {
                return false;
            }
        }
        return true;
    }

    /** Which ids to turn on and which are skipped before any engine call. */
    public static function plan(array $declared, $requested)
    {
        $skipped = array();
        if ($requested === null) {
            return array('wanted' => $declared, 'skipped' => $skipped);
        }
        $wanted = array();
        foreach ($requested as $id) {
            if (!preg_match(self::ID, $id)) {
                $skipped[] = array('id' => mb_substr((string) $id, 0, 64), 'reason' => 'invalid-id');
            } elseif (!in_array($id, $declared, true)) {
                $skipped[] = array('id' => $id, 'reason' => 'not-in-kit');
            } elseif (!in_array($id, $wanted, true)) {
                $wanted[] = $id;
            }
        }
        return array('wanted' => $wanted, 'skipped' => $skipped);
    }

    /**
     * Order ids so each comes after the wanted ids it depends on; anything left
     * in a cycle keeps its place at the end (the engine refuses it on its own).
     */
    public static function dependencyOrder(array $ids, array $dependenciesOf)
    {
        $out = array();
        $pending = $ids;
        $moved = true;
        while (count($pending) > 0 && $moved) {
            $moved = false;
            foreach ($pending as $i => $id) {
                $deps = array_values(array_filter(
                    $dependenciesOf[$id] ?? array(),
                    function ($d) use ($ids, $id) {
                        return in_array($d, $ids, true) && $d !== $id;
                    }
                ));
                $ready = true;
                foreach ($deps as $d) {
                    if (!in_array($d, $out, true)) {
                        $ready = false;
                        break;
                    }
                }
                if ($ready) {
                    $out[] = $id;
                    unset($pending[$i]);
                    $pending = array_values($pending);
                    $moved = true;
                    break;
                }
            }
        }
        return array_merge($out, $pending);
    }

    /**
     * The plugins an imported site had on, from its own
     * _config/plugins/enabled.json, to offer to the person importing it, or
     * null when it names none.
     */
    public static function importedPlugins($site)
    {
        $list = HAXCMSSitePluginList::read($site);
        return count($list['ids']) > 0 ? array_slice($list['ids'], 0, self::MAX_PLUGINS) : null;
    }

    /**
     * Turn on, for a site just made from an import, the plugins the person
     * kept. The same enable, order and answer as a Kit's; the request names
     * them, because the site is the person's own and they could turn each on
     * through its API. Null when none were asked for.
     */
    public static function enableImportPlugins($site, $requested, array $opts = array())
    {
        if (!is_array($requested) || count($requested) === 0) {
            return null;
        }
        return self::enableKitPlugins($site, array('site' => array('plugins' => $requested)), $requested, $opts);
    }

    /**
     * Turn on the plugins a Kit asks for on the site just made from it.
     * Returns null when the Kit names no plugins and none were asked for,
     * otherwise array('enabled' => [...], 'skipped' => [...]).
     */
    public static function enableKitPlugins($site, $skeleton, $requested, array $opts = array())
    {
        $declared = self::declaredPlugins($skeleton);
        if (count($declared) === 0 && (!is_array($requested) || count($requested) === 0)) {
            return null;
        }
        $plan = self::plan($declared, $requested);
        $wanted = $plan['wanted'];
        $skipped = $plan['skipped'];
        $enabled = array();
        if (count($wanted) === 0) {
            return array('enabled' => $enabled, 'skipped' => $skipped);
        }
        if (!HAXCMSPluginSystem::enabled()) {
            foreach ($wanted as $id) {
                $skipped[] = array('id' => $id, 'reason' => 'plugins-unavailable');
            }
            return array('enabled' => $enabled, 'skipped' => $skipped);
        }
        try {
            $entries = HAXCMSPluginSystem::registry($site, $opts);
        } catch (\Throwable $e) {
            $entries = array();
        }
        $byId = array();
        foreach (is_array($entries) ? $entries : array() as $e) {
            if (is_array($e) && isset($e['id']) && is_string($e['id'])) {
                $byId[$e['id']] = $e;
            }
        }
        $dependenciesOf = array();
        foreach ($wanted as $id) {
            $dependenciesOf[$id] = (isset($byId[$id]['dependencies']) && is_array($byId[$id]['dependencies']))
                ? $byId[$id]['dependencies'] : array();
        }
        foreach (self::dependencyOrder($wanted, $dependenciesOf) as $id) {
            if (!isset($byId[$id])) {
                $skipped[] = array('id' => $id, 'reason' => 'not-installed');
                continue;
            }
            if (($byId[$id]['blocked'] ?? false) === true) {
                $skipped[] = array('id' => $id, 'reason' => 'blocked');
                continue;
            }
            try {
                $r = HAXCMSPluginSystem::enable($site, $id, $opts);
            } catch (\Throwable $e) {
                $r = array('status' => 500, 'body' => array('error' => 'server error'));
            }
            if (is_array($r) && ($r['status'] ?? 0) === 200) {
                $enabled[] = $id;
                continue;
            }
            $body = (is_array($r) && isset($r['body']) && is_array($r['body'])) ? $r['body'] : array();
            $skip = array('id' => $id, 'reason' => 'refused');
            if (isset($body['error']) && is_string($body['error']) && $body['error'] !== '') {
                $skip['message'] = mb_substr($body['error'], 0, 300);
            }
            if (isset($body['dependencies']) && is_array($body['dependencies'])) {
                $skip['dependencies'] = array_values(array_filter($body['dependencies'], 'is_string'));
            }
            $skipped[] = $skip;
        }
        return array('enabled' => $enabled, 'skipped' => $skipped);
    }
}
