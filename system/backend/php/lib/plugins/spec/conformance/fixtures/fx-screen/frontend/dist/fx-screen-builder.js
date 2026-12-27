// A plugin's own admin screen; only how it is declared and listed is tested
class FxScreenBuilder extends HTMLElement {
  connectedCallback() {
    const host = this.pluginHost;
    this.textContent = host && host.plugin ? host.plugin.title : "";
  }
}
if (!globalThis.customElements.get("fx-screen-builder")) globalThis.customElements.define("fx-screen-builder", FxScreenBuilder);
