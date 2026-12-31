#!/usr/bin/env node
// What a plugin says about itself, by the keys its translations use (spec/07, Plugin text in other languages). English
// is in the plugin's own files; this reads it out, so the validator can refuse a key that names no text, and
// tests/check-locales.mjs can tell when English changed and its translations did not.
// Usage: node scripts/plugin-text.mjs [plugin folders...]          print each plugin's text
//        node scripts/plugin-text.mjs [plugin folders...] --write  write the English lists translators work from:
//          registries/locales/en.json and, for a block with settings, frontend/dist/locales/<tag>.haxProperties.en.json
import { existsSync, mkdirSync, readFileSync, readdirSync, writeFileSync } from "node:fs";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { parse } from "yaml";

const readAny = (f) => (f.endsWith(".json") ? JSON.parse(readFileSync(f, "utf8")) : parse(readFileSync(f, "utf8")));
const registry = (dir, name) => {
  const folder = join(dir, "registries", name);
  return existsSync(folder) ? readdirSync(folder).filter((n) => /\.(ya?ml|json)$/.test(n)).sort().map((n) => readAny(join(folder, n))) : [];
};

// the fields people read; anything else (ids, icons, a card's field names) is data
const TEXT = new Set(["title", "description", "label", "summary", "staticFallback", "placeholder", "text", "confirm", "done", "group"]);
// fields whose own keys are values and whose texts are what each is called
const CHOICES = new Set(["options"]);
// a list's items: what to show from each row, by field name
const DATA = new Set(["card"]);

/** Every text in `value`: { key: text }. A list's items go by their `property`, else by number. */
function textsOf(value, prefix, out = {}) {
  if (Array.isArray(value)) {
    value.forEach((item, at) => textsOf(item, `${prefix}.${(item && typeof item === "object" && item.property) || at}`, out));
  } else if (value && typeof value === "object") {
    for (const [name, child] of Object.entries(value)) {
      const key = `${prefix}.${name}`;
      if (DATA.has(name)) continue;
      if (typeof child === "string") {
        if (TEXT.has(name) && child !== "") out[key] = child;
      } else if (CHOICES.has(name) && child && !Array.isArray(child)) {
        for (const [choice, text] of Object.entries(child)) if (typeof text === "string" && text !== "") out[`${key}.${choice}`] = text;
      } else textsOf(child, key, out);
    }
  }
  return out;
}

/** The keys of a plugin's registries/locales files and their English. */
export function pluginText(dir) {
  const m = readAny(join(dir, "plugin.yaml"));
  const out = {};
  const { title, description, staticFallback, enableOptions, schedules } = m;
  textsOf({ title, description, staticFallback, enableOptions, schedules }, "plugin", out);
  for (const [name, text] of Object.entries(m.mailText || {})) out[`mail.${name}`] = text;
  if (m.settings && existsSync(join(dir, m.settings))) textsOf(readAny(join(dir, m.settings)).configure || [], "settings", out);
  if (m.admin && existsSync(join(dir, m.admin))) textsOf({ panel: readAny(join(dir, m.admin)).panel }, "admin", out);
  for (const c of registry(dir, "dashboard")) textsOf(c, `dashboard.${c.id}`, out);
  for (const c of registry(dir, "cli")) textsOf(c, `cli.${c.command}`, out);
  for (const d of registry(dir, "merlin")) {
    const id = d.option && d.option.value && d.option.value.machineName;
    if (id) textsOf(d, `merlin.${id}`, out);
  }
  return out;
}

const settingsText = (fields) =>
  fields
    .map((field, at) => {
      const { property, attribute, slot, title, description, options, properties } = field;
      const out = {};
      if (title) out.title = title;
      if (description) out.description = description;
      if (options && !Array.isArray(options)) {
        // a language's own name for itself is right in every language
        const named = Object.entries(options).filter(([value, text]) => typeof text === "string" && !text.endsWith(` - ${value}`));
        if (named.length) out.options = Object.fromEntries(named);
      }
      if (Array.isArray(properties)) out.properties = settingsText(properties);
      if (!Object.keys(out).length) return null;
      // which field it is, for the editor to match
      return { ...(property ? { property } : attribute ? { attribute } : slot !== undefined ? { slot } : { at }), ...out };
    })
    .filter(Boolean);

/** A plugin's blocks and what the editor shows about each: { tag: { gizmo, settings } }, only the text. */
export function blockText(dir) {
  const out = {};
  for (const e of registry(dir, "elements")) {
    if (e.role !== "block" || !e.haxProperties) continue;
    const { gizmo = {}, settings = {} } = readAny(join(dir, e.haxProperties));
    const groups = Object.entries(settings).filter(([name, fields]) => ["configure", "advanced"].includes(name) && Array.isArray(fields) && fields.length);
    out[e.tag] = {
      gizmo: Object.fromEntries(["title", "description"].filter((k) => gizmo[k]).map((k) => [k, gizmo[k]])),
      settings: Object.fromEntries(groups.map(([name, fields]) => [name, settingsText(fields)])),
    };
  }
  return out;
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const args = process.argv.slice(2);
  const all = join(dirname(fileURLToPath(import.meta.url)), "../optional-plugins");
  const named = args.filter((a) => !a.startsWith("--"));
  for (const dir of named.length ? named : readdirSync(all).sort().map((n) => join(all, n))) {
    const lists = { "registries/locales/en.json": pluginText(dir) };
    for (const [tag, text] of Object.entries(blockText(dir))) lists[`frontend/dist/locales/${tag}.haxProperties.en.json`] = text;
    for (const [name, list] of Object.entries(lists)) {
      const json = `${JSON.stringify(list, null, 2)}\n`;
      if (args.includes("--write")) {
        mkdirSync(dirname(join(dir, name)), { recursive: true });
        writeFileSync(join(dir, name), json);
      } else console.log(`${join(dir, name)}\n${json}`);
    }
  }
}
