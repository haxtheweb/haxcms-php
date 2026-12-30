<?php
/**
 * The entity hooks for the saves routes make outside pages, files and
 * site.json (haxtheweb/issues#3564): regions and templates, a theme's
 * settings, and the system settings. A route picks one of these and hands it
 * to the class that writes; HAXCMSPluginSystem decides whether anyone
 * listens. Mirrors haxcms-nodejs src/lib/plugins/pluginSaves.js.
 */
require_once __DIR__ . '/HAXCMSPluginSystem.php';

/** Thrown inside a settings write a plugin refused, so nothing is written. */
class HAXCMSPluginRefusal extends Exception
{
    public $veto;

    public function __construct(array $veto)
    {
        parent::__construct((string) $veto['message']);
        $this->veto = $veto;
    }

    public function status()
    {
        return !empty($this->veto['status']) ? (int) $this->veto['status'] : 409;
    }

    /** What the refused request is answered with. */
    public function data()
    {
        return array('message' => $this->getMessage(), 'plugin' => isset($this->veto['plugin']) ? $this->veto['plugin'] : null);
    }

    /** The refusal as an Operations method answers it. */
    public function failure()
    {
        return HAXCMSPluginSystem::vetoFailure($this->veto);
    }
}

/**
 * The entity hooks around one settings document: a theme's settings on a site
 * (theme-settings), or a system setting (config, with no site). A settings
 * writer calls ask($next, $previous) inside its write lock with the document
 * it is about to store (null when it is about to remove it) and the stored
 * one (null when there is none), then saved($stored) once it is written. The
 * hooks see { id, values }; what they return is not applied, so a plugin can
 * refuse a setting but never change one. Never used for a document that
 * holds secrets (secret-config).
 */
class HAXCMSSettingsSave
{
    private $site;
    private $type;
    private $id;
    private $opts;
    private $state = null;

    public function __construct($site, $type, $id, array $opts = array())
    {
        $this->site = $site;
        $this->type = $type;
        $this->id = $id;
        $this->opts = $opts;
    }

    private function doc($values)
    {
        return $values === null ? null : array('id' => $this->id, 'values' => $values);
    }

    public function ask($next, $previous)
    {
        $gone = $next === null;
        if ($gone && $previous === null) {
            return;
        }
        $save = HAXCMSPluginSystem::recordSave(
            $this->site,
            $this->type,
            $this->doc($gone ? $previous : $next),
            $gone ? null : $this->doc($previous),
            $gone ? array_merge($this->opts, array('delete' => true)) : $this->opts
        );
        if (!empty($save['veto'])) {
            throw new HAXCMSPluginRefusal($save['veto']);
        }
        $this->state = $save['state'];
    }

    public function saved($stored)
    {
        HAXCMSPluginSystem::saved($this->site, $this->state, $this->doc($stored));
    }
}

class HAXCMSPluginSaves
{
    /**
     * For one site and this request: function ($type, $record, $previous,
     * $opts) returning recordSave's array with 'saved', a function ($stored)
     * to call once the record is written.
     */
    public static function recordSaveFor($site)
    {
        $user = HAXCMSPluginSystem::activeUser();
        return function ($type, $record, $previous, array $opts = array()) use ($site, $user) {
            $save = HAXCMSPluginSystem::recordSave($site, $type, $record, $previous, array_merge($opts, array('user' => $user)));
            $save['saved'] = function ($stored) use ($site, $save) {
                HAXCMSPluginSystem::saved($site, $save['state'], $stored);
            };
            return $save;
        };
    }

    /** The hooks around a theme's settings on one site. */
    public static function themeSettings($site, $theme)
    {
        return new HAXCMSSettingsSave($site, 'theme-settings', $theme, array('user' => HAXCMSPluginSystem::activeUser()));
    }

    /** The hooks around one system setting, heard by HAXcms-wide plugins. */
    public static function systemSetting($key)
    {
        return new HAXCMSSettingsSave(null, 'config', $key, array('user' => HAXCMSPluginSystem::activeUser()));
    }
}
