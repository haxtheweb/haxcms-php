// Compare sites: the logic, free of ctx. Mirrored in src/php/Plugin.php; output must match.

export const MAX_SITES = 10;
const PAGE_SIZE = 50;
const PAGE_SIZES = [25, 50, 100, 200];
// under this share of pages in common, two sites are probably not versions of each other
const RELATED_SHARE = 0.25;
const MATCHED_BY = { slug: "Address", id: "Page ID", title: "Title (a guess)" };

const count = (n, one, many) => `${n} ${n === 1 ? one : many}`;
const day = (iso) => iso.slice(0, 10);
export const labelOf = (s) => (s.title === s.name ? s.name : `${s.title} (${s.name})`);

/** The chosen sites' names: known ones only, each once, at most MAX_SITES. */
export function chosen(value, known) {
  const names = [];
  for (const n of String(value || "").split(",")) {
    const name = n.trim();
    if (name !== "" && known.includes(name) && !names.includes(name)) names.push(name);
  }
  return names.slice(0, MAX_SITES);
}

/**
 * Pair the pages of two sites: by address first, then by page id (a page whose address changed), then by title where
 * the title is used once on each side, which is a guess and is labelled as one. Each page is paired at most once.
 * Returns [{ a, b, by }]; a or b is null for a page only the other site has.
 */
export function pairPages(pagesA, pagesB) {
  const found = new Map();
  const taken = new Set();
  for (const by of ["slug", "id", "title"]) {
    const index = new Map();
    const usesB = new Map();
    for (const p of pagesB) if (p[by] !== null) usesB.set(p[by], (usesB.get(p[by]) || 0) + 1);
    for (const p of pagesB) if (p[by] !== null && !taken.has(p) && !index.has(p[by])) index.set(p[by], p);
    const usesA = new Map();
    for (const p of pagesA) if (p[by] !== null) usesA.set(p[by], (usesA.get(p[by]) || 0) + 1);
    for (const p of pagesA) {
      if (found.has(p) || p[by] === null) continue;
      if (by === "title" && (usesA.get(p[by]) !== 1 || usesB.get(p[by]) !== 1)) continue;
      const match = index.get(p[by]);
      if (!match || taken.has(match)) continue;
      found.set(p, { b: match, by });
      taken.add(match);
    }
  }
  const pairs = outlineOrder(pagesA).map((a) => (found.has(a) ? { a, ...found.get(a) } : { a, b: null, by: null }));
  for (const b of outlineOrder(pagesB)) if (!taken.has(b)) pairs.push({ a: null, b, by: null });
  return pairs;
}

/** Pages as the site's menu orders them: each parent before its children. A page whose parent is missing comes last. */
export function outlineOrder(pages) {
  const children = new Map();
  pages.forEach((p, i) => {
    const key = p.parent === null ? "" : p.parent;
    if (!children.has(key)) children.set(key, []);
    children.get(key).push({ p, i });
  });
  for (const list of children.values()) list.sort((x, y) => x.p.order - y.p.order || x.i - y.i);
  const out = [];
  const seen = new Set();
  const stack = [...(children.get("") || [])].reverse();
  while (stack.length) {
    const { p } = stack.pop();
    if (seen.has(p)) continue;
    seen.add(p);
    out.push(p);
    stack.push(...[...(children.get(p.id) || [])].reverse());
  }
  for (const p of pages) if (!seen.has(p)) out.push(p);
  return out;
}

/** Page HTML without what differs only because of where the site lives: the address of either site's files folder. */
export function comparable(html, siteA, siteB) {
  let out = String(html).replaceAll("\r\n", "\n");
  for (const s of [siteA, siteB]) for (const base of [s.url, s.path]) if (base) out = out.replaceAll(`${base}files/`, "files/");
  return out.trim();
}

/** What sets each chosen site apart from the others. */
export function facts(sites) {
  const shared = new Map(sites.map((s) => [s, new Set()]));
  for (let i = 0; i < sites.length; i++) {
    for (let j = i + 1; j < sites.length; j++) {
      for (const pair of pairPages(sites[i].pages, sites[j].pages)) {
        if (!pair.a || !pair.b) continue;
        shared.get(sites[i]).add(pair.a);
        shared.get(sites[j]).add(pair.b);
      }
    }
  }
  return sites.map((s) => {
    const edits = s.pages.map((p) => p.updated).filter((t) => t !== null).sort();
    return {
      site: s,
      newestEdit: edits.length ? edits[edits.length - 1] : null,
      editedSince: s.created === null ? null : edits.filter((t) => t > s.created).length,
      onlyHere: s.pages.length - shared.get(s).size,
    };
  });
}

/** The one entry with the highest value, or null when there is a tie for it or nothing to compare. */
function leader(list, value) {
  let best = null;
  let tied = false;
  for (const f of list) {
    const v = value(f);
    if (v === null || v === 0) continue;
    if (best === null || v > value(best)) { best = f; tied = false; }
    else if (v === value(best)) tied = true;
  }
  return tied ? null : best;
}

/**
 * Which site is likely canonical, with the reasons. Two signals decide: the newest page edit, and pages no other site
 * has. A site's own created and updated dates do not: copying a site sets both to now, and a settings change moves
 * updated. When the two signals point at different sites it says so and names neither.
 */
export function suggestion(list) {
  const newest = leader(list, (f) => f.newestEdit);
  const most = leader(list, (f) => f.onlyHere);
  const has = (f) => `${count(f.onlyHere, "page", "pages")} no other site here has`;
  const idle = (except) => list.filter((f) => f !== except && f.editedSince === 0).map((f) => ` ${labelOf(f.site)} has had no page edited since it was created.`).join("");
  if (newest && most && newest !== most) {
    return { level: "warning", text: `No clear canonical site. ${labelOf(newest.site)} has the newest page edit (${day(newest.newestEdit)}), but ${labelOf(most.site)} has ${has(most)}.` };
  }
  const best = newest || most;
  if (best) {
    const why = [...(newest ? [`the newest page edit (${day(newest.newestEdit)})`] : []), ...(most ? [has(most)] : [])].join(" and ");
    return { level: "success", text: `Likely canonical: ${labelOf(best.site)}. It has ${why}.${idle(best)}` };
  }
  const dated = list.filter((f) => f.site.created !== null).sort((x, y) => (x.site.created < y.site.created ? -1 : x.site.created > y.site.created ? 1 : 0));
  if (dated.length === list.length && dated[0].site.created !== dated[1].site.created) {
    return { level: "info", text: `No site here has newer page edits or more pages of its own than the rest. ${labelOf(dated[0].site)} was created first (${day(dated[0].site.created)}), so it is likely the original.` };
  }
  return { level: "info", text: "Nothing here says which site is canonical: none has newer page edits or more pages of its own than the rest." };
}

/** What differs between the two versions of a paired page, in words; content is compared by the caller. */
export function differences(pair, counterpart, contentChanged) {
  const { a, b } = pair;
  const out = [];
  if (a.title !== b.title) out.push("Title");
  if (a.slug !== b.slug) out.push("Address");
  if ((a.parent === null ? null : counterpart.get(a.parent) || "") !== b.parent) out.push("Moved");
  if (a.published !== b.published) out.push("Published");
  if (contentChanged) out.push("Content");
  return out;
}

export const keyOf = (pair) => `${pair.a ? pair.a.id : ""}|${pair.b ? pair.b.id : ""}`;

/** The table rows, one per pair. */
export function rowsOf(pairs, changed, labelA, labelB) {
  const counterpart = new Map(pairs.filter((x) => x.a && x.b).map((x) => [x.a.id, x.b.id]));
  return pairs.map((pair) => {
    const p = pair.a || pair.b;
    const diffs = pair.a && pair.b ? differences(pair, counterpart, changed.has(pair)) : [];
    const status = !pair.b ? `Only in ${labelA}` : !pair.a ? `Only in ${labelB}` : diffs.length ? "Changed" : "Same";
    return {
      key: keyOf(pair),
      kind: !pair.b ? "onlyA" : !pair.a ? "onlyB" : diffs.length ? "changed" : "same",
      cells: {
        page: pair.a && pair.b && pair.a.title !== pair.b.title ? `${pair.a.title} / ${pair.b.title}` : p.title,
        address: p.slug || "",
        status,
        differences: diffs.join(", "),
        matchedBy: pair.by ? MATCHED_BY[pair.by] : "",
        updatedA: pair.a ? pair.a.updated : null,
        updatedB: pair.b ? pair.b.updated : null,
      },
    };
  });
}

/** Whether two sites have too little in common to be versions of each other. */
export function unrelated(pairs, siteA, siteB) {
  const smaller = Math.min(siteA.pages.length, siteB.pages.length);
  return smaller > 0 && pairs.filter((x) => x.a && x.b).length / smaller < RELATED_SHARE;
}

export function paging(q, total) {
  const wanted = Number(q.pageSize);
  const pageSize = Number.isInteger(wanted) && wanted >= 1 ? Math.min(wanted, 200) : PAGE_SIZE;
  const last = Math.max(1, Math.ceil(total / pageSize));
  const asked = Number(q.page);
  return { page: Number.isInteger(asked) && asked >= 1 ? Math.min(asked, last) : 1, pageSize, total, pageSizes: PAGE_SIZES };
}
