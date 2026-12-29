// The "Add SCORM course" Merlin program (registries/merlin/add-course.yaml). It lists the courses the site has, to place
// one again, and takes a new package: core uploads it like any file, then the plugin unpacks it.
import { words, fill } from "./words.js";

// kept in the player's own files (locales/scorm-player.<language>.json)
const ENGLISH = {
  addingFile: "Adding {file}…",
  onPage: "{course} is on the page.",
  courseNotAdded: "The course could not be added",
  uploadPackage: "Upload a SCORM package (.zip)",
};

const TAG = "scorm-player";
const ICON = "social:school";

const toast = (text, duration = 5000) => globalThis.dispatchEvent(new CustomEvent("haxcms-toast-show", { bubbles: true, composed: true, detail: { text, duration } }));
const insertion = (course) => ({ value: TAG, eventName: "insert-tag", properties: { course: course.id, heading: course.title } });

/** Ask for one zip; null when the person closes the picker. */
function choose() {
  return new Promise((resolve) => {
    const input = globalThis.document.createElement("input");
    input.type = "file";
    input.accept = ".zip,application/zip";
    input.addEventListener("change", () => resolve(input.files[0] || null));
    input.addEventListener("cancel", () => resolve(null));
    input.click();
  });
}

export function createAddCourseProgram(context) {
  const adder = {
    /** Upload a package, unpack it and place it in the page. Says what went wrong in the plugin's own words. */
    async add(file) {
      const picked = file || (await choose());
      if (!picked) return null;
      const t = await words("scorm-player", ENGLISH);
      try {
        toast(fill(t.addingFile, { file: picked.name }), 60000);
        const uploaded = await context.upload(picked);
        const course = await context.call("courses", { method: "POST", body: { file: uploaded.path } });
        // from an element: the editor reads what the event came from
        globalThis.document.body.dispatchEvent(new CustomEvent("hax-super-daemon-insert-tag", { bubbles: true, composed: true, detail: insertion(course) }));
        const warnings = course.warnings || [];
        toast([fill(t.onPage, { course: course.title }), ...warnings].join(" "), warnings.length > 0 ? 20000 : 5000);
        return course;
      } catch (e) {
        toast(e && e.message ? e.message : t.courseNotAdded, 12000);
        return null;
      }
    },
  };
  return async (input) => {
    const t = await words("scorm-player", ENGLISH);
    const rows = [];
    if (typeof context.upload === "function") {
      rows.push({ title: t.uploadPackage, icon: "icons:file-upload", tags: ["scorm", "upload"], path: "HAX/insert/scorm/upload", eventName: "super-daemon-element-method", value: { target: adder, method: "add", args: [] } });
    }
    const { items } = await context.call("courses");
    const wanted = String(input || "").toLowerCase();
    for (const course of items || []) {
      if (!`${course.title} ${course.source}`.toLowerCase().includes(wanted)) continue;
      rows.push({ title: course.title, icon: ICON, tags: [`SCORM ${course.version}`, course.source], path: `HAX/insert/scorm/${course.id}`, eventName: "hax-super-daemon-insert-tag", value: insertion(course) });
    }
    return rows;
  };
}
export default createAddCourseProgram;
