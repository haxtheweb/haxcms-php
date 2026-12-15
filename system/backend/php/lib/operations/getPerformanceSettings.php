<?php
include_once dirname(__FILE__) . '/../PerformanceSettingsService.php';
trait OperationsRouteGetPerformanceSettings {
  public function getPerformanceSettings() {
    if (!isset($this->params['user_token']) || !$GLOBALS['HAXCMS']->validateRequestToken($this->params['user_token'], $GLOBALS['HAXCMS']->getActiveUserName())) {
      return array(
        '__failed' => array(
          'status' => 403,
          'message' => 'invalid request token',
        ),
      );
    }
    try {
      return array(
        'status' => 200,
        'data' => HAXCMSPerformanceSettingsService::effective($GLOBALS['HAXCMS']),
      );
    }
    catch (Exception $e) {
      return array(
        '__failed' => array(
          'status' => 500,
          'message' => 'Unable to load performance settings',
        ),
      );
    }
  }
}
