<?php
include_once dirname(__FILE__) . '/FileContentScanner.php';
/**
 * Rewrite references to site files that were renamed (haxtheweb/issues#3542
 * A3) or moved (#3525). Renaming files/a.png to files/b.png moves the file;
 * every page that names it must name the new file, or its image 404s. Same
 * rules as haxcms-nodejs src/lib/fileReferenceRewrite.js.
 *
 * Every function takes the files as ($fromPath, $toPath), or as one array of
 * from => to for several at once.
 *
 * What counts as a reference: an attribute value (any attribute: src, href,
 * source, poster, image, srcset and other candidate lists) whose address, or
 * one of whose comma-separated candidates, resolves to the old path by the
 * same rule FileContentScanner::normalizeFileReference uses to find a page's
 * files (a leading "./", "/" or site folder prefix, a query string and a
 * fragment are all allowed, and the address may be percent-encoded). Plain
 * text that merely mentions the path is not a reference and is left alone.
 *
 * Invariants:
 * - for a rename only the last path segment of a matching address changes,
 *   and for a move the part from files/ on; its prefix, query string and
 *   fragment stay as written, so a reference keeps working from wherever it
 *   was written;
 * - the new name is percent-encoded per segment, so it can never end an
 *   attribute value or add markup;
 * - metadata walks only objects and arrays, skips the keys __proto__,
 *   constructor and prototype (kept the same as haxcms-nodejs), and stops at
 *   MAX_DEPTH.
 */
class FileReferenceRewrite
{
    const MAX_DEPTH = 12;
    const ATTRIBUTE = '/(\s[A-Za-z_:][-A-Za-z0-9_:.]*\s*=\s*)(?:"([^"]*)"|\'([^\']*)\')/';

    private static function unsafeKey($key)
    {
        return in_array((string) $key, array('__proto__', 'constructor', 'prototype'), true);
    }

    /**
     * decodeURIComponent: %XX sequences only, "+" stays a plus; a value
     * that is not valid UTF-8 once decoded is kept as written
     */
    private static function decodeSafely($value)
    {
        $decoded = rawurldecode($value);
        return mb_check_encoding($decoded, 'UTF-8') ? $decoded : $value;
    }

    /** the file a single address names, as a files/... path, or '' */
    public static function referencedPath($address)
    {
        $raw = trim((string) $address);
        if ($raw === '') {
            return '';
        }
        $direct = FileContentScanner::normalizeFileReference($raw);
        $cut = preg_split('/[?#]/', $raw);
        $decoded = FileContentScanner::normalizeFileReference(self::decodeSafely($cut[0]));
        return $decoded !== '' ? $decoded : $direct;
    }

    private static function encodeName($name)
    {
        return implode('/', array_map('rawurlencode', explode('/', (string) $name)));
    }

    /** the files as one map of from => to, however they were given */
    private static function asMoves($from, $to)
    {
        return is_array($from) ? $from : array($from => $to);
    }

    /** the address with its file's new name or place, or null when it names none of the moved files */
    private static function renamedAddress($address, array $moves)
    {
        $fromPath = self::referencedPath($address);
        if (!isset($moves[$fromPath])) {
            return null;
        }
        $toPath = $moves[$fromPath];
        $suffixAt = strcspn($address, '?#');
        $pathPart = substr($address, 0, $suffixAt);
        $suffix = (string) substr($address, $suffixAt);
        if (dirname($fromPath) !== dirname($toPath)) {
            // where the files/ part starts, however its slash is written
            preg_match('~files(?:/|\\\\|%2[fF]|%5[cC])~', $pathPart, $found, PREG_OFFSET_CAPTURE);
            return substr($pathPart, 0, isset($found[0]) ? $found[0][1] : 0) . self::encodeName($toPath) . $suffix;
        }
        $slash = max(
            ($p = strrpos($pathPart, '/')) === false ? -1 : $p,
            ($b = strrpos($pathPart, '\\')) === false ? -1 : $b
        );
        $slashAt = strrpos($toPath, '/');
        $newName = $slashAt === false ? $toPath : substr($toPath, $slashAt + 1);
        return substr($pathPart, 0, $slash + 1) . self::encodeName($newName) . $suffix;
    }

    /** replace the first occurrence of $search in $subject, literally */
    private static function replaceFirst($subject, $search, $replace)
    {
        $at = strpos($subject, $search);
        if ($at === false) {
            return $subject;
        }
        return substr($subject, 0, $at) . $replace . substr($subject, $at + strlen($search));
    }

    /**
     * One attribute value (or a metadata string) with references to
     * $fromPath renamed. A value that is not one whole address is read as a
     * candidate list (srcset): each comma-separated candidate's address (its
     * first word) is checked on its own.
     * @return array{value: string, count: int}
     */
    public static function rewriteValue($value, $fromPath, $toPath = null)
    {
        $text = (string) $value;
        $moves = self::asMoves($fromPath, $toPath);
        $whole = self::renamedAddress(trim($text), $moves);
        if ($whole !== null) {
            return array('value' => self::replaceFirst($text, trim($text), $whole), 'count' => 1);
        }
        $count = 0;
        $parts = array();
        foreach (explode(',', $text) as $part) {
            $words = preg_split('/\s+/', trim($part));
            $address = is_array($words) && isset($words[0]) ? $words[0] : '';
            if ($address === '') {
                $parts[] = $part;
                continue;
            }
            $next = self::renamedAddress($address, $moves);
            if ($next === null) {
                $parts[] = $part;
                continue;
            }
            $count++;
            $parts[] = self::replaceFirst($part, $address, $next);
        }
        return array('value' => implode(',', $parts), 'count' => $count);
    }

    /**
     * Page HTML with every attribute reference to $fromPath renamed.
     * @return array{content: string, count: int} count of references changed
     */
    public static function rewriteHtml($html, $fromPath, $toPath = null)
    {
        $moves = self::asMoves($fromPath, $toPath);
        $source = is_string($html) ? $html : '';
        $count = 0;
        $content = preg_replace_callback(
            self::ATTRIBUTE,
            function ($match) use ($moves, &$count) {
                $doubleQuoted = isset($match[3]) ? false : true;
                $value = $doubleQuoted ? $match[2] : $match[3];
                $quote = $doubleQuoted ? '"' : "'";
                if (strpos($value, 'files/') === false && stripos($value, 'files%2F') === false) {
                    return $match[0];
                }
                $result = self::rewriteValue($value, $moves);
                if ($result['count'] === 0) {
                    return $match[0];
                }
                $count += $result['count'];
                return $match[1] . $quote . $result['value'] . $quote;
            },
            $source
        );
        return array('content' => $content === null ? $source : $content, 'count' => $count);
    }

    /**
     * Rename references to $fromPath in the string values of metadata (page
     * metadata, site metadata), in place.
     * @return int references changed
     */
    public static function rewriteMetadata(&$target, $fromPath, $toPath = null, $depth = 0)
    {
        $moves = self::asMoves($fromPath, $toPath);
        if ($depth > self::MAX_DEPTH) {
            return 0;
        }
        $count = 0;
        if (is_object($target)) {
            foreach (get_object_vars($target) as $key => $value) {
                if (self::unsafeKey($key)) {
                    continue;
                }
                if (is_string($value)) {
                    if (strpos($value, 'files') === false) {
                        continue;
                    }
                    $result = self::rewriteValue($value, $moves);
                    if ($result['count'] > 0) {
                        $target->{$key} = $result['value'];
                        $count += $result['count'];
                    }
                }
                elseif (is_object($value) || is_array($value)) {
                    $child = $value;
                    $count += self::rewriteMetadata($child, $moves, null, $depth + 1);
                    $target->{$key} = $child;
                }
            }
        }
        elseif (is_array($target)) {
            foreach ($target as $key => $value) {
                if (self::unsafeKey($key)) {
                    continue;
                }
                if (is_string($value)) {
                    if (strpos($value, 'files') === false) {
                        continue;
                    }
                    $result = self::rewriteValue($value, $moves);
                    if ($result['count'] > 0) {
                        $target[$key] = $result['value'];
                        $count += $result['count'];
                    }
                }
                elseif (is_object($value) || is_array($value)) {
                    $child = $value;
                    $count += self::rewriteMetadata($child, $moves, null, $depth + 1);
                    $target[$key] = $child;
                }
            }
        }
        return $count;
    }
}
