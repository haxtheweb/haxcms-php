// What a plugin's block says it tracks (`xapi` on registries/elements/*.yaml, spec/07 Element roles), in the shape the
// front end reads its own blocks' vocabulary in (webcomponents user-action/lib/xapi-vocabulary.js). The validator
// checks the entry against the schema; an engine drops one that is not usable, so a plugin loaded without the validator
// adds nothing a page would have to doubt. haxcms-php carries the same rules (HAXCMSPluginXapi.php).

/** The verbs HAX sends (user-action/lib/xapi.js XAPI_VERBS). */
export const XAPI_VERBS = ["answered", "attempted", "completed", "experienced", "progressed", "interacted"];

const text = (v) => typeof v === "string" && v.trim() !== "";
const texts = (v) => Array.isArray(v) && v.every(text);

/**
 * The vocabulary entry of one element registry entry, or null when it declares none that can be used. Only the known
 * fields come through, always in this order, so every backend answers the same document.
 */
export function xapiEntry(element) {
  const x = element && element.xapi;
  if (!x || typeof x !== "object" || Array.isArray(x) || element.role !== "block" || !/^[a-z][a-z0-9]*(-[a-z0-9]+)+$/.test(element.tag)) return null;
  if (x.tracks === false) {
    // sends nothing on purpose: a reason, and no statement fields
    if (!text(x.reason) || x.verbs || x.countsTowardCompletion) return null;
    return { tag: element.tag, tracks: false, reason: x.reason.trim(), readingCheckpoint: x.readingCheckpoint === true };
  }
  if (!texts(x.verbs) || !x.verbs.length || !x.verbs.every((v) => XAPI_VERBS.includes(v)) || !text(x.objectType)) return null;
  // counting toward a page being done means saying when it is done
  if (x.countsTowardCompletion === true && !text(x.done)) return null;
  const out = { tag: element.tag, event: "user-engagement", verbs: [...x.verbs], objectType: x.objectType };
  if (text(x.interactionType)) out.interactionType = x.interactionType;
  if (texts(x.definition)) out.definition = [...x.definition];
  if (text(x.response)) out.response = x.response;
  out.result = texts(x.result) ? [...x.result] : [];
  if (texts(x.context)) out.context = [...x.context];
  out.countsTowardCompletion = x.countsTowardCompletion === true;
  if (text(x.done)) out.done = x.done;
  return out;
}
