// <quick-poll-mount>: one per document, placed by render.after.body. It gives each poll on the page the address that
// counts its votes; a poll that already names one keeps it.
import { watchPages } from "./page-watch.js";

class QuickPollMount extends HTMLElement {
  connectedCallback() {
    const route = this.getAttribute("route") || "";
    this._stop = watchPages(({ id, theme }) => {
      if (route === "") return;
      theme.querySelectorAll("quick-poll:not([endpoint])").forEach((poll) => {
        poll.setAttribute("endpoint", `${route}?pageId=${encodeURIComponent(id)}`);
      });
    });
  }

  disconnectedCallback() {
    if (this._stop) this._stop();
  }
}

if (!globalThis.customElements.get("quick-poll-mount")) globalThis.customElements.define("quick-poll-mount", QuickPollMount);
