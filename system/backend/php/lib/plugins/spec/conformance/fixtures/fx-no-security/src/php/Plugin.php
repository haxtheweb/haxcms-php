<?php
// An operation that declares no security (mirrors src/nodejs/index.js)
class FxNoSecurityPlugin {
  public function fxNoSecurityOpen($ctx) { return ['ok' => true]; }
}
