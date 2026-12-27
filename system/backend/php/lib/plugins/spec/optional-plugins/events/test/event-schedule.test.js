import { fixture, expect, html, waitUntil } from "@open-wc/testing";
import { forgetEvents } from "../frontend/dist/event-schedule.js";

const day = (n) => new Date(Date.now() + n * 86400000).toISOString().slice(0, 10);
const VENUE = { uuid: "v1", name: "Rink", room: "Sheet 1", address: "5 Ice Ln", mapUrl: "https://maps.example/x" };
const event = (more) => ({ uuid: "e", title: "Event", start: day(1), end: "", allDay: true, timeZone: "UTC", status: "scheduled", venue: null, category: "", group: "", page: "", link: "", description: "", ...more });
const EVENTS = [
  event({ uuid: "past", title: "Past", start: day(-3) }),
  event({ uuid: "camp", title: "Camp", start: day(1), end: day(3), group: "U10 A" }),
  event({ uuid: "game", title: "<b>Game</b>", start: `${day(2)}T23:00:00.000Z`, end: `${day(3)}T00:30:00.000Z`, allDay: false, timeZone: "America/New_York", venue: VENUE, group: "U10 A", link: "games/one", status: "cancelled", description: "Bring skates" }),
  event({ uuid: "talk", title: "Talk", start: day(5), status: "tentative", category: "Talks" }),
];
const FEEDS = [{ kind: "all", name: "", file: "events.ics" }, { kind: "group", name: "U10 A", file: "events-group-u10-a.ics" }];

let real, answer, asked;
beforeEach(() => {
  forgetEvents();
  real = globalThis.fetch;
  asked = 0;
  answer = () => new Response(JSON.stringify({ timeZone: "UTC", feeds: FEEDS, events: EVENTS }));
  globalThis.fetch = async (url, options) => {
    if (!String(url).endsWith("/events.json")) return real(url, options);
    asked++;
    return answer();
  };
});
afterEach(() => { globalThis.fetch = real; });

async function make(attrs) {
  const el = await fixture(html`<event-schedule></event-schedule>`);
  Object.assign(el, attrs);
  await waitUntil(() => el._data || el._failed);
  await el.updateComplete;
  return el;
}
const names = (el, sel = ".name") => [...el.shadowRoot.querySelectorAll(sel)].map((n) => n.textContent.trim());

describe("event-schedule", () => {
  it("lists what is coming, as text, in the event's own time zone", async () => {
    const el = await make({ heading: "Soon" });
    expect(names(el)).to.deep.equal(["Camp", "<b>Game</b>", "Talk"]);
    const text = el.shadowRoot.textContent;
    expect(text).to.contain("Rink, Sheet 1");
    expect(text).to.match(/E[SD]T/);
    expect(text).to.contain("Cancelled");
    expect(text).to.contain("Tentative");
    expect(el.shadowRoot.querySelector(".item.off .name").textContent).to.contain("Game");
    await expect(el).shadowDom.to.be.accessible();
  });

  it("shows one group, offers that group's calendar and says how many are left out", async () => {
    const el = await make({ group: "U10 A", limit: 1 });
    expect(names(el)).to.deep.equal(["Camp"]);
    expect(el.shadowRoot.textContent).to.contain("1 more later");
    const links = [...el.shadowRoot.querySelectorAll(".get a")].map((a) => a.href);
    expect(links[0]).to.match(/^webcal:.*events-group-u10-a\.ics$/);
    expect(links[1]).to.match(/^http.*events-group-u10-a\.ics$/);
    el.hideSubscribe = true;
    await el.updateComplete;
    expect(el.shadowRoot.querySelector(".get")).to.equal(null);
  });

  it("puts a long event on each of its days in the agenda", async () => {
    const el = await make({ layout: "agenda" });
    expect(names(el).filter((n) => n === "Camp")).to.have.length(3);
    await expect(el).shadowDom.to.be.accessible();
  });

  it("draws a month and turns it; a narrow block lists the days", async () => {
    const el = await make({ layout: "month" });
    el._month = day(1).slice(0, 7);
    await el.updateComplete;
    expect(el.shadowRoot.querySelectorAll("th")).to.have.length(7);
    expect(el.shadowRoot.querySelector("table").textContent).to.contain("Camp");
    await expect(el).shadowDom.to.be.accessible();
    const before = el._month;
    el.shadowRoot.querySelectorAll(".turn button")[0].click();
    await el.updateComplete;
    expect(el._month < before).to.equal(true);
    el._month = "2027-02";
    await el.updateComplete;
    expect([...el.shadowRoot.querySelectorAll("td:not(.out)")]).to.have.length(28);
    el._month = "2027-12";
    await el.updateComplete;
    expect([...el.shadowRoot.querySelectorAll("td:not(.out)")]).to.have.length(31);
    el.style.width = "320px";
    await waitUntil(() => getComputedStyle(el.shadowRoot.querySelector("table")).display === "none");
    expect(getComputedStyle(el.shadowRoot.querySelector(".small")).display).to.equal("block");
  });

  it("shows one event with its details, or the next one", async () => {
    const el = await make({ layout: "event", event: "game" });
    expect(el.shadowRoot.textContent).to.contain("Bring skates");
    expect(el.shadowRoot.textContent).to.contain("5 Ice Ln");
    expect([...el.shadowRoot.querySelectorAll(".facts a")].map((a) => a.getAttribute("aria-label"))).to.deep.equal(["Map of Rink, Sheet 1", "Details of <b>Game</b>"]);
    el.event = "";
    await el.updateComplete;
    expect(names(el)).to.deep.equal(["Camp"]);
    el.event = "gone";
    await el.updateComplete;
    expect(el.shadowRoot.textContent).to.contain("no longer listed");
  });

  it("shows each time of an event that repeats, and the next one with what follows", async () => {
    const at = (n, more) => ({ occurrence: day(n), start: day(n), end: "", status: "scheduled", ...more });
    const weekly = event({ uuid: "weekly", title: "Skate", start: day(-7), repeats: "FREQ=WEEKLY", times: [at(-7), at(1, { status: "cancelled" }), at(8), at(15), at(22)] });
    answer = () => new Response(JSON.stringify({ timeZone: "UTC", feeds: FEEDS, events: [weekly, event({ uuid: "one", title: "Once", start: day(9) })] }));
    const el = await make({});
    expect(names(el)).to.deep.equal(["Skate", "Skate", "Once", "Skate", "Skate"]);
    expect(names(el, ".item.off .name")).to.deep.equal(["Skate"]);
    el.layout = "event";
    el.event = "weekly";
    await el.updateComplete;
    expect(names(el)).to.deep.equal(["Skate"]);
    expect(el.shadowRoot.querySelector("time").getAttribute("datetime")).to.equal(day(1));
    const day8 = new Intl.DateTimeFormat("en", { month: "short", day: "numeric", timeZone: "UTC" }).format(new Date(day(8)));
    expect(el.shadowRoot.querySelector("p.muted").textContent).to.contain(day8);
    await expect(el).shadowDom.to.be.accessible();
  });

  it("asks once for a page of blocks, and again when it failed", async () => {
    answer = () => new Response("", { status: 404 });
    const el = await make({});
    expect(el.shadowRoot.querySelector("[role=alert]")).to.exist;
    answer = () => new Response(JSON.stringify({ timeZone: "UTC", feeds: FEEDS, events: [] }));
    el.shadowRoot.querySelector("button").click();
    await waitUntil(() => el._data);
    await el.updateComplete;
    expect(el.shadowRoot.textContent).to.contain("Nothing is coming up");
    await make({});
    await make({});
    expect(asked).to.equal(2);
  });
});
