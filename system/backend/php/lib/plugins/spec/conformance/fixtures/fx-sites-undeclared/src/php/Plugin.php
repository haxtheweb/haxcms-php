<?php
// ctx->sites probe (mirrors src/nodejs/index.js)
class FxSitesUndeclaredPlugin {
  public function fxSitesList($ctx) { return ['sites' => $ctx->sites->list()]; }
  public function fxSitesOne($ctx, $req) { return ['site' => $ctx->sites->get($req['query']['name']), 'content' => $ctx->sites->content($req['query']['name'], $req['query']['page'])]; }
}
