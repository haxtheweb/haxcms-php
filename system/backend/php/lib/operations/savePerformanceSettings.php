<?php
include_once dirname(__FILE__) . '/../plugins/HAXCMSPluginSaves.php';
include_once dirname(__FILE__) . '/../PerformanceSettingsService.php';
trait OperationsRouteSavePerformanceSettings {
  private function resolvePerformanceSettingsPayload() {
    foreach (array($this->params, $this->rawParams) as $source) {
      if (is_array($source) && isset($source['performanceSettings']) && (is_array($source['performanceSettings']) || is_object($source['performanceSettings']))) {
        return json_decode(json_encode($source['performanceSettings']), true);
      }
    }
    return null;
  }

  public function savePerformanceSettings() {
    if (!isset($this->params['user_token']) || !$GLOBALS['HAXCMS']->validateRequestToken($this->params['user_token'], $GLOBALS['HAXCMS']->getActiveUserName())) {
      return array(
        '__failed' => array(
          'status' => 403,
          'message' => 'invalid request token',
        ),
      );
    }
    $payload = $this->resolvePerformanceSettingsPayload();
    $error = HAXCMSPerformanceSettingsService::validationError($payload);
    if ($error !== null) {
      return array(
        '__failed' => array(
          'status' => 400,
          'message' => $error,
        ),
      );
    }
    try {
      HAXCMSPerformanceSettingsService::write($GLOBALS['HAXCMS'], $payload, HAXCMSPluginSaves::systemSetting('performance'));
      return array(
        'status' => 200,
        'data' => HAXCMSPerformanceSettingsService::effective($GLOBALS['HAXCMS']),
      );
    }
    catch (HAXCMSPluginRefusal $e) {
      return $e->failure();
    }
    catch (Exception $e) {
      return array(
        '__failed' => array(
          'status' => 500,
          'message' => 'Unable to save performance settings',
        ),
      );
    }
  }
}
