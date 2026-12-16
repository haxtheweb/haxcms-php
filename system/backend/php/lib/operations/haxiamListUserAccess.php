<?php
trait OperationsRouteHaxiamListUserAccess {
  /**
   * Who can open a site on a HAXiam deployment: its owner and everyone it
   * was shared with (haxiamAddUserAccess). Anyone who can share the site can
   * see this list, since they already decide who gets it.
   *
   * Every user's sites/<site> entry is checked; one that resolves to the
   * owner's real site counts. Only user names come back, never paths.
   */
  public function haxiamListUserAccess() {
    if (!isset($GLOBALS['HAXCMS']->config->iam) || !$GLOBALS['HAXCMS']->config->iam) {
      return array(
        '__failed' => array(
          'status' => 400,
          'message' => 'HAXIAM mode is not enabled',
        )
      );
    }
    if (!isset($this->params['user_token']) || !$GLOBALS['HAXCMS']->validateRequestToken($this->params['user_token'], $GLOBALS['HAXCMS']->getActiveUserName())) {
      return array(
        '__failed' => array(
          'status' => 403,
          'message' => 'invalid request token',
        )
      );
    }
    if (!isset($this->params['siteName']) || !is_string($this->params['siteName']) || trim($this->params['siteName']) === '') {
      return array(
        '__failed' => array(
          'status' => 400,
          'message' => 'siteName is required',
        )
      );
    }
    $rawSiteName = trim($this->params['siteName']);
    $siteName = $GLOBALS['HAXCMS']->generateMachineName($rawSiteName);
    if ($siteName !== $rawSiteName || empty($siteName)) {
      return array(
        '__failed' => array(
          'status' => 400,
          'message' => 'siteName must be a valid machine name (alphanumeric, hyphens, underscores only)',
        )
      );
    }
    $currentUser = $GLOBALS['HAXCMS']->getActiveUserName();
    $owner = $this->_haxiamSiteOwner($currentUser, $siteName);
    if ($owner === null) {
      return array(
        '__failed' => array(
          'status' => 403,
          'message' => 'You do not own this site or site does not exist',
        )
      );
    }
    $root = $this->_haxiamSitesRoot();
    $users = array();
    $entries = @scandir($root);
    if (is_array($entries)) {
      foreach ($entries as $user) {
        if ($user === '.' || $user === '..' || $user === $owner || $user[0] === '.') {
          continue;
        }
        if ($this->_haxiamSiteOwner($user, $siteName) === $owner) {
          $users[] = $user;
        }
      }
    }
    sort($users, SORT_STRING);
    return array(
      'status' => 'success',
      'owner' => $owner,
      'users' => $users,
    );
  }
}
