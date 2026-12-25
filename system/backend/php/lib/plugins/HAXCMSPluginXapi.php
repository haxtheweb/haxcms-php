<?php
/**
 * What a plugin's block says it tracks (`xapi` on registries/elements/*.yaml, haxcms-plugins spec/07 Element roles), in
 * the shape the front end reads its own blocks' vocabulary in. An entry that breaks a rule is left out, so a plugin
 * loaded without the validator adds nothing a page would have to doubt. The same rules and the same output as the
 * reference engine's harness/xapi-vocabulary.mjs, which haxcms-nodejs runs.
 */
class HAXCMSPluginXapi
{
    /** The verbs HAX sends (user-action/lib/xapi.js XAPI_VERBS). */
    const VERBS = ['answered', 'attempted', 'completed', 'experienced', 'progressed', 'interacted'];

    private static function text($v)
    {
        return is_string($v) && trim($v) !== '';
    }

    private static function texts($v)
    {
        return is_array($v) && array_values($v) === $v && count(array_filter($v, [self::class, 'text'])) === count($v);
    }

    /** The vocabulary entry of one element registry entry, or null when it declares none that can be used. */
    public static function entry(array $element)
    {
        $x = $element['xapi'] ?? null;
        $tag = $element['tag'] ?? null;
        if (!is_array($x) || ($element['role'] ?? '') !== 'block' || !is_string($tag) || !preg_match('/^[a-z][a-z0-9]*(-[a-z0-9]+)+$/D', $tag)) {
            return null;
        }
        $counts = ($x['countsTowardCompletion'] ?? false) === true;
        if (($x['tracks'] ?? null) === false) {
            // sends nothing on purpose: a reason, and no statement fields
            if (!self::text($x['reason'] ?? null) || !empty($x['verbs']) || !empty($x['countsTowardCompletion'])) {
                return null;
            }
            return ['tag' => $tag, 'tracks' => false, 'reason' => trim($x['reason']), 'readingCheckpoint' => ($x['readingCheckpoint'] ?? false) === true];
        }
        $verbs = $x['verbs'] ?? null;
        if (!self::texts($verbs) || !count($verbs) || count(array_diff($verbs, self::VERBS)) || !self::text($x['objectType'] ?? null)) {
            return null;
        }
        // counting toward a page being done means saying when it is done
        if ($counts && !self::text($x['done'] ?? null)) {
            return null;
        }
        $out = ['tag' => $tag, 'event' => 'user-engagement', 'verbs' => $verbs, 'objectType' => $x['objectType']];
        if (self::text($x['interactionType'] ?? null)) {
            $out['interactionType'] = $x['interactionType'];
        }
        if (self::texts($x['definition'] ?? null)) {
            $out['definition'] = $x['definition'];
        }
        if (self::text($x['response'] ?? null)) {
            $out['response'] = $x['response'];
        }
        $out['result'] = self::texts($x['result'] ?? null) ? $x['result'] : [];
        if (self::texts($x['context'] ?? null)) {
            $out['context'] = $x['context'];
        }
        $out['countsTowardCompletion'] = $counts;
        if (self::text($x['done'] ?? null)) {
            $out['done'] = $x['done'];
        }
        return $out;
    }
}
