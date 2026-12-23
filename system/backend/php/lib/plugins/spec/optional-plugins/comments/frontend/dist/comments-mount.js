// <comments-mount>: one per document, placed by render.after.body. It puts <comments-thread> at the end of each page.
import { watchPages } from "./page-watch.js";

class CommentsMount extends HTMLElement {
  connectedCallback() {
    this._stop = watchPages(({ id, item, theme }) => {
      if (theme.querySelector("comments-thread")) return;
      const el = document.createElement("comments-thread");
      el.setAttribute("page-id", id);
      el.setAttribute("page-slug", item.slug || "");
      ["route", "guests", "can-read"].forEach((a) => { if (this.hasAttribute(a)) el.setAttribute(a, this.getAttribute(a)); });
      theme.appendChild(el);
    });
  }

  disconnectedCallback() {
    if (this._stop) this._stop();
  }
}

if (!globalThis.customElements.get("comments-mount")) globalThis.customElements.define("comments-mount", CommentsMount);
