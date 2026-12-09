<?php
/**
 * Loads XML that came out of an uploaded document (docx, pptx parts and
 * their relationship files) into a DOMDocument.
 */
class SafeXml
{
    /**
     * Security (SEC-DOS, SEC-UPLOAD): Office and OpenDocument parts never carry
     * a DTD, so a part with a DOCTYPE (where every ENTITY lives) is refused,
     * whatever encoding it is written in, and nothing is fetched over the
     * network while parsing (LIBXML_NONET). Two checks keep that rule: the
     * text is refused before parsing when it spells a DOCTYPE or ENTITY in an
     * ASCII-compatible encoding, and the parsed document is refused when it
     * has a DOCTYPE node, which is the check that holds for UTF-16 and any
     * other encoding libxml reads. Entities are never substituted (no
     * LIBXML_NOENT), so a refused document's entities are never expanded.
     * Returns false when refused or unparseable; the document is then left
     * empty, which every caller already treats as "nothing here".
     *
     * @param int  $flags   libxml options; LIBXML_NONET is always added
     * @param bool $recover parse leniently (PptxToHtml, OdtToHtml)
     */
    public static function loadInto(DOMDocument $doc, $xml, $flags = 0, $recover = false)
    {
        if (!is_string($xml) || $xml === '' || self::declaresDoctypeOrEntity($xml)) {
            return false;
        }
        $previousRecover = $doc->recover;
        $doc->recover = (bool) $recover;
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $doc->loadXML($xml, ((int) $flags) | LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            $doc->recover = $previousRecover;
        }
        if ($loaded === true && $doc->doctype === null) {
            return true;
        }
        self::empty($doc);
        return false;
    }

    /**
     * A DOMDocument parsed from uploaded XML, or null when it is refused or
     * does not parse. The rules are loadInto's.
     */
    public static function parse($xml, $flags = 0, $recover = false)
    {
        $doc = new DOMDocument();
        $doc->preserveWhiteSpace = true;
        return self::loadInto($doc, $xml, $flags, $recover) ? $doc : null;
    }

    /** True when the text spells a DOCTYPE or ENTITY declaration in an ASCII-compatible encoding. */
    public static function declaresDoctypeOrEntity($xml)
    {
        return is_string($xml) && preg_match('/<!DOCTYPE|<!ENTITY/i', $xml) === 1;
    }

    private static function empty(DOMDocument $doc)
    {
        while ($doc->firstChild !== null) {
            $doc->removeChild($doc->firstChild);
        }
    }
}
