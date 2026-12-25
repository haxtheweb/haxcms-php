// WebMCP tools a plugin declares (registries/webmcp/*.yaml, spec/07 7.3): what one declaration and the operation it
// names become for the page, and everything that keeps a declaration from being used. The validator reports the
// problems; an engine leaves a tool with any problem out, so a plugin loaded without the validator adds nothing it
// could not declare. haxcms-php carries the same rules (HAXCMSPluginWebMCP.php).

// tools core registers itself (haxcms-elements HAXCMSWebMCP.js)
export const CORE_WEBMCP_TOOLS = ["search_site", "get_page", "get_site_outline", "go_to_page", "get_remix_options", "remix_site"];

const isReal = (req) => req && typeof req === "object" && Object.keys(req).length > 0;

/** The prefix every tool of a plugin has: its id, dashes as underscores. */
export const webmcpPrefix = (id) => `${String(id).replace(/-/g, "_")}_`;

/** The operation a tool calls, from the plugin's openapi document, or null. */
export function findOperation(api, operationId) {
  for (const [path, verbs] of Object.entries((api && api.paths) || {})) {
    for (const [verb, op] of Object.entries(verbs || {})) {
      if (op && typeof op === "object" && op.operationId === operationId) {
        return { path, verb: verb.toLowerCase(), op, scope: op["x-hax-scope"] || api["x-hax-scope"] || "site", public: op["x-hax-public"] === true, security: op.security || api.security || [] };
      }
    }
  }
  return null;
}

/** Whether a value holds a $ref anywhere: inputs are written out, so every backend reads them the same way. */
const hasRef = (v) => !!v && typeof v === "object" && ("$ref" in v || Object.values(v).some(hasRef));

/** The tool's inputs from the operation: { inputs: { path, query, body }, inputSchema, problems }. */
export function webmcpInputs(found) {
  const inputs = { path: [], query: [], body: [] };
  const properties = {};
  const required = [];
  const problems = [];
  const add = (where, name, schema, needed) => {
    if (properties[name]) { problems.push(`two inputs are named "${name}"`); return; }
    inputs[where].push(name);
    properties[name] = schema;
    if (needed) required.push(name);
  };
  for (const p of found.op.parameters || []) {
    if (!p || hasRef(p)) { problems.push("its parameters use $ref; write them out"); continue; }
    if (p.in !== "path" && p.in !== "query") continue;
    add(p.in, p.name, { ...(p.schema || { type: "string" }), ...(p.description ? { description: p.description } : {}) }, p.in === "path" || p.required === true);
  }
  const body = found.op.requestBody;
  if (body) {
    const schema = body.content && body.content["application/json"] && body.content["application/json"].schema;
    if (hasRef(body)) problems.push("its request body uses $ref; write it out");
    else if (!schema || schema.type !== "object") problems.push("its request body is not a JSON object");
    else for (const [name, s] of Object.entries(schema.properties || {})) add("body", name, s, (schema.required || []).includes(name));
  }
  return { inputs, inputSchema: { type: "object", properties, ...(required.length ? { required } : {}) }, problems };
}

/**
 * Why a declaration can't be a tool; empty when it can.
 * @param {string} id the plugin
 * @param {Object} d the declaration (already valid against webmcp-tool.schema.json)
 * @param {Object|null} found findOperation()
 */
export function webmcpProblems(id, d, found) {
  const out = [];
  if (!d || typeof d !== "object") return ["is not a declaration"];
  const prefix = webmcpPrefix(id);
  if (!/^[a-z][a-z0-9_]{0,63}$/.test(String(d.name)) || !String(d.name).startsWith(prefix) || d.name === prefix) out.push(`name must start with "${prefix}"`);
  if (CORE_WEBMCP_TOOLS.includes(d.name)) out.push(`"${d.name}" is a core tool`);
  if (![0, 1, 2].includes(d.tier)) out.push("tier must be 0, 1 or 2; bulk changes (tier 3) are not declared");
  if (!found) return [...out, `operation "${d.operation}" is not one of this plugin's operations`];
  const { verb, security } = found;
  const op = `operation "${d.operation}"`;
  if (found.scope !== "site") out.push(`${op} is system scope; a tool works on the site in the tab`);
  const real = (Array.isArray(security) ? security : []).filter(isReal);
  const optional = real.length > 0 && real.length < security.length;
  const hint = d.annotations || {};
  if (d.tier === 0 && !found.public && !optional) out.push(`${op} needs a sign-in; tier 0 needs x-hax-public or optional security`);
  if (d.tier === 1 && !real.some((r) => "bearerAuth" in r)) out.push(`${op} does not take a signed-in user; tier 1 needs bearerAuth`);
  if (d.tier === 2 && !real.some((r) => "bearerAuth" in r && "siteTokenHeader" in r)) out.push(`${op} does not require editing this site; tier 2 needs bearerAuth and siteTokenHeader together`);
  if (d.tier === 0 || d.tier === 1) {
    if (verb !== "get") out.push(`${op} is a ${verb.toUpperCase()}; tiers 0 and 1 only read`);
    if (hint.readOnlyHint !== true) out.push("annotations.readOnlyHint must be true for tiers 0 and 1");
    if (typeof hint.untrustedContentHint !== "boolean") out.push("annotations.untrustedContentHint must say whether the answer holds text an author or visitor wrote");
    if (d.destructive) out.push("only a tier 2 tool can be destructive");
  } else if (d.tier === 2) {
    if (verb === "get") out.push(`${op} only reads; declare it as tier 1`);
    if (hint.readOnlyHint) out.push("a tier 2 tool is not read-only");
    if (verb === "delete" && d.destructive !== true) out.push(`${op} deletes; set destructive: true`);
  }
  return [...out, ...webmcpInputs(found).problems.map((p) => `${op}: ${p}`)];
}

/** What the page registers for one declaration, or null when it has a problem. */
export function webmcpTool(id, d, api) {
  const found = findOperation(api, d && d.operation);
  if (webmcpProblems(id, d, found).length) return null;
  const { inputs, inputSchema } = webmcpInputs(found);
  const hint = d.annotations || {};
  return {
    plugin: id,
    name: d.name,
    title: String(d.title || ""),
    description: String(d.description || ""),
    tier: d.tier,
    destructive: d.destructive === true,
    method: found.verb.toUpperCase(),
    url: `x/api/v1/plugins/${id}${found.path}`,
    inputs,
    inputSchema,
    annotations: { readOnlyHint: hint.readOnlyHint === true, untrustedContentHint: hint.untrustedContentHint === true },
  };
}
