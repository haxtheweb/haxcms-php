// The words of a plugin's elements in the reader's language. Each element keeps its English in its own code, so it works
// with none of this; the other languages are files beside it: locales/<element>.<language>.json, with the same keys.
// The same file in every plugin that has front-end text (tests/check-locales.mjs keeps the copies alike).
//
// An element built on HAX's I18NMixin passes LOCALES when it registers: the site's list of translated elements only
// covers the HAX build, so without it the site never asks a plugin for its files. A plain element calls words().
export const LOCALES = "af am ar az be bg bn bs ca co cs cy da de el eo es et eu fa fi fo fr fy ga gl gn gu ha haw he hi hr hu hy id ig is it ja jv ka kk km kn ko ku ky lb lo lt lv mi mk ml mn mr ms mt my nb ne nl no ny om pa pl pnb ps pt qu ro ru sd si sk sl sn so sq sr sv sw ta te tg th tk tl tr tt uk ur uz vi wuu xh yi yo zh zu".split(" ");

// other codes for a language here (HAX's language registry)
const ALIASES = { iw: "he", in: "id", jw: "jv", nn: "nb", fil: "tl", ji: "yi" };

/** The code whose file a language reads (fr-CA reads fr), or "" for English and for a language with no file. */
export function localeOf(language) {
  const base = String(language || "").toLowerCase().split(/[-_]/)[0];
  const code = ALIASES[base] || base;
  return LOCALES.includes(code) ? code : "";
}

/** The page's language; the browser's when the page does not say. */
export function pageLanguage() {
  const { body, documentElement } = globalThis.document;
  return (body && body.lang) || documentElement.lang || globalThis.navigator.language || "en";
}

const loaded = new Map();
/**
 * An element's words: its English with every word the language has laid over it.
 * @param {string} element   the name its files start with
 * @param {object} english   its words, by key
 * @param {string} [language]
 * @returns {object|Promise<object>}  the English itself, at once, when there is nothing to load; a promise otherwise. A
 *                                    file that cannot be had leaves the English.
 */
export function words(element, english, language = pageLanguage()) {
  const code = localeOf(language);
  if (!code) return english;
  const url = new URL(`./locales/${element}.${code}.json`, import.meta.url).href;
  if (!loaded.has(url)) {
    loaded.set(url, globalThis.fetch(url).then((r) => (r.ok ? r.json() : {})).catch(() => ({})));
  }
  return loaded.get(url).then((theirs) => {
    const all = { ...english };
    Object.keys(english).forEach((k) => { if (typeof theirs[k] === "string" && theirs[k] !== "") all[k] = theirs[k]; });
    return all;
  });
}

/** "Hello {name}" with its values put in. */
export function fill(text, values) {
  return String(text).replace(/\{(\w+)\}/g, (all, key) => (key in values ? String(values[key]) : all));
}
