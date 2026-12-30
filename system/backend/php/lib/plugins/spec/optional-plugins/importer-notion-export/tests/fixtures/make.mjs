// Writes this folder's Notion exports: `node make.mjs`. Everyone and everything in them is made up. They are laid out as
// Notion lays its own out; a real export holds a workspace's own pages and people, so none is ever kept here.
import { deflateRawSync, crc32 } from "node:zlib";
import { writeFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const here = dirname(fileURLToPath(import.meta.url));
/** A zip of { path: Buffer | string }, the same bytes each time. */
const zip = (entries) => {
  const parts = [];
  const central = [];
  let at = 0;
  for (const [path, body] of Object.entries(entries)) {
    const name = Buffer.from(path, "utf8");
    const raw = Buffer.from(body);
    const data = path.endsWith(".zip") ? raw : deflateRawSync(raw, { level: 9 });
    const h = Buffer.alloc(26);
    h.writeUInt16LE(20, 0); h.writeUInt16LE(0x800, 2); h.writeUInt16LE(path.endsWith(".zip") ? 0 : 8, 4); h.writeUInt32LE(0x58210000, 6);
    h.writeUInt32LE(crc32(raw), 10); h.writeUInt32LE(data.length, 14); h.writeUInt32LE(raw.length, 18); h.writeUInt16LE(name.length, 22);
    parts.push(Buffer.from("PK\x03\x04", "latin1"), h, name, data);
    const c = Buffer.alloc(14);
    c.writeUInt32LE(at, 10);
    central.push(Buffer.from("PK\x01\x02\x14\x00", "latin1"), h, c, name);
    at += 30 + name.length + data.length;
  }
  const dir = Buffer.concat(central);
  const end = Buffer.alloc(18);
  end.writeUInt16LE(Object.keys(entries).length, 4); end.writeUInt16LE(Object.keys(entries).length, 6); end.writeUInt32LE(dir.length, 8); end.writeUInt32LE(at, 12);
  return Buffer.concat([...parts, dir, Buffer.from("PK\x05\x06", "latin1"), end]);
};

const id = (n) => `${String(n).padStart(2, "0")}c5eca1b8b802a90d8d891c7e62cd5`.padStart(32, "0");
const dashed = (n) => id(n).replace(/^(.{8})(.{4})(.{4})(.{4})(.{12})$/, "$1-$2-$3-$4-$5");
const url = (path) => path.split("/").map(encodeURIComponent).join("/");
/** An address in the page at `from`, as the export writes it: from that page's own folder. */
const rel = (from, to) => { const a = from.split("/").slice(0, -1); const b = to.split("/"); while (a.length && a[0] === b[0]) { a.shift(); b.shift(); } return url([...a.map(() => ".."), ...b].join("/")).replace(/%2E/g, "."); };
const PNG = Buffer.from("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==", "base64");
const wrap = (html) => `<div style="display:contents" dir="auto">${html}</div>`;
const page = (n, title, body, header = "") => `<html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"/><title>${title}</title><style>\n.callout { border-radius: 3px; }\n</style></head><body><article id="${dashed(n)}" class="page sans"><header>${header.startsWith("<img") ? header.slice(0, header.indexOf(">") + 1) : ""}<h1 class="page-title" dir="auto">${title}</h1><p class="page-description" dir="auto"></p>${header.startsWith("<img") ? header.slice(header.indexOf(">") + 1) : header}</header><div class="page-body">${body}</div></article><span class="sans" style="font-size:14px;padding-top:2em"></span></body></html>`;
const li = (kind, text, rest = "", start = 1) => (kind === "numbered" ? `<ol type="1" class="numbered-list" start="${start}"><li>${text}${rest}</li></ol>` : `<ul class="bulleted-list"><li style="list-style-type:disc">${text}${rest}</li></ul>`);
const todo = (on, text, rest = "") => `<ul class="to-do-list"><li><div class="checkbox checkbox-${on ? "on" : "off"}"></div> <span class="to-do-children-${on ? "checked" : "unchecked"}">${text}</span><div class="indented">${rest}</div></li></ul>`;
const tex = (t) => `<span class="katex"><span class="katex-mathml"><math xmlns="http://www.w3.org/1998/Math/MathML"><semantics><mrow><mi>x</mi></mrow><annotation encoding="application/x-tex">${t}</annotation></semantics></math></span><span class="katex-html" aria-hidden="true"><span class="base">x</span></span></span>`;
const prop = (type, name, value) => `<tr class="property-row property-row-${type}"><th><span class="icon property-icon"><img src="https://www.notion.so/icons/list_gray.svg" style="width:14px;height:14px"/></span>${name}</th><td>${value}</td></tr>`;
const chip = (t) => `<span class="selected-value select-value-color-blue">${t}</span>`;

// ---- garden.zip: a workspace exported as HTML, in two parts ----
const G = `Garden handbook ${id(1)}`;
const plants = `${G}/Plants ${id(4)}`;
const garden = {
  [`${G}.html`]: page(1, "Garden handbook", [
    `<p class="">Everything we <strong>know</strong> about the garden. Start with <a href="${rel(`${G}.html`, `${G}/Watering ${id(2)}.html`)}">Watering</a>.</p>`,
    `<figure class="block-color-gray_background callout" style="white-space:pre-wrap;display:flex"><div style="font-size:1.5em"><span class="icon">🌱</span></div><div style="width:100%"><p>Boots on.</p>${li("bulleted", "Gloves too")}</div></figure>`,
    `<figure class="link-to-page"><a href="${rel(`${G}.html`, `${G}/Watering ${id(2)}.html`)}"><span class="icon">💧</span>Watering</a></figure>`,
    `<figure class="link-to-page"><a href="${rel(`${G}.html`, `${G}/Blocks ${id(3)}.html`)}">Blocks</a></figure>`,
    `<div id="${dashed(4)}" class="collection-content"><h4 class="collection-title">Plants</h4><div class="collection-content-wrapper"><table class="collection-content"><thead><tr><th><span class="icon property-icon"></span>Name</th><th>Kind</th></tr></thead><tbody><tr id="${dashed(5)}"><td class="cell-title"><a href="${rel(`${G}.html`, `${plants}/Bean ${id(5)}.html`)}">Bean</a></td><td>${chip("Climber")}${chip("Annual")}</td></tr><tr id="${dashed(6)}"><td class="cell-title"><a href="${rel(`${G}.html`, `${plants}/Sage ${id(6)}.html`)}">Sage</a></td><td>${chip("Herb")}</td></tr></tbody></table></div></div>`,
    `<div class="discussion"><p>Sam Student: is this still right?</p></div><div class="page-comments"><p>Ada: yes, sam@students.example</p></div>`,
  ].map(wrap).join(""), `<img class="page-cover-image" src="${rel(`${G}.html`, `${G}/cover photo.png`)}" style="object-position:center 50%"/>`).replace('<p class="page-description" dir="auto"></p>', '<p class="page-description" dir="auto">How we keep it growing.</p>'),
  [`${G}/cover photo.png`]: PNG,
  [`${G}/Watering ${id(2)}.html`]: page(2, "Watering", [
    `<h2 class="">When</h2>`,
    li("numbered", "Morning"), li("numbered", "Evening", li("bulleted", "never at noon"), 2),
    `<h3>How much</h3>`,
    `<p>About <span class="notion-text-equation-token"><style>@import url('https://cdn.example/katex.css')</style><span></span><span>${tex("a_1 &lt; b^2")}</span></span> litres.</p>`,
    `<figure class="equation"><div class="equation-container"><span class="katex-display">${tex("v = \\frac{l}{t}")}</span></div></figure>`,
    `<figure class="image"><a href="${rel(`${G}/W.html`, `${G}/Watering ${id(2)}/can.png`)}"><img style="width:480px" src="${rel(`${G}/W.html`, `${G}/Watering ${id(2)}/can.png`)}"/></a><figcaption>Our <em>old</em> can</figcaption></figure>`,
    `<figure class="image"><a href="${rel(`${G}/W.html`, `${G}/Watering ${id(2)}/can.png`)}"><img src="${rel(`${G}/W.html`, `${G}/Watering ${id(2)}/can.png`)}"/></a></figure>`,
    `<figure><div class="source"><a href="${rel(`${G}/W.html`, `${G}/Watering ${id(2)}/rain.mp3`)}">rain.mp3</a></div></figure>`,
    `<figure><div class="source"><a href="${rel(`${G}/W.html`, `${G}/Watering ${id(2)}/50%25 plan.pdf`)}">50% plan.pdf</a></div></figure>`,
    `<figure><div class="source"><a href="${rel(`${G}/W.html`, `${G}/Watering ${id(2)}/pump.exe`)}">pump.exe</a></div></figure>`,
    `<figure><div class="source"><a href="https://www.youtube.com/watch?v=abcDEF12345">https://www.youtube.com/watch?v=abcDEF12345</a></div></figure>`,
    `<p>Gone: <a href="${rel(`${G}/W.html`, `${G}/Lost ${id(90)}.html`)}">a lost page</a>, <a href="https://www.notion.so/Else-${id(91)}">one elsewhere</a>, <a href="https://www.notion.so/Blocks-${id(3)}?pvs=4#x">one that is here</a>.</p>`,
  ].map(wrap).join("")),
  [`${G}/Watering ${id(2)}/can.png`]: PNG,
  [`${G}/Watering ${id(2)}/rain.mp3`]: "ID3 made up",
  [`${G}/Watering ${id(2)}/50%25 plan.pdf`]: "%PDF made up",
  [`${G}/Watering ${id(2)}/pump.exe`]: "MZ made up",
};
const more = {
  [`${G}/Blocks ${id(3)}.html`]: page(3, "Blocks &amp; bits", [
    `<nav class="table_of_contents"><div class="table_of_contents-item"><a class="table_of_contents-link" href="#x">One</a></div></nav>`,
    `<h1 id="x">One</h1>`,
    `<p>Line one<br/>line two<div class="indented"><p>Set in.</p></div></p>`,
    todo(true, "Dig"), todo(false, "Sow <strong>beans</strong>", todo(true, "soak them")),
    `<ul class="toggle"><li><details open=""><summary>Why &quot;soak&quot;?</summary>${wrap("<p>They wake up.</p>")}</details></li></ul>`,
    `<details open=""><summary style="font-weight:600;font-size:1.5em;line-height:1.3;margin:0">Two</summary><div class="indented"><p>Under two.</p></div></details>`,
    `<div class="column-list">${wrap(`<div style="width:66.6%" class="column">${wrap("<p>Wide.</p><p>Still wide.</p>")}</div>`)}${wrap(`<div style="width:33.3%" class="column"><p>Narrow.</p></div>`)}</div>`,
    `<blockquote>Said once</blockquote><hr/>`,
    `<table class="simple-table"><thead class="simple-table-header">${wrap("<tr><th>Bed</th><th>Rows</th></tr>")}</thead><tbody><tr><th class="simple-table-header">A</th><td>4</td></tr></tbody></table>`,
    `<script src="https://cdn.example/prism.js"></script><pre class="code code-wrap"><code class="language-JavaScript" style="white-space:pre-wrap">if (a &lt; b) {\n  grow();\n}</code></pre>`,
    `<figure><a href="https://example.com/soil" class="bookmark source"><div class="bookmark-info"><div class="bookmark-text"><div class="bookmark-title">Soil</div><div class="bookmark-description">All about it.</div></div><div class="bookmark-href"><img src="https://example.com/i.png" class="icon bookmark-icon"/>https://example.com/soil</div></div></a><figcaption>Read this</figcaption></figure>`,
    `<p><mark class="highlight-red">Red</mark>, <mark class="highlight-yellow_background">marked</mark>, <span style="border-bottom:0.05em solid">under</span>, <del>out</del>, <code>a &lt; b</code>, <time>@June 21, 2026</time> <span class="user">@Ada</span></p>`,
    `<p onclick="alert(1)">Plain<img src="x" onerror="alert(1)"><iframe src="javascript:alert(1)"></iframe></p><a href="javascript:alert(1)">run</a>`,
  ].map(wrap).join("")),
  [`${plants}.csv`]: "\ufeffName,Kind\r\nBean,\"Climber, Annual\"\r\nSage,Herb\r\n",
  [`${plants}_all.csv`]: "\ufeffName,Kind,Sown,Photo,Goes with\r\nBean,\"Climber, Annual\",\"March 1, 2024\",,\r\nSage,Herb,,,\r\n",
  [`${plants}/Bean ${id(5)}.html`]: page(5, "Bean", "<p>Tall.</p>", `<table class="properties"><tbody>${prop("multi_select", "Tags", chip("tall") + chip("green"))}${prop("select", "Kind", chip("Climber"))}${prop("checkbox", "Edible", '<div class="checkbox checkbox-on"></div>')}${prop("date", "Sown", "<time>@March 1, 2024</time>")}${prop("relation", "Goes with", `<a href="${rel(`${plants}/B.html`, `${plants}/Sage ${id(6)}.html`)}"><span class="icon">🌿</span>Sage</a><a href="${rel(`${plants}/B.html`, `${plants}/Sage ${id(6)}.html`)}">Sage</a>`)}${prop("created_time", "Created", "<time>@January 2, 2024 3:04 PM</time>")}${prop("last_edited_time", "Edited", "<time>@February 3, 2024 12:30 AM</time>")}${prop("created_by", "Made by", '<span class="user"><span class="user-icon">S</span>Sam Student</span>')}${prop("text", "Notes", "")}</tbody></table>`),
  [`${plants}/Sage ${id(6)}.html`]: page(6, "Sage", ""),
};
const E = "Export-0f0f0f0f-1111-2222-3333-444444444444";
const under = (dir, entries) => Object.fromEntries(Object.entries(entries).map(([k, v]) => [`${dir}/${k}`, v]));
const out = {};
out["garden.zip"] = zip({ [`${E}-Part-2.zip`]: zip(under(E, more)), [`${E}-Part-1.zip`]: zip({ ...under(E, garden), [`${E}/index.html`]: `<ul id="id::${dashed(1)}"></ul>` }) });

// ---- trip.zip: a teamspace exported as Markdown & CSV, unpacked and zipped again on a Mac ----
const T = `Trip ${id(21)}`;
const stops = `${T}/Stops ${id(22)}`;
const costs = `${T}/Costs ${id(23)}`;
const trip = {
  [`${T}.md`]: `# Trip\n\n<aside>\n🧭 **Bring** the *map*.\n\n- and water\n</aside>\n\n# Route\n\n[Stops](${rel(`${T}.md`, `${stops}.csv`)})\n\n[Costs](${rel(`${T}.md`, `${costs}.csv`)})\n\n- [x]  Book train\n- [ ]  Pack\n    - [ ]  boots\n\nIt costs $20 or $30, and $E_k = \\frac{1}{2}mv^2$ holds; \`$a_b$\` is code.\n\n$$\n\\begin{cases}\na_1 \\\\\nb_2\n\\end{cases}\n$$\n\n![The bay at dawn](${rel(`${T}.md`, `${T}/bay.png`)})\n\nThe bay at dawn\n\n![Untitled](${rel(`${T}.md`, `${T}/bay.png`)})\n\n[walk.mp4](${rel(`${T}.md`, `${T}/walk.mp4`)})\n\n[https://youtu.be/abcDEF12345](https://youtu.be/abcDEF12345)\n\n\`\`\`python\nprice = "$5_a$"\n<aside>\n\`\`\`\n\n| Day | Km |\n| --- | --- |\n| 1 | 12 |\n`,
  [`${T}/bay.png`]: PNG,
  [`${T}/walk.mp4`]: "made up",
  [`${T}/notes.csv`]: "not,a,database\n",
  [`${stops}.csv`]: "\ufeffStop,Night\r\nHarbour,1\r\n\"Hill, the high one\",2\r\n",
  [`${stops}_all.csv`]: `\ufeffStop,Night,Next,Files,Site,Tags,Created time,Remark\r\n"Hill, the high one",2,,,,,,\r\nHarbour,1,"Hill, the high one (${url(`${stops}/Hill, the high one ${id(25)}.md`)})",${url(`${stops}/quay.png`)},https://example.com/quay,"sea, old","May 4, 2024 9:05 AM","Two\nlines ""quoted"""\r\n`,
  [`${stops}/quay.png`]: PNG,
  [`${stops}/Harbour ${id(24)}.md`]: `# Harbour\n\nNight: 1\nNext: Hill, the high one (${url(`Hill, the high one ${id(25)}.md`)})\nFiles: ${url(`quay.png`)}\nSite: https://example.com/quay\nTags: sea, old\nCreated time: May 4, 2024 9:05 AM\nRemark: Two\nlines "quoted"\n\n## Sleep\n\nBy the water.\n`,
  [`${stops}/Hill, the high one ${id(25)}.md`]: `# Hill, the high one\n\nNight: 2\n`,
  [`${costs}.csv`]: "\ufeffWhat,Sum\r\nTrain,20\r\n",
  [`${T}/日本 ${id(26)}.md`]: "# 日本\n\nNote: this is text, not a property.\n",
};
out["trip.zip"] = zip({ ...under("Holidays", trip), "Holidays/.DS_Store": "x", [`__MACOSX/Holidays/._${T}.md`]: "x" });

// ---- flat.zip: "Create folders for subpages" off ----
out["flat.zip"] = zip({
  [`Zoo ${id(31)}.md`]: `# Zoo\n\n[Apes](${url(`Apes ${id(32)}.md`)})\n\n[Keepers](${url(`Keepers ${id(33)}.csv`)})\n\nSee [Other](${url(`Other ${id(36)}.md`)}).\n`,
  [`Apes ${id(32)}.md`]: `# Apes\n\nBack to the [Zoo](${url(`Zoo ${id(31)}.md`)}).\n\n[Zoo](${url(`Zoo ${id(31)}.md`)})\n`,
  [`Keepers ${id(33)}.csv`]: "Name,Shift\r\nRobin,Day\r\n",
  [`Robin ${id(34)}.md`]: "# Robin\n\nShift: Day\n\nEarly.\n",
  [`Other ${id(36)}.md`]: "# Other\n",
});
out["not-notion.zip"] = zip({ "readme.md": "# Hello\n", "a.html": "<p>Hi</p>" });
out["pdf-only.zip"] = zip({ [`${E}-Part-1.zip`]: zip({ [`Page ${id(41)}.pdf`]: "%PDF" }) });

for (const [name, body] of Object.entries(out)) writeFileSync(join(here, name), body);
