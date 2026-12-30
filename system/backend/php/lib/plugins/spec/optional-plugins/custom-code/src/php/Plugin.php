<?php
/**
 * Copyright 2026 cjh6976-prog, Brandon Park, The Pennsylvania State University
 * @license Apache-2.0, see LICENSE for full text.
 *
 * Custom CSS and JavaScript (mirrors src/nodejs/index.js). Invariants:
 * - what is saved is the site's own code and is public: it becomes two files in the site, custom-code/site.css and
 *   custom-code/site.js, the same bytes as were saved, and nothing else is written;
 * - nothing a person typed goes into a page's markup: the head gets one loader, built from two switches and a
 *   number, and the loader points at the two files;
 * - a page opened with ?custom-code=off loads neither file, and stays that way for the tab until ?custom-code=on,
 *   so code that breaks the site never locks its owner out of the screen that fixes it;
 * - a save is held to a size and to text only; whether it is good CSS or JavaScript is checked where it is written,
 *   in the editor, not here;
 * - saving asks for a fresh sign-in check (x-hax-reauth: save in config/openapi.yaml), and so does turning the
 *   plugin on (plugin.yaml); the engine refuses both before this file runs.
 */
class CustomCodePlugin {
  /** The most one part may hold, in bytes of UTF-8. Same number as the Node runtime. */
  const MAX_BYTES = 262144;

  /** The two files, by part. Same paths as the Node runtime. */
  const FILES = ['css' => 'custom-code/site.css', 'js' => 'custom-code/site.js'];

  const PARTS = ['css', 'js'];

  /**
   * One part as it is kept: a switch and text with \n line ends, or why it is refused.
   *
   * @param string $part  css or js
   * @param mixed $given  what a save sent for it
   * @return array  ['value' => ['enabled' => bool, 'code' => string]] or ['error' => string]
   */
  private function partOf($part, $given) {
    if (!is_array($given) || ($given && array_is_list($given))) return ['error' => "$part is missing"];
    if (!is_bool($given['enabled'] ?? null)) return ['error' => "$part.enabled is true or false"];
    if (!is_string($given['code'] ?? null)) return ['error' => "$part.code is text"];
    $code = preg_replace('/\r\n?/', "\n", $given['code']);
    // text only: no control characters but tab and line end, and nothing that is not UTF-8
    if (!is_string($code) || !mb_check_encoding($code, 'UTF-8') || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $code)) {
      return ['error' => "$part.code holds characters that are not text"];
    }
    if (strlen($code) > self::MAX_BYTES) return ['error' => "$part.code is over " . self::MAX_BYTES . ' bytes'];
    return ['value' => ['enabled' => $given['enabled'], 'code' => $code]];
  }

  /**
   * What is saved, in the shape every reader of it expects, whatever the store holds.
   *
   * @param object $ctx
   * @return array  ['css' => [...], 'js' => [...], 'updated' => int]
   */
  private function saved($ctx) {
    $kept = $ctx->storage->read('code');
    $kept = is_array($kept) ? $kept : [];
    $out = [];
    foreach (self::PARTS as $part) {
      $checked = $this->partOf($part, $kept[$part] ?? null);
      $out[$part] = $checked['value'] ?? ['enabled' => false, 'code' => ''];
    }
    $updated = $kept['updated'] ?? 0;
    $out['updated'] = is_int($updated) && $updated > 0 ? $updated : 0;
    return $out;
  }

  /** Whether pages load a part: it is on and holds more than spaces, tabs and line ends. */
  private function loads($part) { return $part['enabled'] && preg_match('/[^ \t\n]/', $part['code']) === 1; }

  /**
   * Writes the two files from what is saved. A part that is off or empty is an empty file, so nothing stale is served.
   *
   * @param object $ctx
   * @param array $code  from saved()
   */
  private function writeFiles($ctx, $code) {
    foreach (self::PARTS as $part) {
      $content = $this->loads($code[$part]) ? $code[$part]['code'] : '';
      if ($ctx->files->readManaged(self::FILES[$part]) !== $content) $ctx->files->writeManaged(self::FILES[$part], $content);
    }
  }

  /**
   * The loader for the parts that are on. Same bytes as the Node runtime. Only $css, $js and $version vary, and none
   * of them is text a person typed.
   *
   * @param bool $css  whether the CSS file is loaded
   * @param bool $js  whether the JavaScript file is loaded
   * @param int $version  when it was saved, so a browser asks for the new files after a save
   * @return string  a script tag
   */
  public static function loader($css, $js, $version) {
    return '<script data-custom-code>(function(){var k="hax-custom-code-off",d=document,q=new URLSearchParams(location.search).get("custom-code"),off=q==="off";'
      . 'try{if(q==="off")sessionStorage.setItem(k,"1");if(q==="on")sessionStorage.removeItem(k);off=q!=="on"&&(off||sessionStorage.getItem(k)==="1");}catch(e){}'
      . 'if(off){d.documentElement.setAttribute("data-custom-code","off");return;}'
      . 'function u(f){return new URL("custom-code/"+f+"?v=' . (int) $version . '",d.baseURI).href}'
      . ($css ? 'var l=d.createElement("link");l.rel="stylesheet";l.href=u("site.css");l.setAttribute("data-custom-code","");d.head.appendChild(l);' : '')
      . ($js ? 'var s=d.createElement("script");s.src=u("site.js");s.setAttribute("data-custom-code","");d.head.appendChild(s);' : '')
      . '})();</script>';
  }

  /**
   * Implements operation customCodeGet.
   *
   * What the editor opens with: both parts as saved, when they were saved, the size a part is held to, and the
   * address that opens the site with the code left off.
   *
   * @param object $ctx
   * @return array  ['css', 'js', 'updated', 'maxBytes', 'off']
   */
  public function customCodeGet($ctx) {
    $code = $this->saved($ctx);
    return ['css' => $code['css'], 'js' => $code['js'], 'updated' => $code['updated'], 'maxBytes' => self::MAX_BYTES, 'off' => $ctx->site['url'] . '?custom-code=off'];
  }

  /**
   * Implements operation customCodeSave.
   *
   * Saves both parts and writes the two files. The engine has already checked the fresh sign-in check this
   * operation names; a part that is not text, or is too big, refuses the whole save and changes nothing.
   *
   * @param object $ctx
   * @param array $req  $req['body']: ['css' => ['enabled', 'code'], 'js' => ['enabled', 'code']]
   * @return array  ['css', 'js', 'updated'], or 422 with why
   */
  public function customCodeSave($ctx, $req) {
    $body = is_array($req['body'] ?? null) ? $req['body'] : [];
    $next = ['updated' => (int) $ctx->now()];
    foreach (self::PARTS as $part) {
      $checked = $this->partOf($part, $body[$part] ?? null);
      if (isset($checked['error'])) return ['status' => 422, 'body' => ['error' => $checked['error']]];
      $next[$part] = $checked['value'];
    }
    $ctx->storage->write('code', $next);
    $this->writeFiles($ctx, $next);
    return ['css' => $next['css'], 'js' => $next['js'], 'updated' => $next['updated']];
  }

  /**
   * Implements hook render.before.head.
   *
   * Adds the loader when a part is on and has something in it. The loader reads ?custom-code=off and leaves both
   * files out for that tab, so the site's owner can always get back in.
   *
   * @param object $ctx  $ctx->subject: the render context (site, page, head, ...)
   * @return array|null  the context with the loader in head, or nothing when no part loads
   */
  public function renderBeforeHead($ctx) {
    $code = $this->saved($ctx);
    $css = $this->loads($code['css']);
    $js = $this->loads($code['js']);
    if (!$css && !$js) return null;
    $out = $ctx->subject;
    $out['head'][] = self::loader($css, $js, $code['updated']);
    return $out;
  }

  /**
   * Implements hook rebuild.after.
   *
   * Writes the two files again from what is saved, so a rebuilt site serves what the editor shows.
   *
   * @param object $ctx
   */
  public function rebuildAfter($ctx) {
    if ($ctx->site) $this->writeFiles($ctx, $this->saved($ctx));
  }

  /**
   * Implements hook plugin.after.enable.
   *
   * Turning the plugin off removes its files; turning it back on writes them again from what is still saved.
   *
   * @param object $ctx
   */
  public function pluginAfterEnable($ctx) {
    if ($ctx->site) $this->writeFiles($ctx, $this->saved($ctx));
  }
}
