<?php
include_once 'HAXCMSSameAs.php';
/**
 * What a site tells search engines and agents about itself beyond its pages
 * (haxtheweb/issues#3550): its keywords, and the MCP servers it says agents
 * can use with it.
 *
 * Keywords (metadata.site.keywords) are the site's main subjects in the
 * owner's words: written as <meta name="keywords">, as the WebSite's
 * schema.org keywords and as the Organization's knowsAbout.
 *
 * MCP servers (metadata.site.mcp) are an opt in: a site lists the Streamable
 * HTTP endpoints of MCP servers it wants agents to find, and a plugin opts a
 * site in by adding its server to the list in its manifest hooks. Each listed
 * server gets a server card on the site's own address, an ard.json entry and
 * an llms.txt line. Nothing is listed unless the site's settings say so.
 *
 * Invariants: keywords are plain text (no markup characters or controls), at
 * most KEYWORD_MAX_LENGTH characters each, KEYWORDS_MAX_COUNT of them,
 * deduplicated without regard to case, in the order given. MCP servers are
 * absolute https URLs kept by HAXCMSSameAs's rules, at most
 * MCP_SERVERS_MAX_COUNT. Anything else is dropped, never an error.
 * Mirrors haxcms-nodejs src/lib/siteDiscovery.js, byte for byte.
 */
class HAXCMSSiteDiscovery
{
    const KEYWORDS_MAX_COUNT = 12;
    const KEYWORD_MAX_LENGTH = 64;
    const MCP_SERVERS_MAX_COUNT = 4;
    const SERVER_CARD_SCHEMA = 'https://static.modelcontextprotocol.io/schemas/v1/server-card.schema.json';
    // the end of the description serverCard writes: a card that has it was
    // written by HAXcms; any other card is the site's own
    const WRITTEN_CARD_MARK = '/\. Listed by the site; run by [a-z0-9.-]+\.$/';

    /**
     * @param mixed $input an array, or a comma or line separated string
     * @return string[]
     */
    public static function normalizeKeywords($input)
    {
        if (is_array($input)) {
            if (count($input) > 0 && array_keys($input) !== range(0, count($input) - 1)) {
                return array();
            }
            $candidates = $input;
        } elseif (is_string($input)) {
            $candidates = preg_split('/[,\r\n]+/', $input);
            if (!is_array($candidates)) {
                return array();
            }
        } else {
            return array();
        }
        $seen = array();
        $list = array();
        foreach ($candidates as $candidate) {
            if (count($list) >= self::KEYWORDS_MAX_COUNT) {
                break;
            }
            if (!is_string($candidate) || !mb_check_encoding($candidate, 'UTF-8')) {
                continue;
            }
            $value = preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f<>"`\\\\{}]/', '', $candidate);
            $value = preg_replace('/[\t\n\x0b\f\r ]+/', ' ', (string) $value);
            $value = trim((string) $value, ' ');
            if ($value === '' || mb_strlen($value, 'UTF-8') > self::KEYWORD_MAX_LENGTH) {
                continue;
            }
            $key = mb_strtolower($value, 'UTF-8');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $list[] = $value;
        }
        return $list;
    }

    /**
     * The MCP servers a site lists: absolute https URLs only.
     * @param mixed $input an array, or one URL per line
     * @return string[]
     */
    public static function normalizeMcpServers($input)
    {
        $list = array();
        foreach (HAXCMSSameAs::normalize($input) as $url) {
            if (strpos($url, 'https://') === 0) {
                $list[] = $url;
            }
        }
        return array_slice($list, 0, self::MCP_SERVERS_MAX_COUNT);
    }

    /** the site's keywords as they are stored (site.json) */
    public static function siteKeywords($manifest)
    {
        return self::normalizeKeywords(
            isset($manifest->metadata->site->keywords) ? $manifest->metadata->site->keywords : null
        );
    }

    /** the MCP servers the site lists, as they are stored (site.json) */
    public static function siteMcpServers($manifest)
    {
        return self::normalizeMcpServers(
            isset($manifest->metadata->site->mcp) ? $manifest->metadata->site->mcp : null
        );
    }

    /** where the server card for the listed server at $index lives on the site */
    public static function serverCardPath($index)
    {
        return $index === 0
            ? '.well-known/mcp/server-card.json'
            : '.well-known/mcp/server-card-' . ($index + 1) . '.json';
    }

    /** the host of a URL normalizeMcpServers kept */
    public static function serverHost($url)
    {
        $host = parse_url($url, PHP_URL_HOST);
        return is_string($host) ? strtolower($host) : '';
    }

    /**
     * A server card for a listed server: who runs it and how to reach it.
     * The name is the server's host, reversed, then "/mcp".
     */
    public static function serverCard($url, $siteTitle)
    {
        $host = self::serverHost($url);
        return array(
            '$schema' => self::SERVER_CARD_SCHEMA,
            'name' => implode('.', array_reverse(explode('.', $host))) . '/mcp',
            'title' => $host,
            'description' => 'An MCP server agents can use with ' . $siteTitle . '. Listed by the site; run by ' . $host . '.',
            'remotes' => array(
                array('type' => 'streamable-http', 'url' => $url),
            ),
        );
    }

    /** whether a decoded card (an array) is one serverCard wrote */
    public static function isWrittenCard($card)
    {
        return is_array($card) &&
            isset($card['$schema']) && $card['$schema'] === self::SERVER_CARD_SCHEMA &&
            isset($card['description']) && is_string($card['description']) &&
            preg_match(self::WRITTEN_CARD_MARK, $card['description']) === 1;
    }
}
