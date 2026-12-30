// Where a plugin puts something on every page of a HAXcms site. The site's front end draws each page itself: it replaces
// what the server put in the page with the page's own content, on the first view and again on every page change, so
// markup added to the content on the server is gone a moment later. This watches the site's store and calls back each
// time a page's content is in place.
//
// Nothing here is saved: the editor reads a page's content from the site's store, never from the drawn page.
const POLL_MS = 200;
const GIVE_UP_MS = 60000;

const storeOf = () => {
  const cms = globalThis.HAXCMS && globalThis.HAXCMS.instance;
  return (cms && cms.store) || null;
};

/**
 * @param {(page: { id: string, item: object, theme: HTMLElement }) => void} onPage
 * @returns {() => void}  stop watching
 */
export function watchPages(onPage) {
  let theme = null;
  let stopped = false;
  let queued = false;
  const started = Date.now();
  const observer = new MutationObserver(() => queue());

  function check() {
    queued = false;
    const store = storeOf();
    if (stopped || !store || !store.themeElement) return;
    if (store.themeElement !== theme) {
      theme = store.themeElement;
      observer.disconnect();
      observer.observe(theme, { childList: true });
    }
    // the page being edited is the editor's
    if (store.editMode || !store.activeId || !theme.childElementCount) return;
    const item = store.activeItem;
    if (item && item.id === store.activeId) onPage({ id: item.id, item, theme });
  }
  function queue() {
    if (queued || stopped) return;
    queued = true;
    globalThis.requestAnimationFrame(check);
  }
  const timer = globalThis.setInterval(() => {
    queue();
    if (theme || Date.now() - started > GIVE_UP_MS) globalThis.clearInterval(timer);
  }, POLL_MS);
  // a theme change puts a new theme element in place, and it announces the page again
  globalThis.addEventListener("haxcms-active-item-changed", queue);
  queue();
  return () => {
    stopped = true;
    observer.disconnect();
    globalThis.clearInterval(timer);
    globalThis.removeEventListener("haxcms-active-item-changed", queue);
  };
}
