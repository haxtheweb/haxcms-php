<?php
/**
 * The addresses under x/ that the site's front end draws itself, with no page
 * behind them: the internalRoutes of haxcms-site-store.js in webcomponents. A
 * server answers these with the site shell and 200, and any other x/ address
 * like an unknown page, 404. haxcms-nodejs keeps the same list
 * (lib/internalRoutes.js); boilerplate/site/config.php has it for a site on
 * its own.
 */
class HAXCMSInternalRoutes
{
    public const ROUTES = array('displays/search', 'displays/tags', 'random', 'home', 'print');

    /** @param string $requestPath path inside the site ("/x/displays/search") */
    public static function has($requestPath)
    {
        $path = trim(explode('?', (string) $requestPath, 2)[0], '/');
        return strpos($path, 'x/') === 0 && in_array(substr($path, 2), self::ROUTES, true);
    }
}
