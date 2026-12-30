/**
 * Copyright 2026 The Pennsylvania State University
 * @license Apache-2.0, see LICENSE for full text.
 */
import { LOCALES, fill } from "./words.js";
// a quiz is a form that is graded: its block is the one forms has, by its address on a site (spec/07, Authoring)
import { FormsForm, css, html, nothing, siteApiFetch } from "../../forms/assets/forms-form.js";

const ENGLISH = {
  quiz: "Quiz",
  quizClosed: "This quiz is closed.",
  quizOpens: "This quiz opens {date}.",
  quizNotReady: "This quiz is not ready yet.",
  quizSignIn: "Sign in to take this quiz.",
  practice: "This is for practice. Your result is not kept.",
  attemptOf: "Attempt {used} of {max}",
  noTries: "You have no attempts left.",
  passMark: "Passing score (%)",
  passed: "Passed",
  notPassed: "Not passed",
  expired: "Expired",
  goodUntil: "Good until {date}",
  score: "Score: {score}",
  yourAnswer: "Your answer",
  correct: "Correct",
  incorrect: "Incorrect",
  correctAnswer: "Correct Answer: {answer}",
  tryAgain: "Try again",
  yes: "True",
  no: "False",
};

/**
 * `quiz-form`
 * `A quiz made on the site's Quizzes screen, for people to take.`
 *
 * It asks the site for the quiz by its uuid. The server grades it: this block never knows which answers are right until the
 * server says so, and only for a quiz that is set to show it.
 *
 * ```html
 * <quiz-form quiz="5c1f0a92-7d34-4b8e-a6c5-2e9b1d3f4a60"></quiz-form>
 * ```
 *
 * @fires quiz-form-graded - the server graded it; the detail is the quiz's uuid, whether they passed and the score
 * @element quiz-form
 */
export class QuizForm extends FormsForm {
  static get tag() {
    return "quiz-form";
  }

  static get route() {
    return "x/api/v1/plugins/quiz/quizzes/";
  }

  static get source() {
    return "quiz";
  }

  static get lister() {
    return { plugin: "quiz", operation: "quizList", key: "quizzes" };
  }

  static get words() {
    return ENGLISH;
  }

  static get wordFiles() {
    return { namespace: "quiz", localesPath: new URL("./locales", import.meta.url).href, locales: LOCALES };
  }

  static get instead() {
    return { form: "quiz", closedNow: "quizClosed", signIn: "quizSignIn" };
  }

  static get properties() {
    return {
      ...super.properties,
      /** the uuid of the quiz to show */
      quiz: { type: String },
      _result: { state: true },
    };
  }

  constructor() {
    super();
    this.quiz = "";
    this._result = null;
    this._asked = [];
  }

  willUpdate(changed) {
    if (changed.has("quiz")) this._result = null;
    super.willUpdate(changed);
  }

  // ---- the server ----
  _recordIn({ quiz }) {
    if (quiz && quiz.shuffle) {
      for (let i = quiz.fields.length - 1; i > 0; i--) {
        const at = Math.floor(Math.random() * (i + 1));
        [quiz.fields[i], quiz.fields[at]] = [quiz.fields[at], quiz.fields[i]];
      }
    }
    return quiz;
  }

  /** The person is signed in, or nothing is kept: there is no quiet check to do. */
  _prepare() {
    return { done: Promise.resolve("") };
  }

  async _post() {
    const answer = await siteApiFetch(this._url("answers"), { method: "POST", headers: { Accept: "application/json", "Content-Type": "application/json" }, body: JSON.stringify({ values: this._values }) });
    const said = await answer.json().catch(() => ({}));
    // it closed, changed, or the last attempt was used in another window: show it as it is now
    if (answer.status === 409) await this._load();
    return { status: answer.status, said };
  }

  _received({ result }) {
    this._result = { ...result, given: this._values };
    this._asked = this._questions;
    this._state = "sent";
    this._values = {};
    this.dispatchEvent(new CustomEvent("quiz-form-graded", { bubbles: true, composed: true, detail: { quiz: this._id, passed: result.passed, score: result.score } }));
    return this._focus(".sent");
  }

  async _again() {
    this._result = null;
    this._state = "loading";
    await this._load();
    this._focus("form");
  }

  // ---- the questions ----
  get _questions() {
    const own = (this._form && this._form.fields) || [];
    return own.map((q) => ({ ...q, required: true, ...(q.type === "truefalse" ? { type: "radio", options: [{ value: "true", text: this.t.yes }, { value: "false", text: this.t.no }] } : {}) }));
  }

  _look() {
    const problems = {};
    for (const q of this._questions) {
      const value = this._values[q.name];
      if (q.type === "checkboxes" ? !value || !value.length : String(value ?? "").trim() === "") problems[q.name] = "required";
      else if (q.type === "number" && !Number.isFinite(Number(value))) problems[q.name] = "number";
    }
    return problems;
  }

  /** An answer in words. */
  _said(q, value) {
    const one = (v) => { const o = (q.options || []).find((x) => typeof x === "object" && x.value === String(v)); return o ? o.text : String(v); };
    return (Array.isArray(value) ? value : [value]).map(one).join(", ");
  }

  _day(iso, time = false) {
    const lang = this.lang || globalThis.document.documentElement.lang || undefined;
    return new Date(iso).toLocaleString(lang, { dateStyle: "long", ...(time ? { timeStyle: "short" } : {}) });
  }

  static get styles() {
    return [
      ...super.styles,
      css`
        .facts {
          display: flex;
          flex-wrap: wrap;
          gap: var(--ddd-spacing-1) var(--ddd-spacing-5);
        }
        .outcome {
          display: flex;
          align-items: center;
          gap: var(--ddd-spacing-2);
          font-weight: var(--ddd-font-weight-bold);
          --simple-icon-width: var(--ddd-icon-4xs);
          --simple-icon-height: var(--ddd-icon-4xs);
        }
        .ddd-block-body p.big {
          margin-bottom: var(--ddd-spacing-2);
          font-size: var(--ddd-font-size-s);
          line-height: 1.3;
        }
        .kept {
          padding: var(--ddd-spacing-3) var(--ddd-spacing-4);
          margin-bottom: var(--ddd-spacing-4);
          border: 1px solid var(--form-line);
          border-radius: var(--ddd-radius-sm);
        }
        .ddd-block-body .kept p {
          margin: 0;
        }
        ol {
          margin: 0 0 var(--ddd-spacing-4);
          padding-inline-start: var(--ddd-spacing-6);
          font-size: var(--ddd-font-size-4xs);
          line-height: 1.5;
        }
        ol li {
          margin: 0 0 var(--ddd-spacing-4);
          padding: 0;
          font-size: var(--ddd-font-size-4xs);
          line-height: 1.5;
          overflow-wrap: anywhere;
        }
        ol li p,
        .ddd-block-body ol li p {
          margin: var(--ddd-spacing-1) 0 0;
        }
      `,
    ];
  }

  /** How someone did: a word and an icon, never color alone. */
  _renderOutcome(good, words) {
    return html`<simple-icon-lite icon="${good ? "icons:check-circle" : "icons:cancel"}" aria-hidden="true"></simple-icon-lite><span>${words}</span>`;
  }

  _renderResult() {
    const r = this._result;
    const about = Object.fromEntries(r.questions.map((q) => [q.name, q]));
    const more = r.showOwn || r.questions.some((q) => Object.keys(q).length > 1);
    return html`<div class="sent" role="status" tabindex="-1">
        <p class="outcome big">${this._renderOutcome(r.passed, r.passed ? this.t.passed : this.t.notPassed)}</p>
        <p class="facts"><span>${fill(this.t.score, { score: `${r.score}%` })}</span>${r.until ? html`<span>${fill(this.t.goodUntil, { date: this._day(r.until) })}</span>` : nothing}</p>
        ${r.message ? html`<p class="text">${r.message}</p>` : nothing}
      </div>
      ${more
        ? html`<ol>${this._asked.map((q) => {
            const { right, note, answer } = about[q.name] || {};
            return html`<li>
              <strong>${q.label}</strong>
              ${r.showOwn ? html`<p>${this.t.yourAnswer}: ${this._said(q, r.given[q.name])}</p>` : nothing}
              ${right === undefined ? nothing : html`<p class="outcome">${this._renderOutcome(right, right ? this.t.correct : this.t.incorrect)}</p>`}
              ${answer === undefined || right === true ? nothing : html`<p>${fill(this.t.correctAnswer, { answer: this._said(q, answer) })}</p>`}
              ${note ? html`<p class="text">${note}</p>` : nothing}
            </li>`;
          })}</ol>`
        : nothing}
      ${r.spent
        ? html`<p>${this.t.noTries}</p>`
        : r.passed && this._form.from === "signed-in"
          ? nothing
          : html`<button type="button" class="plain" @click="${this._again}"><simple-icon-lite icon="icons:refresh" aria-hidden="true"></simple-icon-lite>${this.t.tryAgain}</button>`}`;
  }

  /** What the site has kept about this person: said when they come back. */
  _renderMine() {
    const { mine } = this._form;
    if (!mine) return nothing;
    const over = mine.status === "Expired";
    return html`<div class="kept">
      <p class="outcome">${this._renderOutcome(!over, over ? this.t.expired : this.t.passed)}</p>
      <p class="facts"><span>${this._day(mine.passedAt)}</span><span>${fill(this.t.score, { score: `${mine.score}%` })}</span>${mine.until && !over ? html`<span>${fill(this.t.goodUntil, { date: this._day(mine.until) })}</span>` : nothing}</p>
    </div>`;
  }

  _renderBody() {
    const quiz = this._form;
    if (this._state === "sent" && this._result) return this._renderResult();
    if (!this.preview) {
      if (quiz.signIn) return html`<p>${this._w("signIn")}</p>`;
      if (!quiz.open) return html`${this._renderMine()}<p>${quiz.opens && Date.parse(quiz.opens) > Date.now() ? fill(this.t.quizOpens, { date: this._day(quiz.opens, true) }) : this._w("closedNow")}</p>`;
      if (!quiz.ready) return html`<p>${this.t.quizNotReady}</p>`;
      if (quiz.spent) return html`${this._renderMine()}<p>${this.t.noTries}</p>`;
    }
    const sending = this._state === "sending";
    const named = quiz.from === "signed-in";
    return html`${this._renderMine()} ${quiz.description ? html`<p class="text">${quiz.description}</p>` : nothing}
      <p class="muted facts"><span>${this.t.passMark}: ${quiz.passMark}</span>${quiz.tries > 0 && quiz.showTries && named ? html`<span>${fill(this.t.attemptOf, { used: (quiz.used || 0) + 1, max: quiz.tries })}</span>` : nothing}</p>
      <form novalidate tabindex="-1" aria-labelledby="hdr" ?inert="${this._editing}" @submit="${this._send}">
        ${this._renderProblems()} ${this._questions.map((q) => this._renderQuestion(q))}
        <p class="muted">${named ? fill(this.t.sentAs, { name: quiz.sentAs || "abc123" }) : this.t.practice}</p>
        <button type="submit" aria-disabled="${sending ? "true" : nothing}"><simple-icon-lite icon="icons:send" aria-hidden="true"></simple-icon-lite>${sending ? this.t.sending : quiz.submitLabel || this.t.send}</button>
      </form>`;
  }

  static get haxPropertiesLocales() {
    return { localesPath: new URL("./locales", import.meta.url).href, locales: LOCALES };
  }

  static get haxProperties() {
    return new URL(`./${this.tag}.haxProperties.json`, import.meta.url).href;
  }
}

if (!globalThis.customElements.get(QuizForm.tag)) globalThis.customElements.define(QuizForm.tag, QuizForm);
