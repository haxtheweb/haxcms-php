/**
 * Copyright 2026 cjh6976-prog, Brandon Park, The Pennsylvania State University
 * @license Apache-2.0, see LICENSE for full text.
 *
 * Custom CSS and JavaScript (mirrors src/php/Plugin.php). Invariants:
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

/** The most one part may hold, in bytes of UTF-8. Same number as the PHP runtime. */
export const MAX_BYTES = 262144;

/** The two files, by part. Same paths as the PHP runtime. */
export const FILES = { css: "custom-code/site.css", js: "custom-code/site.js" };

const PARTS = ["css", "js"];
const EMPTY = { css: { enabled: false, code: "" }, js: { enabled: false, code: "" }, updated: 0 };

/**
 * One part as it is kept: a switch and text with \n line ends, or why it is refused.
 *
 * @param {string} part  css or js
 * @param {*} given  what a save sent for it
 * @returns {{value?: {enabled: boolean, code: string}, error?: string}}
 */
function partOf(part, given) {
  if (!given || typeof given !== "object" || Array.isArray(given)) return { error: `${part} is missing` };
  if (typeof given.enabled !== "boolean") return { error: `${part}.enabled is true or false` };
  if (typeof given.code !== "string") return { error: `${part}.code is text` };
  const code = given.code.replace(/\r\n?/g, "\n");
  // text only: no control characters but tab and line end, and no lone surrogate (it is not UTF-8)
  if (/[\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f]/.test(code) || !code.isWellFormed()) return { error: `${part}.code holds characters that are not text` };
  if (Buffer.byteLength(code, "utf8") > MAX_BYTES) return { error: `${part}.code is over ${MAX_BYTES} bytes` };
  return { value: { enabled: given.enabled, code } };
}

/**
 * What is saved, in the shape every reader of it expects, whatever the store holds.
 *
 * @param {object} ctx
 * @returns {Promise<{css: object, js: object, updated: number}>}
 */
async function saved(ctx) {
  const kept = await ctx.storage.read("code");
  const out = { ...EMPTY };
  for (const part of PARTS) {
    const checked = partOf(part, kept && kept[part]);
    out[part] = checked.value || EMPTY[part];
  }
  out.updated = kept && Number.isSafeInteger(kept.updated) && kept.updated > 0 ? kept.updated : 0;
  return out;
}

/** Whether pages load a part: it is on and holds more than spaces, tabs and line ends. */
const loads = (part) => part.enabled && /[^ \t\n]/.test(part.code);

/**
 * Writes the two files from what is saved. A part that is off or empty is an empty file, so nothing stale is served.
 *
 * @param {object} ctx
 * @param {object} code  from saved()
 */
async function writeFiles(ctx, code) {
  for (const part of PARTS) {
    const content = loads(code[part]) ? code[part].code : "";
    if ((await ctx.files.readManaged(FILES[part])) !== content) await ctx.files.writeManaged(FILES[part], content);
  }
}

/**
 * The loader for the parts that are on. Same bytes as the PHP runtime. Only `css`, `js` and `version` vary, and none
 * of them is text a person typed.
 *
 * @param {boolean} css  whether the CSS file is loaded
 * @param {boolean} js  whether the JavaScript file is loaded
 * @param {number} version  when it was saved, so a browser asks for the new files after a save
 * @returns {string}  a script tag
 */
export function loader(css, js, version) {
  return (
    `<script data-custom-code>(function(){var k="hax-custom-code-off",d=document,q=new URLSearchParams(location.search).get("custom-code"),off=q==="off";` +
    `try{if(q==="off")sessionStorage.setItem(k,"1");if(q==="on")sessionStorage.removeItem(k);off=q!=="on"&&(off||sessionStorage.getItem(k)==="1");}catch(e){}` +
    `if(off){d.documentElement.setAttribute("data-custom-code","off");return;}` +
    `function u(f){return new URL("custom-code/"+f+"?v=${Math.trunc(Number(version)) || 0}",d.baseURI).href}` +
    (css ? `var l=d.createElement("link");l.rel="stylesheet";l.href=u("site.css");l.setAttribute("data-custom-code","");d.head.appendChild(l);` : "") +
    (js ? `var s=d.createElement("script");s.src=u("site.js");s.setAttribute("data-custom-code","");d.head.appendChild(s);` : "") +
    `})();</script>`
  );
}

export default {
  operations: {
    /**
     * Implements operation customCodeGet.
     *
     * What the editor opens with: both parts as saved, when they were saved, the size a part is held to, and the
     * address that opens the site with the code left off. It is relative to the site the editor is open on: a site
     * needs no Domain for it, and one that has a Domain is opened where the person is signed in.
     *
     * @param {object} ctx
     * @returns {Promise<object>}  { css, js, updated, maxBytes, off }
     */
    async customCodeGet(ctx) {
      const code = await saved(ctx);
      return { css: code.css, js: code.js, updated: code.updated, maxBytes: MAX_BYTES, off: "?custom-code=off" };
    },

    /**
     * Implements operation customCodeSave.
     *
     * Saves both parts and writes the two files. The engine has already checked the fresh sign-in check this
     * operation names; a part that is not text, or is too big, refuses the whole save and changes nothing.
     *
     * @param {object} ctx
     * @param {object} req  req.body: { css: { enabled, code }, js: { enabled, code } }
     * @returns {Promise<object>}  { css, js, updated }, or 422 with why
     */
    async customCodeSave(ctx, req) {
      const body = req.body && typeof req.body === "object" ? req.body : {};
      const next = { updated: Math.trunc(ctx.now()) };
      for (const part of PARTS) {
        const checked = partOf(part, body[part]);
        if (checked.error) return { status: 422, body: { error: checked.error } };
        next[part] = checked.value;
      }
      await ctx.storage.write("code", next);
      await writeFiles(ctx, next);
      return { css: next.css, js: next.js, updated: next.updated };
    },
  },

  hooks: {
    /**
     * Implements hook render.before.head.
     *
     * Adds the loader when a part is on and has something in it. The loader reads ?custom-code=off and leaves both
     * files out for that tab, so the site's owner can always get back in.
     *
     * @param {object} ctx  ctx.subject: the render context ({ site, page, head, ... })
     * @returns {Promise<object|undefined>}  the context with the loader in head, or nothing when no part loads
     */
    "render.before.head": async (ctx) => {
      const code = await saved(ctx);
      const css = loads(code.css);
      const js = loads(code.js);
      if (!css && !js) return undefined;
      ctx.subject.head.push(loader(css, js, code.updated));
      return ctx.subject;
    },

    /**
     * Implements hook rebuild.after.
     *
     * Writes the two files again from what is saved, so a rebuilt site serves what the editor shows.
     *
     * @param {object} ctx
     */
    "rebuild.after": async (ctx) => {
      if (ctx.site) await writeFiles(ctx, await saved(ctx));
    },

    /**
     * Implements hook plugin.after.enable.
     *
     * Turning the plugin off removes its files; turning it back on writes them again from what is still saved.
     *
     * @param {object} ctx
     */
    "plugin.after.enable": async (ctx) => {
      if (ctx.site) await writeFiles(ctx, await saved(ctx));
    },
  },
};
