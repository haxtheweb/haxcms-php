// <page-feedback-mount>: one per document, placed by render.after.body. It gives each <page-feedback> block the site's
// settings and the page it is on, and adds the prompt to the end of a page when the site shows it everywhere.
import { watchPages } from "./page-watch.js";

class PageFeedbackMount extends HTMLElement {
  connectedCallback() {
    let site = {};
    try { site = JSON.parse(this.getAttribute("data-config")) || {}; } catch (e) { site = {}; }
    this._stop = watchPages(({ id, item, theme }) => {
      const config = JSON.stringify({ ...site, pageId: id });
      let blocks = Array.from(theme.querySelectorAll("page-feedback"));
      // the page's own content, with the server's prompt or the author's block in it, can land after this one was
      // added: the added one goes, so nobody is asked twice (https://github.com/haxtheweb/issues/issues/3596)
      const added = blocks.filter((el) => el.hasAttribute("data-added"));
      const extra = blocks.length > added.length ? added : added.slice(1);
      extra.forEach((el) => el.remove());
      blocks = blocks.filter((el) => !extra.includes(el));
      const own = (item.metadata && item.metadata.plugins && item.metadata.plugins["page-feedback"]) || {};
      if (!blocks.length && site.everywhere && own.hide !== true) {
        const el = document.createElement("page-feedback");
        el.setAttribute("data-config", config);
        el.setAttribute("data-added", "");
        theme.appendChild(el);
        return;
      }
      blocks.forEach((el) => { if (el.getAttribute("data-config") !== config) el.setAttribute("data-config", config); });
    });
  }

  disconnectedCallback() {
    if (this._stop) this._stop();
  }
}

if (!globalThis.customElements.get("page-feedback-mount")) globalThis.customElements.define("page-feedback-mount", PageFeedbackMount);
