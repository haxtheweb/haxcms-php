<?php
/**
 * POST x/api/v1/plugins/insights.check (haxtheweb/issues#3575): core's side of the insights.check contract
 * (haxcms-plugins schema/core-contracts.yaml). A screen asks for results by name and never names a plugin.
 *
 * Rules:
 * - without fresh, plugins give back what they saved, so opening a screen sends nothing to another service;
 * - fresh needs the names it is for, and is limited per user and site;
 * - only a result a plugin's manifest says it provides is passed on;
 * - providers lists the installed plugins that could answer, so a screen can offer to turn one on or finish its
 *   settings. One the site is not offered, or that cannot run here, is not listed.
 * Mirrors haxcms-nodejs src/lib/plugins/insightsCheck.js.
 */
include_once dirname(__DIR__) . '/LinkChecker.php';

class HAXCMSInsightsCheck
{
    public const CONTRACT = 'insights.check';
    private const RESULT_NAME = '/^[a-z][a-z0-9-]*(?:\.[a-z0-9-]+)+$/D';
    private const MAX_NAMES = 20;
    private const MAX_PAGES = 500;
    private const MAX_URL_LENGTH = 2000;
    // new checks per user and site: each one makes another service do real work
    public const RATE_MAX = 20;
    public const RATE_WINDOW_MS = 900000;

    /** The contract input a request body asks for, or array('error' => message). */
    public static function inputFrom($body)
    {
        $b = is_array($body) ? $body : [];
        $input = [];
        if (array_key_exists('provides', $b)) {
            $names = $b['provides'];
            if (!is_array($names) || !array_is_list($names) || !$names || count($names) > self::MAX_NAMES) {
                return ['error' => 'invalid provides value'];
            }
            foreach ($names as $n) {
                if (!is_string($n) || !preg_match(self::RESULT_NAME, $n)) {
                    return ['error' => 'invalid provides value'];
                }
            }
            $input['provides'] = array_values(array_unique($names));
        }
        if (array_key_exists('pages', $b)) {
            $pages = $b['pages'];
            if (!is_array($pages) || !array_is_list($pages) || count($pages) > self::MAX_PAGES) {
                return ['error' => 'invalid pages value'];
            }
            foreach ($pages as $p) {
                if (!is_string($p) || $p === '' || strlen($p) > 200) {
                    return ['error' => 'invalid pages value'];
                }
            }
            $input['pages'] = $pages;
        }
        if (array_key_exists('url', $b) && $b['url'] !== '') {
            // an address to show another service: http(s), and never with a user name or password in it
            $url = $b['url'];
            if (!is_string($url) || strlen($url) > self::MAX_URL_LENGTH || !preg_match('~^https?://[^\s/?#@\\\\]+(?:[/?#][^\s\\\\]*)?$~iD', $url)) {
                return ['error' => 'invalid url value'];
            }
            $input['url'] = $url;
        }
        if (($b['fresh'] ?? null) === true) {
            if (empty($input['provides'])) {
                return ['error' => 'provides is required'];
            }
            $input['fresh'] = true;
        }
        return ['input' => $input];
    }

    /** What a screen can say about a plugin that could answer: on, needs-settings, inactive, off, or null to leave it out. */
    private static function stateOf(array $entry)
    {
        $status = $entry['status'] ?? null;
        if ($status === 'active') {
            return 'on';
        }
        if ($status === 'inactive') {
            foreach ((array) ($entry['unmet'] ?? []) as $u) {
                if (is_array($u) && strpos((string) ($u['key'] ?? ''), 'settings.') === 0) {
                    return 'needs-settings';
                }
            }
            return 'inactive';
        }
        return $status !== 'refused' && ($entry['offered'] ?? null) === true && ($entry['blocked'] ?? null) !== true && empty($entry['unfit']) ? 'off' : null;
    }

    /**
     * @param object|null $h  the site's plugin engine for this request (null with no plugins)
     * @param array $entries  the registry as this site sees it
     * @param mixed $body     provides?, pages?, url?, fresh?
     * @param array $opts     rateKey, cache?, nowMs?
     * @return array{status: int, data: array}
     */
    public static function run($h, array $entries, $body, array $opts = [])
    {
        $asked = self::inputFrom($body);
        if (isset($asked['error'])) {
            return ['status' => 400, 'data' => ['message' => $asked['error']]];
        }
        $input = $asked['input'];
        $providers = [];
        $names = [];
        foreach ($h ? $entries : [] as $entry) {
            $p = $h->get($entry['id']);
            $impl = $p && is_array($p->manifest) ? HAXCMSPluginEngine::implEntry($p->manifest, self::CONTRACT) : null;
            $provides = is_array($impl) ? (array) ($impl['provides'] ?? []) : [];
            if (isset($input['provides'])) {
                $provides = array_values(array_intersect($provides, $input['provides']));
            }
            $state = $provides ? self::stateOf($entry) : null;
            if (!$state) {
                continue;
            }
            $providers[] = [
                'plugin' => $entry['id'],
                'title' => $entry['title'],
                'provides' => $provides,
                'state' => $state,
                'settingsEditable' => ($entry['settingsEditable'] ?? null) === true,
            ];
            if ($state === 'on') {
                $names[$entry['id']] = $provides;
            }
        }
        if (!empty($input['fresh']) && $names) {
            $budget = LinkChecker::changeBudget(
                $opts['cache'] ?? null,
                self::CONTRACT . '::' . ($opts['rateKey'] ?? ''),
                count($input['provides']),
                $opts['nowMs'] ?? (int) round(microtime(true) * 1000),
                (object) ['enabled' => true, 'windowMs' => self::RATE_WINDOW_MS, 'max' => self::RATE_MAX]
            );
            if (empty($budget['allowed'])) {
                $retry = (int) $budget['retryAfterSeconds'];
                return ['status' => 429, 'data' => [
                    'message' => 'Too many requests',
                    'retryAfterSeconds' => $retry,
                ]];
            }
        }
        $results = [];
        foreach ($names ? $h->callContract(self::CONTRACT, 'check', $input) : [] as $answer) {
            $given = is_array($answer['result'] ?? null) ? ($answer['result']['results'] ?? null) : null;
            if (!is_array($given)) {
                continue;
            }
            foreach ($names[$answer['plugin']] ?? [] as $name) {
                // the first plugin to answer a name wins, in cascade order
                if (isset($given[$name]) && is_array($given[$name]) && !isset($results[$name])) {
                    $results[$name] = ['plugin' => $answer['plugin']] + $given[$name];
                }
            }
        }
        return ['status' => 200, 'data' => ['results' => (object) $results, 'providers' => $providers]];
    }
}
