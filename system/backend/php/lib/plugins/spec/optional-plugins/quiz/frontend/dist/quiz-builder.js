/**
 * Copyright 2026 The Pennsylvania State University
 * @license Apache-2.0, see LICENSE for full text.
 */
import { LOCALES, fill } from "./words.js";
// a quiz is a form that is graded: its screen is the one forms has, by its address on a site (spec/07, Authoring)
import { FormsBuilder, HaxUiAdminIcons, html, nothing } from "../../forms/assets/forms-builder.js";
import("./quiz-form.js").catch((e) => console.warn("quiz-builder: the preview did not load", e));

const ENGLISH = {
  results: "Results",
  confirmResultsOf: "Delete every result {email} has, in every quiz? This cannot be undone.",
  listHint: "To filter or download results, open Who passed in Views.",
  needAnswers: "Questions without a correct answer: {count}.",
  typeAll: "Select all that apply",
  typeTrueFalse: "True or false",
  rightAnswer: "Correct answer",
  points: "Points",
  note: "Note",
  passMark: "Passing score (%)",
  triesAllowed: "Attempts allowed",
  triesHint: "Leave empty for no limit.",
  showTries: "Show which attempt this is",
  validDays: "A pass lasts (days)",
  validHint: "A change also counts for people who already passed.",
  shuffle: "Shuffle questions",
  opens: "Opens",
  closes: "Closes",
  afterwards: "Show after the quiz",
  yourAnswer: "Your answer",
  correct: "Correct",
  incorrect: "Incorrect",
  showPassed: "Tell people who already passed",
  passed: "Passed",
  notPassed: "Not passed",
  expired: "Expired",
  goodUntil: "Good until {date}",
  score: "Score: {score}",
  attemptCount: "attempt {count}",
  yes: "True",
  no: "False",
};
const STATUS = { Passed: "passed", "Not passed": "notPassed", Expired: "expired" };
const PICKED = ["radio", "checkboxes"];

/** A time as the field for one writes it, in this browser's time zone, and back. */
const toField = (iso) => { if (!iso) return ""; const d = new Date(iso); return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 16); };
const fromField = (value) => { const d = new Date(value || ""); return Number.isNaN(d.getTime()) ? "" : d.toISOString(); };

/**
 * `quiz-builder`
 * The quiz plugin's screen (spec/07 7.1a): every quiz, a builder with a live preview, and who took them. It is the screen
 * forms has, with what a quiz adds: correct answers, a passing score and what people see afterwards.
 * @element quiz-builder
 */
export class QuizBuilder extends FormsBuilder {
  static get tag() {
    return "quiz-builder";
  }

  static get block() {
    return { tag: "quiz-form", attribute: "quiz" };
  }

  static get edited() {
    return ["title", "description", "fields", "from", "passMark", "tries", "showTries", "validDays", "shuffle", "opens", "closes", "open", "showOwn", "showRight", "showNotes", "showCorrect", "showPassed", "submitLabel", "passText", "failText"];
  }

  static get types() {
    return { radio: "typeRadio", checkboxes: "typeAll", truefalse: "typeTrueFalse", number: "typeNumber" };
  }

  static get operations() {
    return { list: "quizList", get: "quizGet", create: "quizCreate", update: "quizUpdate", copy: "quizCopy", delete: "quizDelete", sent: "quizResults", deleteSent: "quizResultsDelete" };
  }

  static get words() {
    return ENGLISH;
  }

  static get wordFiles() {
    return { namespace: "quiz", localesPath: new URL("./locales", import.meta.url).href, locales: LOCALES };
  }

  static get instead() {
    return { submissions: "results", confirmPerson: "confirmResultsOf" };
  }

  // ---- the server ----
  /** The screen calls what it edits a form. */
  async _call(what, asking) {
    const { quizzes, quiz, ...said } = await super._call(what, asking);
    if (quizzes) return { ...said, forms: quizzes.map((q) => ({ ...q, submissions: q.results })) };
    return quiz ? { ...said, form: quiz, ...(what === "sent" ? { questions: [] } : {}) } : said;
  }

  // ---- changing a quiz ----
  _blank() {
    return { title: "", description: "", fields: [], from: this._knowsVisitors ? "signed-in" : "anonymous", passMark: 75, tries: 0, showTries: true, validDays: 0, shuffle: false, opens: "", closes: "", open: true, showOwn: true, showRight: false, showNotes: false, showCorrect: false, showPassed: true, submitLabel: "", passText: "", failText: "" };
  }

  _blankQuestion() {
    return { type: "radio", label: "", help: "", points: 1, options: [], right: "", note: "" };
  }

  _changeQuestion(at, values) {
    // an answer to another kind of question is no answer to this one
    super._changeQuestion(at, values.type ? { ...values, right: values.type === "checkboxes" ? [] : "" } : values);
  }

  _optionsOf(q) {
    return [...new Set((q.options || []).map((o) => o.trim()).filter(Boolean))];
  }

  /** The correct answer that still counts: one whose choice was reworded is no longer one. */
  _rightOf(q) {
    if (q.type === "checkboxes") return this._optionsOf(q).filter((o) => (Array.isArray(q.right) ? q.right : []).includes(o));
    return q.type === "radio" && !this._optionsOf(q).includes(q.right) ? "" : (q.right ?? "");
  }

  get _unanswered() {
    return this._form.fields.filter((q) => { const right = this._rightOf(q); return Array.isArray(right) ? !right.length : right === ""; }).length;
  }

  get _draft() {
    const quiz = this._form;
    const tidy = (q, i) => ({ name: q.name || `new${i}`, type: q.type, label: q.label, help: q.help, points: q.points, ...(PICKED.includes(q.type) ? { options: this._optionsOf(q) } : {}) });
    return { ...quiz, title: quiz.title || this.t.untitled, fields: quiz.fields.map(tidy).filter((q) => q.label.trim() !== "") };
  }

  // ---- drawing ----
  _renderRight(q, at, name) {
    const more = { wide: true, required: true, name };
    const right = this._rightOf(q);
    const pick = (value) => { if (JSON.stringify(value ?? "") !== JSON.stringify(right)) this._changeQuestion(at, { right: value ?? "" }); };
    if (q.type === "number") return this._field("number", this.t.rightAnswer, right, (v) => pick(v === null || v === undefined ? "" : v), more);
    if (q.type === "truefalse") return this._field("select", this.t.rightAnswer, right, pick, { ...more, options: [{ value: "", text: "" }, { value: "true", text: this.t.yes }, { value: "false", text: this.t.no }] });
    const options = this._optionsOf(q).map((o) => ({ value: o, text: o }));
    if (!options.length) return nothing;
    if (q.type === "checkboxes") return this._field("checkbox", this.t.rightAnswer, right, (v) => pick(this._optionsOf(q).filter((o) => (Array.isArray(v) ? v : []).includes(o))), { ...more, options });
    return this._field("select", this.t.rightAnswer, right, pick, { ...more, options: [{ value: "", text: "" }, ...options] });
  }

  _renderDetails(q, at, name) {
    return html`${PICKED.includes(q.type) ? this._field("textarea", this.t.choices, (q.options || []).join("\n"), (value) => this._changeQuestion(at, { options: String(value || "").split("\n") }), { wide: true, required: true, name }) : nothing}
      ${this._renderRight(q, at, name)}
      ${this._field("number", this.t.points, q.points ?? 1, (points) => points && this._changeQuestion(at, { points: Number(points) }), { min: 1, max: 100, name })}
      ${this._field("text", this.t.help, q.help || "", (help) => this._changeQuestion(at, { help: help || "" }), { wide: true, name })}
      ${this._field("textarea", this.t.note, q.note || "", (note) => this._changeQuestion(at, { note: note || "" }), { wide: true, name })}`;
  }

  _renderFrom(quiz) {
    const count = this._unanswered;
    return html`${this._field("select", this.t.from, quiz.from, (from) => from && this._set({ from }), { options: [...(this._knowsVisitors || quiz.from === "signed-in" ? [{ value: "signed-in", text: this.t.fromSignedIn }] : []), { value: "anonymous", text: this.t.fromAnonymous }] })}
      ${count ? html`<p class="notice" role="status">${fill(this.t.needAnswers, { count })}</p>` : nothing}`;
  }

  _renderSettings(quiz) {
    const check = (key, label = this.t[key]) => this._field("checkbox", label, quiz[key] === true, (on) => this._set({ [key]: on === true }));
    const words = (type, key, label = this.t[key]) => this._field(type, label, quiz[key], (value) => this._set({ [key]: value || "" }));
    const when = (key) => this._field("datetime-local", this.t[key], toField(quiz[key]), (value) => toField(quiz[key]) !== (value || "") && this._set({ [key]: fromField(value) }));
    const named = quiz.from === "signed-in";
    return html`
      ${this._field("number", this.t.passMark, quiz.passMark, (v) => v !== "" && v !== null && v !== undefined && this._set({ passMark: Number(v) }), { min: 0, max: 100 })}
      ${named
        ? html`${this._field("number", this.t.triesAllowed, quiz.tries || "", (v) => this._set({ tries: Number(v) || 0 }), { min: 1, max: 100 })}
            <p class="muted">${this.t.triesHint}</p>
            ${quiz.tries ? check("showTries") : nothing}
            ${this._field("number", this.t.validDays, quiz.validDays || "", (v) => this._set({ validDays: Number(v) || 0 }), { min: 1, max: 3650 })}
            <p class="muted">${this.t.triesHint} ${this.t.validHint}</p>`
        : nothing}
      ${check("shuffle")} ${when("opens")} ${when("closes")}
      ${this._field("checkbox", this.t.closed, quiz.open === false, (closed) => this._set({ open: closed !== true }))}
      ${words("text", "submitLabel")}
      <div class="group" role="group" aria-labelledby="afterwards">
        <h5 id="afterwards">${this.t.afterwards}</h5>
        ${check("showOwn", this.t.yourAnswer)} ${check("showRight", `${this.t.correct} / ${this.t.incorrect}`)} ${check("showNotes", this.t.note)} ${check("showCorrect", this.t.rightAnswer)}
        ${words("textarea", "passText", `${this.t.confirmation}: ${this.t.passed}`)} ${words("textarea", "failText", `${this.t.confirmation}: ${this.t.notPassed}`)}
      </div>
      ${named ? check("showPassed") : nothing}
    `;
  }

  _renderPreview() {
    return html`<quiz-form .preview="${this._draft}"></quiz-form>`;
  }

  // ---- who took it ----
  get _sentNote() {
    return `${this.t.privateNote}. ${this.t.listHint}`;
  }

  _renderSentTools() {
    return nothing;
  }

  _renderSubmission(s) {
    const day = (iso) => new Date(iso).toLocaleDateString(this.lang || globalThis.document.documentElement.lang || undefined, { dateStyle: "medium" });
    return html`<li>
      <simple-fields-field class="hax-ui-simple-field" type="checkbox" label="${fill(this.t.selectOne, { title: s.name })}" .value="${this._picked.includes(s.id)}" @value-changed="${(e) => this._pick(s.id, e.detail.value === true)}"></simple-fields-field>
      <div class="what">
        <strong>${s.name}</strong>
        ${s.account !== s.name ? html`<span>${s.account}</span>` : nothing}
        <div>${this.t[STATUS[s.status]]}${s.passedAt ? ` · ${day(s.passedAt)}` : ""}${s.until ? ` · ${fill(this.t.goodUntil, { date: day(s.until) })}` : ""}</div>
        <div class="muted">${fill(this.t.score, { score: `${s.score}%` })} · ${fill(this.t.attemptCount, { count: s.tries })} · <time datetime="${s.at}">${this._when(s.at)}</time></div>
      </div>
      <div class="actions">${this._button(HaxUiAdminIcons.delete, this.t.deletePerson, () => { this._confirm = `person ${s.id}`; }, { kind: "danger", name: s.name })}</div>
      ${this._confirm === `person ${s.id}` ? this._ask(fill(this._w("confirmPerson"), { email: s.name }), this.t.delete, () => this._deleteSent({ account: s.account })) : nothing}
    </li>`;
  }
}

if (!globalThis.customElements.get(QuizBuilder.tag)) globalThis.customElements.define(QuizBuilder.tag, QuizBuilder);
