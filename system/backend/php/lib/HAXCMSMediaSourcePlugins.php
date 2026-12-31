<?php
/**
 * The media sources that need an API key (YouTube, Vimeo, Giphy, Unsplash,
 * Flickr) are optional plugins (haxtheweb/issues#3567). Core used to offer
 * each one whenever its key was saved under System settings > API Keys. This
 * moves a key saved there to its plugin and turns the plugin on for every
 * site, so nobody loses a search they had.
 * Kept in step with haxcms-nodejs (src/lib/mediaSourcePlugins.js).
 *
 * Invariants:
 * - a source is offered by core or by its plugin, never both: core offers one
 *   only where its plugin cannot (plugins switched off, a target the plugin
 *   cannot run on), on HAXiam until the instance sets the plugin up, or while
 *   moving its key failed;
 * - what an administrator decided stands: a plugin turned off or blocked is
 *   not turned on because an old key is there, and a key the plugin already
 *   has is not replaced by an old one;
 * - a key leaves apiKeys.json only once its plugin has one. config.json is
 *   never rewritten: a key there is read once, then the plugin's own is used;
 * - a key is never written to a log or sent back once a plugin holds it.
 */
include_once dirname(__FILE__) . '/APIKeysService.php';
include_once dirname(__FILE__) . '/plugins/HAXCMSPluginSystem.php';

class HAXCMSMediaSourcePlugins
{
    /** the plugin ids are the names the keys are saved under */
    const SOURCES = array('youtube', 'vimeo', 'giphy', 'unsplash', 'flickr');

    /**
     * Whether keys saved in core move to the plugins here. Not on HAXiam, where
     * the instance sets a plugin's key in its own config (HAXCMSPluginInstance),
     * or with plugins switched off.
     */
    public static function pluginsOfferSources($haxcms)
    {
        $config = is_object($haxcms) && isset($haxcms->config) && is_object($haxcms->config) ? $haxcms->config : null;
        if (
            $config !== null &&
            (!empty($config->iam) || strtolower((string) ($config->deploymentProfile ?? '')) === 'haxiam-managed')
        ) {
            return false;
        }
        return HAXCMSPluginSystem::enabled() && HAXCMSPluginSystem::specRoot() !== null;
    }

    /** Whether a source's plugin is installed and can run on this target. */
    private static function pluginFits($id)
    {
        $host = HAXCMSPluginSystem::systemHost();
        $plugin = $host ? $host->get($id) : null;
        return $plugin && $plugin->status !== 'refused' && empty($plugin->targetUnmet);
    }

    private static function blocked($id)
    {
        return in_array($id, HAXCMSPluginSystem::deploymentConfig()['blocked'], true);
    }

    /** Whether the plugin has a key of its own. Only that, never the key. */
    private static function pluginHasKey($id)
    {
        $file = HAXCMSPluginRecords::secretsFile(HAXCMSPluginSystem::configDirOf(), null, $id);
        $saved = $file && is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        return is_array($saved) && is_string($saved['apiKey'] ?? null) && $saved['apiKey'] !== '';
    }

    private static function turnOn($id)
    {
        if (HAXCMSPluginSystem::enable(null, $id)['status'] !== 200) {
            throw new RuntimeException("the $id plugin could not be turned on");
        }
    }

    /** Turn a source's plugin on for every site and give it a key. */
    private static function giveKey($id, $key)
    {
        self::turnOn($id);
        $saved = HAXCMSPluginSystem::saveSettings(null, $id, array('apiKey' => $key));
        // a site engine loaded earlier in this request has to see the key
        HAXCMSPluginSystem::reset();
        if ($saved['status'] !== 200) {
            throw new RuntimeException("the $id plugin did not take its key");
        }
    }

    /** Move one saved key. Returns whether core still has to offer the source. */
    private static function moveKey($haxcms, $id, $key)
    {
        if (self::blocked($id)) {
            return false;
        }
        $record = HAXCMSPluginRecords::read(HAXCMSPluginSystem::configDirOf(), null, $id);
        $enabled = is_array($record) ? ($record['enabled'] ?? null) : null;
        if ($enabled === false) {
            // turned off: the key waits here for when the plugin is turned on again
            return false;
        }
        $hasKey = self::pluginHasKey($id);
        if ($enabled !== true || !$hasKey) {
            if (!self::pluginFits($id)) {
                return true;
            }
            if ($hasKey) {
                self::turnOn($id);
            } else {
                self::giveKey($id, $key);
            }
        }
        HAXCMSAPIKeysService::removeAPIKeys($haxcms, array($id));
        return false;
    }

    /**
     * Move every media source key saved in core to its plugin. Does nothing
     * once they have moved. Returns the sources core still has to offer.
     */
    public static function moveSavedKeys($haxcms)
    {
        if (!self::pluginsOfferSources($haxcms)) {
            // on HAXiam a source the instance gave its plugin a key for, and offers, is the plugin's
            return HAXCMSPluginSystem::enabled() ? array_values(array_filter(self::SOURCES, function ($id) {
                return !HAXCMSPluginInstance::isInstance() || HAXCMSPluginInstance::settingsOf($id) === array() ||
                    !HAXCMSPluginEngine::offeredBySitePlugins(HAXCMSPluginSystem::readSitePlugins(HAXCMSPluginSystem::configDirOf()), $id);
            })) : self::SOURCES;
        }
        $keys = HAXCMSAPIKeysService::readEffectiveAPIKeys($haxcms);
        $core = array();
        foreach (self::SOURCES as $id) {
            if ($keys[$id] === '') {
                continue;
            }
            try {
                if (self::moveKey($haxcms, $id, $keys[$id])) {
                    $core[] = $id;
                }
            } catch (\Throwable $e) {
                // the source goes on working from core, and the next request tries again
                error_log("HAXcms media sources: the $id key stays in core for now: " . $e->getMessage());
                $core[] = $id;
            }
        }
        return $core;
    }

    /** The sources whose key is still kept in core here, saved or not. */
    private static function keptInCore($haxcms)
    {
        $kept = self::moveSavedKeys($haxcms);
        if (!self::pluginsOfferSources($haxcms)) {
            return $kept;
        }
        return array_values(array_filter(self::SOURCES, function ($id) use ($kept) {
            return in_array($id, $kept, true) || (!self::blocked($id) && !self::pluginFits($id));
        }));
    }

    /** $keys without the sources whose key is a plugin's setting here. */
    private static function visibleKeys(array $keys, array $kept)
    {
        return array_filter($keys, function ($id) use ($kept) {
            return !in_array($id, self::SOURCES, true) || in_array($id, $kept, true);
        }, ARRAY_FILTER_USE_KEY);
    }

    /** The saved keys System settings > API Keys shows. */
    public static function readSettingsKeys($haxcms)
    {
        $kept = self::keptInCore($haxcms);
        return self::visibleKeys(HAXCMSAPIKeysService::readAPIKeys($haxcms), $kept);
    }

    /**
     * Save what System settings > API Keys sends. A key for a source that is
     * a plugin here goes to the plugin, which is turned on; an empty one
     * leaves the plugin as it is. Every other key is saved as before.
     */
    public static function saveSettingsKeys($haxcms, $payload)
    {
        $kept = self::keptInCore($haxcms);
        $next = HAXCMSAPIKeysService::normalizeAPIKeys($payload);
        $stored = HAXCMSAPIKeysService::readAPIKeys($haxcms);
        foreach (self::SOURCES as $id) {
            if (in_array($id, $kept, true)) {
                continue;
            }
            if ($next[$id] !== '' && !self::blocked($id)) {
                self::giveKey($id, $next[$id]);
                $next[$id] = '';
            } elseif ($next[$id] === '') {
                // a key waiting for a plugin that is off or blocked stays
                $next[$id] = $stored[$id];
            }
        }
        return self::visibleKeys(HAXCMSAPIKeysService::writeAPIKeys($haxcms, $next), $kept);
    }
}
