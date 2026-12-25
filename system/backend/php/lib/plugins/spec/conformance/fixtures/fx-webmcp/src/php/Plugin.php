<?php
// Operations behind the WebMCP tools in registries/webmcp (mirrors src/nodejs/index.js)
class FxWebmcpPlugin {
  public function fxWebmcpPublic($ctx) { return ['ok' => true]; }
  public function fxWebmcpOptional($ctx) { return ['ok' => true]; }
  public function fxWebmcpEdit($ctx) { return ['ok' => true]; }
  public function fxWebmcpDelete($ctx) { return ['ok' => true]; }
  public function fxWebmcpMine($ctx) { return ['ok' => true]; }
  public function fxWebmcpNoSite($ctx) { return ['ok' => true]; }
  public function fxWebmcpSystem($ctx) { return ['ok' => true]; }
  public function fxWebmcpRefs($ctx) { return ['ok' => true]; }
  public function fxWebmcpClash($ctx) { return ['ok' => true]; }
}
