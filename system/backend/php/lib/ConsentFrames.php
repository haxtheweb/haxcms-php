<?php
/**
 * Third-party frames in page HTML the server writes wait for consent.
 *
 * Invariant: page HTML a HAX server renders into the shell (the site's
 * index.php) has no <iframe> that loads another site before the visitor's
 * choice is known. An <iframe> whose src is not a plain relative path gets
 * its address in data-hax-consent-src instead of src. The front end
 * (hax-consent-embeds.js, adoptHeldIframes) then loads it or puts the
 * consent panel in front of it, the same way it gates content it inserts
 * itself (haxtheweb/issues#3431).
 *
 * - only the opening tags of <iframe> elements change; everything else is
 *   copied as it is. An <iframe> tag that never closes becomes text: in the
 *   shell it would take its attributes from the markup after it
 * - markup inside comments, <template>, <script>, <style>, <textarea> and
 *   <xmp> is text to the page (code samples show it), so it is left alone
 * - a src is kept only when it is a plain relative path: no scheme, no
 *   "//", no character reference or backslash that could spell one; only
 *   the first src counts, as in the browser, so every other one is held too
 * - a frame that already has data-hax-consent-src keeps it and loses any
 *   other src; srcdoc (inline HTML that runs as this site) is dropped, as
 *   the front end drops it from content it inserts
 * - the content stored in the site never changes: this runs on the HTML
 *   being sent, not on what the editor loads or saves
 *
 * haxcms-nodejs keeps the same rule (src/lib/consentFrames.js); both are
 * tested with the same cases (tests/fixtures/consent-frames-vectors.json).
 */
class ConsentFrames
{
    const TEXT_ELEMENTS = array('script', 'style', 'textarea', 'xmp', 'template');
    const SPACE = " \t\n\r\f";

    /**
     * Page HTML with every <iframe> that would load another site holding its
     * address in data-hax-consent-src until the front end checks consent.
     * @param mixed $html page content
     * @return string
     */
    public static function holdBack($html)
    {
        $text = is_string($html) ? $html : (string) $html;
        if (stripos($text, '<iframe') === false) {
            return $text;
        }
        $lower = strtolower($text);
        $length = strlen($text);
        $out = '';
        $i = 0;
        while ($i < $length) {
            $lt = strpos($text, '<', $i);
            if ($lt === false) {
                $out .= substr($text, $i);
                break;
            }
            $out .= substr($text, $i, $lt - $i);
            if (substr($lower, $lt, 4) === '<!--') {
                $stop = self::commentEnd($text, $lt + 4);
                $out .= substr($text, $lt, $stop - $lt);
                $i = $stop;
                continue;
            }
            if (!preg_match('/^<([a-zA-Z][a-zA-Z0-9-]*)(?=[\s\/>])/', substr($text, $lt, 64), $name)) {
                $out .= '<';
                $i = $lt + 1;
                continue;
            }
            $tag = strtolower($name[1]);
            $end = self::tagEnd($text, $lt);
            if ($end === -1) {
                $out .= $tag === 'iframe' ? '&lt;' . substr($text, $lt + 1) : substr($text, $lt);
                break;
            }
            $open = substr($text, $lt, $end + 1 - $lt);
            if (in_array($tag, self::TEXT_ELEMENTS, true)) {
                $stop = self::textElementEnd($lower, $tag, $end + 1);
                $out .= $open . substr($text, $end + 1, $stop - $end - 1);
                $i = $stop;
                if ($stop < $length) {
                    $closeEnd = strpos($text, '>', $stop);
                    $closeStop = $closeEnd === false ? $length : $closeEnd + 1;
                    $out .= substr($text, $stop, $closeStop - $stop);
                    $i = $closeStop;
                }
                continue;
            }
            $out .= $tag === 'iframe' ? self::holdBackFrameTag($open) : $open;
            $i = $end + 1;
        }
        return $out;
    }

    /**
     * Where a comment that starts just before $start (after its "<!--")
     * ends, the way browsers end it: "<!-->" and "<!--->" are whole (empty)
     * comments, and "--!>" closes one as well as "-->". Ending it anywhere
     * later would treat a live <iframe> after it as comment text.
     */
    private static function commentEnd($text, $start)
    {
        $length = strlen($text);
        if ($start < $length && $text[$start] === '>') {
            return $start + 1;
        }
        if (substr($text, $start, 2) === '->') {
            return $start + 2;
        }
        $dashes = strpos($text, '-->', $start);
        $bang = strpos($text, '--!>', $start);
        if ($dashes === false && $bang === false) {
            return $length;
        }
        if ($bang === false || ($dashes !== false && $dashes < $bang)) {
            return $dashes + 3;
        }
        return $bang + 4;
    }

    /** index of the ">" that closes the tag starting at $from, outside quotes */
    private static function tagEnd($text, $from)
    {
        $quote = '';
        $length = strlen($text);
        for ($i = $from + 1; $i < $length; $i++) {
            $c = $text[$i];
            if ($quote !== '') {
                if ($c === $quote) {
                    $quote = '';
                }
            } elseif ($c === '"' || $c === "'") {
                $quote = $c;
            } elseif ($c === '>') {
                return $i;
            }
        }
        return -1;
    }

    /**
     * where the content of a text element that opened before $from ends: the
     * start of its closing tag (templates can nest), or the end of the text
     */
    private static function textElementEnd($lower, $tag, $from)
    {
        $close = '</' . $tag;
        $length = strlen($lower);
        if ($tag !== 'template') {
            $end = strpos($lower, $close, $from);
            return $end === false ? $length : $end;
        }
        $depth = 1;
        $at = $from;
        while ($at < $length) {
            $nextOpen = strpos($lower, '<template', $at);
            $nextClose = strpos($lower, $close, $at);
            if ($nextClose === false) {
                return $length;
            }
            if ($nextOpen !== false && $nextOpen < $nextClose) {
                $depth++;
                $at = $nextOpen + 9;
            } else {
                $depth--;
                if ($depth === 0) {
                    return $nextClose;
                }
                $at = $nextClose + strlen($close);
            }
        }
        return $length;
    }

    private static function isSpace($c)
    {
        return $c !== '' && strpos(self::SPACE, $c) !== false;
    }

    /**
     * The attributes of an opening tag, read one character at a time:
     * [{name, start, end, value}] where start/end cover the whole attribute
     * and value is its text without quotes ("" for none).
     */
    private static function readAttributes($tag)
    {
        $attributes = array();
        $length = strlen($tag);
        $i = 1;
        while ($i < $length && !self::isSpace($tag[$i]) && $tag[$i] !== '>' && $tag[$i] !== '/') {
            $i++;
        }
        while ($i < $length) {
            while ($i < $length && (self::isSpace($tag[$i]) || $tag[$i] === '/')) {
                $i++;
            }
            if ($i >= $length || $tag[$i] === '>') {
                break;
            }
            $start = $i;
            while ($i < $length && !self::isSpace($tag[$i]) && $tag[$i] !== '=' && $tag[$i] !== '>' && $tag[$i] !== '/') {
                $i++;
            }
            $name = strtolower(substr($tag, $start, $i - $start));
            $j = $i;
            while ($j < $length && self::isSpace($tag[$j])) {
                $j++;
            }
            $value = '';
            if ($j < $length && $tag[$j] === '=') {
                $j++;
                while ($j < $length && self::isSpace($tag[$j])) {
                    $j++;
                }
                $quote = $j < $length ? $tag[$j] : '';
                if ($quote === '"' || $quote === "'") {
                    $close = strpos($tag, $quote, $j + 1);
                    $stop = $close === false ? $length : $close;
                    $value = substr($tag, $j + 1, $stop - $j - 1);
                    $i = $close === false ? $length : $close + 1;
                } else {
                    $begin = $j;
                    while ($j < $length && !self::isSpace($tag[$j]) && $tag[$j] !== '>') {
                        $j++;
                    }
                    $value = substr($tag, $begin, $j - $begin);
                    $i = $j;
                }
            }
            if ($name !== '') {
                $attributes[] = array('name' => $name, 'start' => $start, 'end' => $i, 'value' => $value);
            } else {
                $i++;
            }
        }
        return $attributes;
    }

    /** whether a frame src is a plain relative path (the site's own file) */
    private static function isPlainRelative($src)
    {
        $value = trim($src, self::SPACE);
        return strpos($value, '//') !== 0 && !preg_match('/[:&\\\\]/', $value);
    }

    /** one <iframe ...> opening tag, its frame held for consent */
    private static function holdBackFrameTag($tag)
    {
        $attributes = self::readAttributes($tag);
        $held = false;
        foreach ($attributes as $attribute) {
            if ($attribute['name'] === 'data-hax-consent-src') {
                $held = true;
            }
        }
        // rewritten from the last attribute back, so earlier positions hold
        $out = $tag;
        for ($i = count($attributes) - 1; $i >= 0; $i--) {
            $a = $attributes[$i];
            if ($a['name'] === 'srcdoc') {
                $out = substr($out, 0, $a['start']) . substr($out, $a['end']);
            } elseif ($a['name'] === 'src' && !self::isPlainRelative($a['value'])) {
                $out = $held
                    ? substr($out, 0, $a['start']) . substr($out, $a['end'])
                    : substr($out, 0, $a['start']) . 'data-hax-consent-src' . substr($out, $a['start'] + 3);
            }
        }
        return $out;
    }
}
