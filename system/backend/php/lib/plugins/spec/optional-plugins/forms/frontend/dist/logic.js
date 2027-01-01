/**
 * Copyright 2026 The Pennsylvania State University
 * @license Apache-2.0, see LICENSE for full text.
 */
// Which questions of a form are asked, and what its calculations come to. The block, the builder and the Node backend use
// this file; src/php/Plugin.php says the same in PHP, and the cases hold the two to the same answers.
// Security (formulas): a formula is read by the small grammar below and never run as code.

/** Entries of a form that ask nothing. */
export const SILENT = ["step", "calculation"];
/** What can be asked of an earlier answer, by its type. */
export const TESTS = {
  text: ["is", "not", "filled", "empty"],
  email: ["is", "not", "filled", "empty"],
  textarea: ["is", "not", "filled", "empty"],
  date: ["is", "not", "filled", "empty"],
  select: ["is", "not", "filled", "empty"],
  radio: ["is", "not", "filled", "empty"],
  checkbox: ["is"],
  number: ["is", "not", "above", "below", "filled", "empty"],
  calculation: ["is", "not", "above", "below", "filled", "empty"],
};
/** What a formula can count with. */
export const COUNTED = ["number", "checkbox", "select", "radio", "calculation"];

const NUMBER = /^-?\d{1,12}(\.\d{1,6})?$/;
const TOKEN = /\s*(?:(\d{1,12}(?:\.\d{1,6})?)|\{(f[1-9]\d{0,3})\}|(min|max|round)(?=\s*\()|([-+*/(),]))\s*/y;
const MOST = 1e15;

const words = (v) => (typeof v === "string" || typeof v === "number" ? String(v).trim() : "");
const numberIn = (v) => (NUMBER.test(words(v)) ? Number(words(v)) : null);
/** Rounded half away from zero; the little on top is for decimals a computer can't hold exactly, such as 1.005. */
function rounded(n, places) {
  const by = 10 ** places;
  const r = Math.floor(Math.abs(n) * by + 0.5 + 1e-9) / by;
  return n < 0 && r !== 0 ? -r : r;
}

/**
 * What a formula comes to: + - * / ( ) min() max() round(), numbers, and {f1} for the answer to a question.
 * @param {string} formula
 * @param {function(string): number} get  the number a question counts as
 * @returns {number|null|undefined}  null when there is no answer (something divided by nothing); undefined when it can't be read
 */
export function reckon(formula, get) {
  const tokens = [];
  TOKEN.lastIndex = 0;
  for (let at = 0; at < formula.length; at = TOKEN.lastIndex) {
    const m = TOKEN.exec(formula);
    if (!m) return undefined;
    tokens.push(m[1] !== undefined ? { n: Number(m[1]) } : m[2] ? { q: m[2] } : m[3] ? { fn: m[3] } : { is: m[4] });
  }
  let i = 0;
  let wrong = false;
  let none = false;
  const next = (is) => !!tokens[i] && tokens[i].is === is && !!++i;
  const held = (n) => { if (!Number.isFinite(n)) { none = true; return 0; } return n; };
  const sum = () => {
    let n = product();
    for (;;) {
      if (next("+")) n = held(n + product());
      else if (next("-")) n = held(n - product());
      else return n;
    }
  };
  const product = () => {
    let n = part();
    for (;;) {
      if (next("*")) n = held(n * part());
      else if (next("/")) {
        const by = part();
        if (by === 0) none = true;
        else n = held(n / by);
      } else return n;
    }
  };
  const part = () => {
    if (next("-")) return -part();
    const t = tokens[i++];
    if (t && t.n !== undefined) return t.n;
    if (t && t.q) return get(t.q);
    if (t && t.is === "(") {
      const n = sum();
      if (!next(")")) wrong = true;
      return n;
    }
    if (t && t.fn && next("(")) {
      const given = [sum()];
      while (t.fn !== "round" && next(",")) given.push(sum());
      if (!next(")")) wrong = true;
      return t.fn === "min" ? Math.min(...given) : t.fn === "max" ? Math.max(...given) : rounded(given[0], 0);
    }
    wrong = true;
    return 0;
  };
  const n = sum();
  if (wrong || i < tokens.length) return undefined;
  return none || Math.abs(n) >= MOST ? null : n;
}

/** The number an answer counts as in a formula: a checked box is 1, a choice is what its maker said, no answer is 0. */
function counts(field, value) {
  if (!field || value === undefined) return 0;
  if (field.type === "checkbox") return value === true ? 1 : 0;
  const at = field.options && field.worth ? field.options.indexOf(words(value)) : -1;
  return (at >= 0 && typeof field.worth[at] === "number" ? field.worth[at] : numberIn(value)) || 0;
}

/** Whether one rule holds. `value` is undefined for a question that was not answered or not asked. */
function holds({ test, value: wanted }, field, value) {
  if (!field) return false;
  if (field.type === "checkbox") return (value === true) === (wanted === "true");
  const given = words(value);
  if (test === "filled" || test === "empty") return (given !== "") === (test === "filled");
  const n = numberIn(given);
  const w = numberIn(wanted);
  const counted = ["number", "calculation"].includes(field.type) && n !== null && w !== null;
  if (test === "above" || test === "below") return counted && (test === "above" ? n > w : n < w);
  const same = given !== "" && (counted ? n === w : given.toLowerCase() === words(wanted).toLowerCase());
  return same === (test === "is");
}

/** Whether an entry is shown: all, or any, of its rules hold. A rule can be a group of rules with a match of its own. */
function met({ match, rules = [] } = {}, byName, values) {
  const held = (r) => (r.rules ? met(r, byName, values) : holds(r, byName.get(r.field), values[r.field]));
  return !rules.length || (match === "any" ? rules.some(held) : rules.every(held));
}

/**
 * Go through a form the way a person does, from the top: each rule and formula sees only the answers before it that were
 * asked for. A page that is not shown takes its questions with it.
 * @param {Array<object>} fields
 * @param {function(object): *} read  the answer to a question that is asked, or undefined
 * @returns {{ asked: Array<object>, values: object }}  the entries shown, and the answers to them with each calculation
 */
export function walk(fields, read) {
  const byName = new Map();
  const values = {};
  const asked = [];
  let open = true;
  for (const f of fields) {
    byName.set(f.name, f);
    const shown = met(f.showWhen, byName, values);
    if (f.type === "step") open = shown;
    if (!shown || !open) continue;
    asked.push(f);
    if (f.type === "step") continue;
    let value;
    if (f.type === "calculation") {
      const n = reckon(f.formula || "", (name) => counts(byName.get(name), values[name]));
      value = typeof n === "number" ? rounded(n, f.decimals ?? 2) : undefined;
    } else value = read(f);
    if (value !== undefined) values[f.name] = value;
  }
  return { asked, values };
}
