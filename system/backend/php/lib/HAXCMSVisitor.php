<?php
/**
 * Who is using a site, where the deployment signs its visitors in (haxtheweb/issues#3556, spec/05 "Who is visiting").
 * Not who may edit it: that is the signed-in user of the request, and nothing here changes it.
 *
 * Security (SEC-VISITOR):
 *  - the name comes from the deployment's own sign-in, through a listener on the event `haxcms-visitor`; nothing in
 *    the request (a header, the address, the body) names a visitor;
 *  - only a private HAXiam site has visitors who are known: the deployment lets nobody else reach one;
 *  - a visitor is an id and a name. It grants no role, token, session or cookie;
 *  - the sign-in is one the browser sends by itself, so a request that changes something names a visitor only when it
 *    comes from the site's own address;
 *  - anything missing, unclear or not a plain name means nobody.
 */
include_once __DIR__ . '/IamTenant.php';

class HAXCMSVisitor
{
    const EVENT = 'haxcms-visitor';

    /** What the deployment says: available (it signs visitors in), id and displayName of this one. */
    private static function ask($haxcms)
    {
        $answer = new stdClass();
        $answer->available = false;
        $answer->id = null;
        $answer->displayName = null;
        if (is_object($haxcms) && !empty($haxcms->config->iam) && method_exists($haxcms, 'dispatchEvent')) {
            $haxcms->dispatchEvent(self::EVENT, $answer);
        }
        return $answer;
    }

    private static function isPrivate($site)
    {
        $private = $site->manifest->metadata->site->settings->private ?? false;
        return $private === true || $private === 'true';
    }

    /** Whether this site's visitors are people the deployment has signed in. */
    public static function known($haxcms, $site)
    {
        return is_object($site) && self::isPrivate($site) && self::ask($haxcms)->available === true;
    }

    /**
     * The visitor of this request, or null.
     * @param string $method the request's method
     * @return array{id: string, displayName: string}|null
     */
    public static function of($haxcms, $site, $method)
    {
        if (!is_object($site) || !self::isPrivate($site)) {
            return null;
        }
        $answer = self::ask($haxcms);
        if ($answer->available !== true || !IamTenant::isValidName($answer->id)) {
            return null;
        }
        if (!in_array(strtoupper((string) $method), array('GET', 'HEAD'), true) && !$haxcms->isSameOriginRequest()) {
            return null;
        }
        $name = is_string($answer->displayName) ? trim($answer->displayName) : '';
        return array('id' => $answer->id, 'displayName' => $name !== '' ? $name : $answer->id);
    }
}
