<?php
// Google Analytics (PHP). Mirrors src/nodejs/index.js.
// Consent goes through core's one consent store (HaxConsent, spec/08): the choice lives in
// localStorage["hax-consent"] under this plugin's id as the service name, changes arrive as
// `hax-consent-changed`, and core's hax-consent-gate element asks the visitor.
class GoogleAnalyticsPlugin {
  const ID = '/^(G-[A-Z0-9]{4,}|UA-\d{4,}-\d+)$/';
  const SERVICE = 'google-analytics';

  /**
   * The consent-gated loader for one validated measurement id. Same bytes as the Node runtime.
   *
   * @param string $id  a measurement id that passed ID
   * @return string  a script tag
   */
  private static function loader($id) {
    return '<script>(function(){var id="' . $id . '",s="' . self::SERVICE . '",on=false;'
      . 'globalThis.dataLayer=globalThis.dataLayer||[];function gtag(){dataLayer.push(arguments);}'
      . 'function choice(){try{var c=JSON.parse(localStorage.getItem("hax-consent")||"{}");return(c&&c[s])||null;}catch(e){return null;}}'
      . 'function go(){if(on)return;on=true;globalThis["ga-disable-"+id]=false;gtag("js",new Date());gtag("config",id);'
      . 'var t=document.createElement("script");t.async=true;t.src="https://www.googletagmanager.com/gtag/js?id="+id;document.head.appendChild(t);}'
      . 'addEventListener("hax-consent-changed",function(e){if(!e.detail||e.detail.service!==s)return;'
      . 'globalThis["ga-disable-"+id]=e.detail.value!=="allow";if(e.detail.value==="allow")go();});'
      . 'if(choice()==="allow")go();})();</script>';
  }

  /** Puts core's consent bar on the page for a visitor who has not chosen yet. Same bytes as the Node runtime. */
  private static function ask() {
    return '<script>(function(){var s="' . self::SERVICE . '";'
      . 'try{var c=JSON.parse(localStorage.getItem("hax-consent")||"{}");if(c&&c[s])return;}catch(e){}'
      . 'function ask(){if(document.querySelector(\'hax-consent-gate[variant="bar"]\'))return;'
      . 'var b=document.createElement("hax-consent-gate");b.setAttribute("variant","bar");b.setAttribute("service",s);document.body.prepend(b);}'
      . 'if(document.body)ask();else addEventListener("DOMContentLoaded",ask);})();</script>';
  }

  /**
   * Implements hook config.before.save.
   *
   * Refuses a measurement id that is not G-XXXXXXXXXX or UA-XXXXX-Y, and trims it before it is stored. It sees only
   * this plugin's own config (no `config` filter in plugin.yaml).
   *
   * @param object $ctx  subject: [plugin, scope, siteId, values] as submitted; previous: the stored values.
   * @return array  the subject with the trimmed id, or a veto.
   */
  public function configBeforeSave($ctx) {
    $id = trim((string) ($ctx->subject['values']['measurementId'] ?? ''));
    if ($id !== '' && !preg_match(self::ID, $id)) { return $ctx->veto("\"$id\" is not a Google Analytics measurement id (G-XXXXXXXXXX or UA-XXXXX-Y)"); }
    $out = $ctx->subject;
    $out['values']['measurementId'] = $id;
    return $out;
  }

  /**
   * Implements hook render.before.head.
   *
   * Adds a loader with the site's measurement id baked in that loads gtag only once core's consent store
   * (HaxConsent) says "allow" for google-analytics, starts when the visitor allows it later, and stops measuring
   * when the choice is withdrawn.
   *
   * @param object $ctx  subject: the render context (site, page, head, ...); settings: measurementId.
   * @return array|null  the context with the loader in head, or null when no valid id is set.
   */
  public function renderBeforeHead($ctx) {
    $id = $ctx->settings['measurementId'] ?? '';
    if (!$id || !preg_match(self::ID, $id)) { return null; }
    $out = $ctx->subject;
    $out['head'][] = self::loader($id);
    return $out;
  }

  /**
   * Implements hook render.after.body.
   *
   * Asks the visitor with core's hax-consent-gate bar (service google-analytics), only when this visitor has not
   * chosen yet and a valid measurement id is set.
   *
   * @param object $ctx  subject: the render context (body: [start, end], ...); settings: measurementId.
   * @return array|null  the context with the ask at the end of the body, or null.
   */
  public function renderAfterBody($ctx) {
    $id = $ctx->settings['measurementId'] ?? '';
    if (!$id || !preg_match(self::ID, $id)) { return null; }
    $out = $ctx->subject;
    $out['body']['end'][] = self::ask();
    return $out;
  }
}
