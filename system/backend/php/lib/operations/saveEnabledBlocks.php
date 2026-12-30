<?php
include_once dirname(__FILE__) . '/../plugins/HAXCMSPluginSaves.php';
trait OperationsRouteSaveEnabledBlocks {
  public function saveEnabledBlocks() {
    if (!isset($this->params['user_token']) || !$GLOBALS['HAXCMS']->validateRequestToken($this->params['user_token'], $GLOBALS['HAXCMS']->getActiveUserName())) {
      return array(
        '__failed' => array(
          'status' => 403,
          'message' => 'invalid request token',
        )
      );
    }
    // haxtheweb/issues#2818: under HAXiam, which blocks the install offers
    // is for a super admin, a role HAXiam doesn't have yet, so nobody saves
    // it here (System settings is not shown in HAXiam either)
    if (isset($GLOBALS['HAXCMS']->config->iam) && $GLOBALS['HAXCMS']->config->iam) {
      return array(
        '__failed' => array(
          'status' => 403,
          'message' => 'Admin access required',
        )
      );
    }
    $payload = null;
    $hasPayload = false;
    if (is_array($this->params) && array_key_exists('enabledBlocks', $this->params)) {
      $payload = $this->params['enabledBlocks'];
      $hasPayload = true;
    }
    else if (is_array($this->rawParams) && array_key_exists('enabledBlocks', $this->rawParams)) {
      $payload = $this->rawParams['enabledBlocks'];
      $hasPayload = true;
    }
    else if (is_array($this->params)) {
      $payload = $this->params;
      $hasPayload = true;
    }
    if (!$hasPayload) {
      return array(
        '__failed' => array(
          'status' => 400,
          'message' => 'Missing enabledBlocks payload',
        )
      );
    }
    // haxtheweb/issues#2818: the choice is a config entity document
    // (settings/enabledBlocks.json); null goes back to config.json's list
    include_once __DIR__ . '/../HAXCMSBlockSettings.php';
    try {
      $saved = HAXCMSBlockSettings::saveEnabledBlocks($GLOBALS['HAXCMS'], $payload, HAXCMSPluginSaves::systemSetting('enabledBlocks'));
    }
    catch (HAXCMSPluginRefusal $e) {
      return $e->failure();
    }
    catch (HAXCMSBlockSettingsException $e) {
      return array(
        '__failed' => array(
          'status' => 400,
          'message' => $e->getMessage(),
          'reason' => $e->reason,
        )
      );
    }
    return array(
      'status' => 200,
      'data' => array(
        'enabledBlocks' => $saved,
      ),
    );
  }
}
