<?php
/**
 * WebMCP tools a plugin declares (registries/webmcp/*.yaml, haxcms-plugins spec/07 7.3): what one declaration and the
 * operation it names become for the page, and everything that keeps a declaration from being used. A tool with any
 * problem is left out, so a plugin loaded without the validator adds nothing it could not declare. The same rules and
 * the same output as the reference engine's harness/webmcp-tools.mjs, which haxcms-nodejs runs.
 */
class HAXCMSPluginWebMCP
{
    /** Tools core registers itself (haxcms-elements HAXCMSWebMCP.js). */
    const CORE_TOOLS = ['search_site', 'get_page', 'get_site_outline', 'go_to_page', 'get_remix_options', 'remix_site'];

    /** The operation a tool calls, from the plugin's openapi document, or null. */
    public static function findOperation($api, $operationId)
    {
        foreach ((is_array($api) ? ($api['paths'] ?? []) : []) as $path => $verbs) {
            foreach ((array) $verbs as $verb => $op) {
                if (is_array($op) && is_string($operationId) && ($op['operationId'] ?? null) === $operationId) {
                    return [
                        'path' => $path,
                        'verb' => strtolower($verb),
                        'op' => $op,
                        'scope' => $op['x-hax-scope'] ?? ($api['x-hax-scope'] ?? 'site'),
                        'public' => ($op['x-hax-public'] ?? false) === true,
                        'security' => $op['security'] ?? ($api['security'] ?? []),
                    ];
                }
            }
        }
        return null;
    }

    /** Whether a value holds a $ref anywhere: inputs are written out, so every backend reads them the same way. */
    private static function hasRef($v)
    {
        if (!is_array($v)) {
            return false;
        }
        if (array_key_exists('$ref', $v)) {
            return true;
        }
        foreach ($v as $one) {
            if (self::hasRef($one)) {
                return true;
            }
        }
        return false;
    }

    /** The tool's inputs from the operation: inputs (path, query, body), inputSchema, and whether they can be used. */
    public static function inputs(array $found)
    {
        $inputs = ['path' => [], 'query' => [], 'body' => []];
        $properties = [];
        $required = [];
        $ok = true;
        $add = function ($where, $name, $schema, $needed) use (&$inputs, &$properties, &$required, &$ok) {
            if (isset($properties[$name])) {
                $ok = false;
                return;
            }
            $inputs[$where][] = (string) $name;
            $properties[$name] = $schema ?: new stdClass();
            if ($needed) {
                $required[] = (string) $name;
            }
        };
        foreach ($found['op']['parameters'] ?? [] as $p) {
            if (!is_array($p) || self::hasRef($p)) {
                $ok = false;
                continue;
            }
            $in = $p['in'] ?? '';
            if ($in !== 'path' && $in !== 'query') {
                continue;
            }
            $schema = $p['schema'] ?? ['type' => 'string'];
            if (!empty($p['description'])) {
                $schema['description'] = $p['description'];
            }
            $add($in, $p['name'] ?? '', $schema, $in === 'path' || ($p['required'] ?? false) === true);
        }
        $body = $found['op']['requestBody'] ?? null;
        if ($body) {
            $schema = is_array($body) ? ($body['content']['application/json']['schema'] ?? null) : null;
            if (self::hasRef($body) || !is_array($schema) || ($schema['type'] ?? '') !== 'object') {
                $ok = false;
            } else {
                foreach ($schema['properties'] ?? [] as $name => $s) {
                    $add('body', $name, $s, in_array($name, $schema['required'] ?? [], true));
                }
            }
        }
        $inputSchema = ['type' => 'object', 'properties' => count($properties) ? $properties : new stdClass()];
        if (count($required)) {
            $inputSchema['required'] = $required;
        }
        return ['inputs' => $inputs, 'inputSchema' => $inputSchema, 'ok' => $ok];
    }

    /** Whether a declaration can be a tool (webmcpProblems in the reference engine finds nothing). */
    public static function allowed($id, $d, $found)
    {
        if (!is_array($d) || !is_array($found)) {
            return false;
        }
        $name = $d['name'] ?? '';
        $prefix = str_replace('-', '_', (string) $id) . '_';
        if (!is_string($name) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $name) || strpos($name, $prefix) !== 0 || $name === $prefix || in_array($name, self::CORE_TOOLS, true)) {
            return false;
        }
        $tier = $d['tier'] ?? null;
        if (!in_array($tier, [0, 1, 2], true) || $found['scope'] !== 'site') {
            return false;
        }
        $security = is_array($found['security']) ? $found['security'] : [];
        $real = array_filter($security, function ($req) {
            return is_array($req) && count($req) > 0;
        });
        $optional = count($real) > 0 && count($real) < count($security);
        $takes = function (array $schemes) use ($real) {
            foreach ($real as $req) {
                if (!array_diff($schemes, array_keys($req))) {
                    return true;
                }
            }
            return false;
        };
        $hint = is_array($d['annotations'] ?? null) ? $d['annotations'] : [];
        $destructive = $d['destructive'] ?? false;
        if ($tier === 2) {
            return $takes(['bearerAuth', 'siteTokenHeader'])
                && $found['verb'] !== 'get'
                && empty($hint['readOnlyHint'])
                && !($found['verb'] === 'delete' && $destructive !== true);
        }
        return ($tier === 0 ? ($found['public'] || $optional) : $takes(['bearerAuth']))
            && $found['verb'] === 'get'
            && ($hint['readOnlyHint'] ?? null) === true
            && is_bool($hint['untrustedContentHint'] ?? null)
            && !$destructive;
    }

    /** What the page registers for one declaration, or null when it breaks a rule. */
    public static function tool($id, $d, $api)
    {
        $found = is_array($d) ? self::findOperation($api, $d['operation'] ?? null) : null;
        if (!self::allowed($id, $d, $found)) {
            return null;
        }
        $in = self::inputs($found);
        if (!$in['ok']) {
            return null;
        }
        $hint = is_array($d['annotations'] ?? null) ? $d['annotations'] : [];
        return [
            'plugin' => $id,
            'name' => $d['name'],
            'title' => (string) ($d['title'] ?? ''),
            'description' => (string) ($d['description'] ?? ''),
            'tier' => $d['tier'],
            'destructive' => ($d['destructive'] ?? false) === true,
            'method' => strtoupper($found['verb']),
            'url' => "x/api/v1/plugins/$id{$found['path']}",
            'inputs' => $in['inputs'],
            'inputSchema' => $in['inputSchema'],
            'annotations' => [
                'readOnlyHint' => ($hint['readOnlyHint'] ?? false) === true,
                'untrustedContentHint' => ($hint['untrustedContentHint'] ?? false) === true,
            ],
        ];
    }
}
