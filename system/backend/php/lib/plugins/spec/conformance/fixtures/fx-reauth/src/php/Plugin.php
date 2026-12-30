<?php
// A fresh sign-in check probe (mirrors src/nodejs/index.js)
class FxReauthPlugin {
  public function fxReauthRead($ctx) { return ['ok' => true]; }
  public function fxReauthSave($ctx) { return ['saved' => true]; }
}
