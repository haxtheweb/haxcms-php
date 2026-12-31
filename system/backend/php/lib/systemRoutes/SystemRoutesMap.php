<?php
class SystemRoutesMap
{
    public static function getRoutesForMethod($method = 'GET')
    {
        $normalizedMethod = strtoupper((string) $method);
        $routes = self::getRoutesMap();
        if (!array_key_exists($normalizedMethod, $routes)) {
            return array();
        }
        return $routes[$normalizedMethod];
    }
    /**
     * System v1 admin routes gated by the site-scoped dashboard referer check
     * (parity with Node SystemV1AdminRoutes + validateSystemV1RouteAccess).
     * A site-scoped request (URL under /{sitesDirectory}/) whose referer is
     * also site-scoped is blocked from these admin routes unless the referer
     * is the main dashboard. Listed with the v1/ prefix used by the route map
     * keys. Node drops its configuration/* and system/status/status aliases
     * in Phase 3 (D3); PHP never registered them, so the logical set matches.
     */
    public static function getSystemV1AdminRoutes()
    {
        return array(
            'v1/sites',
            'v1/sites/:siteName',
            'v1/sites/:siteName/clone',
            'v1/sites/:siteName/archive',
            'v1/sites/:siteName/rename',
            'v1/sites/:siteName/download',
            'v1/sites/:siteName/download-skeleton',
            'v1/sites/:siteName/save-as-template',
            'v1/archived-sites',
            'v1/archived-sites/:archivedName/restore',
            'v1/archived-sites/:archivedName/download',
            'v1/status',
            'v1/system/version',
            'v1/entities',
            'v1/entities/:type',
            'v1/entities/:type/:key',
            'v1/schemas',
            'v1/configuration/api-keys',
            'v1/configuration/media',
            'v1/configuration/localization',
            'v1/configuration/performance',
            'v1/configuration/mail',
            'v1/configuration/mail/test',
            'v1/configuration/schedules',
            'v1/configuration/schedules/run',
            'v1/configuration/schema-files/operations',
            'v1/blocks',
            'v1/skeletons',
            'v1/skeletons/:skeletonName',
            'v1/themes',
            'v1/languages',
            'v1/languages/:code',
            'v1/languages/:code/translations',
        );
    }

    /**
     * Subset of getSystemV1AdminRoutes() whose NON-GET methods require the
     * superUser principal (the true system-admin-dashboard routes: skeleton,
     * theme, block management, status, configuration, schemas, entities).
     * SystemApiSecurity::getRouteSecurity() elevates non-GET/HEAD methods of
     * these routes to the 'admin' security level so the superUser check fires.
     *
     * Site-lifecycle routes (sites, sites/:siteName/clone, /archive, /download,
     * /download-skeleton, /save-as-template) are intentionally NOT listed here:
     * any authenticated user (including the HAXiam tenant principal) must be
     * able to run their mutations, so their non-GET methods fall through to the
     * spec-driven base policy (bearerAuth + userTokenHeader -> authenticated).
     *
     * getSystemV1AdminRoutes() remains the full set used by
     * validateSystemV1RouteAccess() for the site-scoped-referer gate; that gate
     * is correct for the full set and is a separate concern from superUser
     * elevation. Node has no equivalent elevation (the Q1 comment in
     * SystemApiSecurity.php); this split aligns PHP with Node for site-lifecycle
     * mutations while keeping dashboard-management routes superUser-gated.
     */
    public static function getSystemV1SuperUserRoutes()
    {
        return array(
            'v1/status',
            'v1/system/version',
            'v1/entities',
            'v1/entities/:type',
            'v1/entities/:type/:key',
            'v1/schemas',
            'v1/configuration/api-keys',
            'v1/configuration/media',
            'v1/configuration/localization',
            'v1/configuration/performance',
            'v1/configuration/schedules',
            'v1/configuration/schedules/run',
            'v1/configuration/schema-files/operations',
            'v1/blocks',
            'v1/skeletons',
            'v1/skeletons/:skeletonName',
            'v1/themes',
        );
    }
    /**
     * Subset of getSystemV1SuperUserRoutes() whose GET/HEAD methods ALSO
     * require the superUser principal. Most dashboard reads stay at the
     * spec-driven authenticated base policy (any authenticated user can list
     * themes/blocks/skeletons or read status). Routes listed here return
     * system-wide credentials/secrets (e.g. API keys) that must never be
     * exposed to a non-superUser authenticated principal, so their reads are
     * elevated to the 'admin' security level too.
     *
     * Security (SEC-ROUTE): API keys are system-wide credentials, readable by
     * the superUser only. Elevating GET here makes the
     * router block non-superUser reads; the handlers add a defense-in-depth
     * superUser check so they are safe regardless of route classification.
     */
    public static function getSystemV1SuperUserReadRoutes()
    {
        return array(
            'v1/configuration/api-keys',
            // names every site here and says why its jobs failed
            'v1/configuration/schedules',
        );
    }
    public static function getRoutesMap()
    {
        return array(
            'GET' => array(
                'v1' => dirname(__FILE__) . '/discovery/api.php',
                'v1/openapi' => dirname(__FILE__) . '/discovery/openapi.php',
                'v1/openapi.json' => dirname(__FILE__) . '/discovery/openapi.php',
                'v1/openapi.yaml' => dirname(__FILE__) . '/discovery/openapi.php',
                'v1/session' => dirname(__FILE__) . '/v1/session.php',
                'v1/session/refresh' => dirname(__FILE__) . '/v1/session.php',
                'v1/session/assurance' => dirname(__FILE__) . '/v1/reauthentication.php',
                'v1/user/passkeys' => dirname(__FILE__) . '/v1/account.php',
                'v1/user/email' => dirname(__FILE__) . '/v1/account.php',
                'v1/configuration/mail' => dirname(__FILE__) . '/v1/mail.php',
                'v1/session/magic-link' => dirname(__FILE__) . '/v1/magicLink.php',
                'v1/session/connection-settings' => dirname(__FILE__) . '/v1/session.php',
                'v1/session/connection-test' => dirname(__FILE__) . '/v1/session.php',
                'v1/session/user' => dirname(__FILE__) . '/v1/session.php',
                'v1/sites' => dirname(__FILE__) . '/v1/lifecycle.php',
                'v1/sites/:siteName' => dirname(__FILE__) . '/v1/lifecycle.php',
                'v1/sites/:siteName/rename' => dirname(__FILE__) . '/v1/renameSite.php',
                'v1/archived-sites' => dirname(__FILE__) . '/v1/archivedSites.php',
                'v1/notifications' => dirname(__FILE__) . '/v1/notifications.php',
                'v1/notifications/whats-new' => dirname(__FILE__) . '/v1/notifications.php',
                'v1/notifications/tips' => dirname(__FILE__) . '/v1/notifications.php',
                'v1/configuration/schedules' => dirname(__FILE__) . '/v1/schedules.php',
                'v1/jobs' => dirname(__FILE__) . '/v1/jobs.php',
                'v1/jobs/:jobId' => dirname(__FILE__) . '/v1/jobs.php',
                'v1/status' => dirname(__FILE__) . '/v1/settings.php',
                'v1/system/version' => dirname(__FILE__) . '/v1/settings.php',
                'v1/entities' => dirname(__FILE__) . '/v1/settings.php',
                'v1/entities/:type' => dirname(__FILE__) . '/v1/settings.php',
                'v1/entities/:type/:key' => dirname(__FILE__) . '/v1/settings.php',
                'v1/schemas' => dirname(__FILE__) . '/v1/settings.php',
                'v1/integrations/app-store' => dirname(__FILE__) . '/v1/integrations.php',
                'v1/integrations/app-store/providers/:provider/search' => dirname(__FILE__) . '/v1/integrations.php',
                'v1/configuration/api-keys' => dirname(__FILE__) . '/v1/settings.php',
                'v1/configuration/media' => dirname(__FILE__) . '/v1/settings.php',
                'v1/configuration/localization' => dirname(__FILE__) . '/v1/settings.php',
                'v1/configuration/performance' => dirname(__FILE__) . '/v1/settings.php',
                'v1/blocks' => dirname(__FILE__) . '/v1/settings.php',
                'v1/skeletons' => dirname(__FILE__) . '/v1/settings.php',
                'v1/skeletons/:skeletonName' => dirname(__FILE__) . '/v1/settings.php',
                'v1/themes' => dirname(__FILE__) . '/v1/settings.php',
                'v1/languages' => dirname(__FILE__) . '/v1/settings.php',
                'v1/languages/:code' => dirname(__FILE__) . '/v1/settings.php',
                'v1/languages/:code/translations' => dirname(__FILE__) . '/v1/settings.php',
            ),
            'POST' => array(
                'v1/session/login' => dirname(__FILE__) . '/v1/session.php',
                'v1/session' => dirname(__FILE__) . '/v1/session.php',
                'v1/session/logout' => dirname(__FILE__) . '/v1/session.php',
                'v1/session/reauthenticate/options' => dirname(__FILE__) . '/v1/reauthentication.php',
                'v1/session/reauthenticate' => dirname(__FILE__) . '/v1/reauthentication.php',
                'v1/user/password' => dirname(__FILE__) . '/v1/account.php',
                'v1/user/passkeys/options' => dirname(__FILE__) . '/v1/account.php',
                'v1/user/email/verify' => dirname(__FILE__) . '/v1/account.php',
                'v1/user/email' => dirname(__FILE__) . '/v1/account.php',
                'v1/configuration/mail/test' => dirname(__FILE__) . '/v1/mail.php',
                'v1/configuration/schedules/run' => dirname(__FILE__) . '/v1/schedules.php',
                'v1/session/magic-link/request' => dirname(__FILE__) . '/v1/mail.php',
                'v1/user/passkeys' => dirname(__FILE__) . '/v1/account.php',
                'v1/session/magic-link' => dirname(__FILE__) . '/v1/magicLink.php',
                'v1/session/refresh' => dirname(__FILE__) . '/v1/session.php',
                'v1/session/connection-test' => dirname(__FILE__) . '/v1/session.php',
                'v1/session/user' => dirname(__FILE__) . '/v1/session.php',
                'v1/sites' => dirname(__FILE__) . '/v1/lifecycle.php',
                'v1/sites/:siteName' => dirname(__FILE__) . '/v1/lifecycle.php',
                'v1/sites/:siteName/clone' => dirname(__FILE__) . '/v1/lifecycle.php',
                'v1/sites/:siteName/archive' => dirname(__FILE__) . '/v1/lifecycle.php',
                'v1/sites/:siteName/rename' => dirname(__FILE__) . '/v1/renameSite.php',
                'v1/jobs/:jobId/cancel' => dirname(__FILE__) . '/v1/jobs.php',
                'v1/archived-sites/:archivedName/restore' => dirname(__FILE__) . '/v1/archivedSites.php',
                'v1/archived-sites/:archivedName/download' => dirname(__FILE__) . '/v1/archivedSites.php',
                'v1/sites/:siteName/download' => dirname(__FILE__) . '/v1/lifecycle.php',
                'v1/sites/:siteName/download-skeleton' => dirname(__FILE__) . '/v1/lifecycle.php',
                'v1/sites/:siteName/save-as-template' => dirname(__FILE__) . '/v1/lifecycle.php',
                'v1/status' => dirname(__FILE__) . '/v1/settings.php',
                'v1/system/version' => dirname(__FILE__) . '/v1/settings.php',
                'v1/entities' => dirname(__FILE__) . '/v1/settings.php',
                'v1/schemas' => dirname(__FILE__) . '/v1/settings.php',
                'v1/configuration/api-keys' => dirname(__FILE__) . '/v1/settings.php',
                'v1/configuration/media' => dirname(__FILE__) . '/v1/settings.php',
                'v1/configuration/localization' => dirname(__FILE__) . '/v1/settings.php',
                'v1/configuration/performance' => dirname(__FILE__) . '/v1/settings.php',
                'v1/configuration/schema-files/operations' => dirname(__FILE__) . '/v1/settings.php',
                'v1/blocks' => dirname(__FILE__) . '/v1/settings.php',
                'v1/skeletons' => dirname(__FILE__) . '/v1/settings.php',
                'v1/themes' => dirname(__FILE__) . '/v1/settings.php',
                'v1/haxiamAddUserAccess' => dirname(__FILE__) . '/v1/haxiam.php',
                'v1/haxiamListUserAccess' => dirname(__FILE__) . '/v1/haxiamListUserAccess.php',
                'v1/actions/docx-to-html' => dirname(__FILE__) . '/v1/convertDocxToHtml.php',
                // Group A: text/data conversions
                'v1/actions/md-to-html' => dirname(__FILE__) . '/v1/convertMdToHtml.php',
                'v1/actions/website-metadata' => dirname(__FILE__) . '/v1/websiteMetadata.php',
                'v1/actions/html-to-md' => dirname(__FILE__) . '/v1/convertHtmlToMd.php',
                'v1/actions/json-to-yaml' => dirname(__FILE__) . '/v1/convertJsonToYaml.php',
                'v1/actions/yaml-to-json' => dirname(__FILE__) . '/v1/convertYamlToJson.php',
                'v1/actions/pretty-html' => dirname(__FILE__) . '/v1/convertPrettyHtml.php',
                // Group B: file upload to items
                'v1/actions/import-docx' => dirname(__FILE__) . '/v1/importDocx.php',
                'v1/actions/import-html' => dirname(__FILE__) . '/v1/importHtml.php',
                'v1/actions/import-pptx' => dirname(__FILE__) . '/v1/importPptx.php',
                'v1/actions/import-xlsx' => dirname(__FILE__) . '/v1/importXlsx.php',
                'v1/actions/import-pdf' => dirname(__FILE__) . '/v1/importPdf.php',
                'v1/actions/import-md' => dirname(__FILE__) . '/v1/importMd.php',
                'v1/actions/import-odt' => dirname(__FILE__) . '/v1/importOdt.php',
                'v1/actions/import-odp' => dirname(__FILE__) . '/v1/importOdp.php',
                // Group C: binary document conversions
                'v1/actions/pptx-to-html' => dirname(__FILE__) . '/v1/convertPptxToHtml.php',
                'v1/actions/xlsx-to-csv' => dirname(__FILE__) . '/v1/convertXlsxToCsv.php',
                'v1/actions/pdf-to-html' => dirname(__FILE__) . '/v1/convertPdfToHtml.php',
                'v1/actions/odt-to-html' => dirname(__FILE__) . '/v1/convertOdtToHtml.php',
                'v1/actions/odp-to-html' => dirname(__FILE__) . '/v1/convertOdpToHtml.php',
                'v1/actions/html-to-docx' => dirname(__FILE__) . '/v1/convertHtmlToDocx.php',
                'v1/actions/html-to-pdf' => dirname(__FILE__) . '/v1/convertHtmlToPdf.php',
                'v1/actions/docx-to-pdf' => dirname(__FILE__) . '/v1/convertDocxToPdf.php',
                // Site import dispatcher (platform is a URL param)
                'v1/site/import/:platform' => dirname(__FILE__) . '/v1/siteImport.php',
                'v1/site/import/:platform/inspect' => dirname(__FILE__) . '/v1/siteImportInspect.php',
                // connection-settings POST
                'v1/session/connection-settings' => dirname(__FILE__) . '/v1/session.php',
            ),
            'PATCH' => array(
                'v1/configuration/mail' => dirname(__FILE__) . '/v1/mail.php',
                'v1/user/passkeys/:passkeyId' => dirname(__FILE__) . '/v1/account.php',
                'v1/configuration/api-keys' => dirname(__FILE__) . '/v1/settings.php',
                'v1/configuration/media' => dirname(__FILE__) . '/v1/settings.php',
                'v1/configuration/localization' => dirname(__FILE__) . '/v1/settings.php',
                'v1/configuration/performance' => dirname(__FILE__) . '/v1/settings.php',
                'v1/blocks' => dirname(__FILE__) . '/v1/settings.php',
                'v1/skeletons' => dirname(__FILE__) . '/v1/settings.php',
                'v1/skeletons/:skeletonName' => dirname(__FILE__) . '/v1/settings.php',
                'v1/themes' => dirname(__FILE__) . '/v1/settings.php',
            ),
            'PUT' => array(
                'v1/skeletons/:skeletonName' => dirname(__FILE__) . '/v1/settings.php',
            ),
            'DELETE' => array(
                'v1/user/email' => dirname(__FILE__) . '/v1/account.php',
                'v1/configuration/mail' => dirname(__FILE__) . '/v1/mail.php',
                'v1/user/passkeys/:passkeyId' => dirname(__FILE__) . '/v1/account.php',
                'v1/skeletons/:skeletonName' => dirname(__FILE__) . '/v1/settings.php',
            ),
        );
    }
}
