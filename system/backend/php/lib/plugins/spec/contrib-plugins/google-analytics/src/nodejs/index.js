// Google Analytics (Node). Mirrored in src/php/Plugin.php.
// Consent goes through core's one consent store (HaxConsent, spec/08): the choice lives in
// localStorage["hax-consent"] under this plugin's id as the service name, changes arrive as
// `hax-consent-changed`, and core's hax-consent-gate element asks the visitor.
const ID = /^(G-[A-Z0-9]{4,}|UA-\d{4,}-\d+)$/;
const SERVICE = "google-analytics";

/**
 * The consent-gated loader for one validated measurement id. Same bytes as the PHP runtime.
 *
 * @param {string} id  a measurement id that passed ID
 * @returns {string}  a script tag
 */
function loader(id) {
  return (
    `<script>(function(){var id="${id}",s="${SERVICE}",on=false;` +
    `globalThis.dataLayer=globalThis.dataLayer||[];function gtag(){dataLayer.push(arguments);}` +
    `function choice(){try{var c=JSON.parse(localStorage.getItem("hax-consent")||"{}");return(c&&c[s])||null;}catch(e){return null;}}` +
    `function go(){if(on)return;on=true;globalThis["ga-disable-"+id]=false;gtag("js",new Date());gtag("config",id);` +
    `var t=document.createElement("script");t.async=true;t.src="https://www.googletagmanager.com/gtag/js?id="+id;document.head.appendChild(t);}` +
    `addEventListener("hax-consent-changed",function(e){if(!e.detail||e.detail.service!==s)return;` +
    `globalThis["ga-disable-"+id]=e.detail.value!=="allow";if(e.detail.value==="allow")go();});` +
    `if(choice()==="allow")go();})();</script>`
  );
}

/** Puts core's consent bar on the page for a visitor who has not chosen yet. Same bytes as the PHP runtime. */
const ASK =
  `<script>(function(){var s="${SERVICE}";` +
  `try{var c=JSON.parse(localStorage.getItem("hax-consent")||"{}");if(c&&c[s])return;}catch(e){}` +
  `function ask(){if(document.querySelector('hax-consent-gate[variant="bar"]'))return;` +
  `var b=document.createElement("hax-consent-gate");b.setAttribute("variant","bar");b.setAttribute("service",s);document.body.prepend(b);}` +
  `if(document.body)ask();else addEventListener("DOMContentLoaded",ask);})();</script>`;

export default {
  hooks: {
    /**
     * Implements hook config.before.save.
     *
     * Refuses a measurement id that is not G-XXXXXXXXXX or UA-XXXXX-Y, and trims it before it is stored. It sees only
     * this plugin's own config (no `config` filter in plugin.yaml).
     *
     * @param {object} ctx  ctx.subject: { plugin, scope, siteId, values } as submitted; ctx.previous: the stored values.
     * @returns {Promise<object>}  the subject with the trimmed id, or a veto.
     */
    "config.before.save": async (ctx) => {
      const id = String(ctx.subject.values.measurementId || "").trim();
      if (id && !ID.test(id)) return ctx.veto(`"${id}" is not a Google Analytics measurement id (G-XXXXXXXXXX or UA-XXXXX-Y)`);
      return { ...ctx.subject, values: { ...ctx.subject.values, measurementId: id } };
    },

    /**
     * Implements hook render.before.head.
     *
     * Adds a loader with the site's measurement id baked in that loads gtag only once core's consent store
     * (HaxConsent) says "allow" for google-analytics, starts when the visitor allows it later, and stops measuring
     * when the choice is withdrawn.
     *
     * @param {object} ctx  ctx.subject: the render context ({ site, page, head, ... }); ctx.settings.measurementId.
     * @returns {Promise<object|undefined>}  the context with the loader in head, or nothing when no valid id is set.
     */
    "render.before.head": async (ctx) => {
      const id = ctx.settings.measurementId;
      if (!id || !ID.test(id)) return;
      ctx.subject.head.push(loader(id));
      return ctx.subject;
    },

    /**
     * Implements hook render.after.body.
     *
     * Asks the visitor with core's hax-consent-gate bar (service google-analytics), only when this visitor has not
     * chosen yet and a valid measurement id is set.
     *
     * @param {object} ctx  ctx.subject: the render context ({ body: { start, end }, ... }); ctx.settings.measurementId.
     * @returns {Promise<object|undefined>}  the context with the ask at the end of the body, or nothing.
     */
    "render.after.body": async (ctx) => {
      const id = ctx.settings.measurementId;
      if (!id || !ID.test(id)) return;
      ctx.subject.body.end.push(ASK);
      return ctx.subject;
    },
  },
};
