// <glossary-mount>: one per document, placed by render.after.body with the site's terms. On each page it wraps the first
// appearance of every term in core's <vocab-term>, by the same rule as the server's render.after.content: never inside
// a link, heading, code or another term. Only the drawn page changes; the editor reads content from the site's store.
import { watchPages } from "./page-watch.js";

const SKIP = "a, h1, h2, h3, h4, h5, h6, code, pre, vocab-term, script, style, textarea, button, [contenteditable]";
const escapeRx = (s) => s.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");

// scripts written without spaces: a term there has other letters right beside it
const UNSPACED = /[\p{Script=Han}\p{Script=Hiragana}\p{Script=Katakana}\p{Script=Thai}\p{Script=Lao}\p{Script=Khmer}\p{Script=Myanmar}]/u;

/** a name as a whole word; \b only knows Latin letters, so what is beside it is checked instead */
function wordRx(name) {
  const letters = [...name];
  const before = UNSPACED.test(letters[0]) ? "" : "(?<![\\p{L}\\p{N}_])";
  const after = UNSPACED.test(letters[letters.length - 1]) ? "" : "(?![\\p{L}\\p{N}_])";
  return new RegExp(before + escapeRx(name) + after, "iu");
}

/**
 * Explain the terms in `root`, each once.
 * @param {HTMLElement} root
 * @param {{ names: string[], definition: string }[]} terms
 * @returns {number}  how many were explained
 */
export function explain(root, terms) {
  const done = new Set(Array.from(root.querySelectorAll("vocab-term"), (el) => el.getAttribute("information")));
  // the longest name first, so "web page" is not taken by "web"
  const names = terms.flatMap((t) => t.names.filter(Boolean).map((name) => ({ name, definition: t.definition, rx: wordRx(name) }))).sort((a, b) => b.name.length - a.name.length);
  let count = 0;
  for (const { definition, rx } of names) {
    if (done.has(definition)) continue;
    const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, (node) => (node.parentElement && !node.parentElement.closest(SKIP) ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_REJECT));
    while (walker.nextNode()) {
      const found = rx.exec(walker.currentNode.data);
      if (!found) continue;
      const word = walker.currentNode.splitText(found.index);
      word.splitText(found[0].length);
      const el = document.createElement("vocab-term");
      el.setAttribute("term", found[0]);
      el.setAttribute("information", definition);
      el.setAttribute("popover-mode", "");
      word.replaceWith(el);
      el.append(word);
      done.add(definition);
      count++;
      break;
    }
  }
  return count;
}

class GlossaryMount extends HTMLElement {
  connectedCallback() {
    let terms = [];
    try { terms = JSON.parse(this.getAttribute("data-terms")) || []; } catch (e) { terms = []; }
    this._stop = watchPages(({ theme }) => explain(theme, terms));
  }

  disconnectedCallback() {
    if (this._stop) this._stop();
  }
}

if (!globalThis.customElements.get("glossary-mount")) globalThis.customElements.define("glossary-mount", GlossaryMount);
