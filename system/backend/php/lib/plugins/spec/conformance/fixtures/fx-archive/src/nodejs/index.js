// Reads its upload with ctx.archive and answers with what it held: names and sizes, then the text of what matches input.match.
export default { contracts: { "import.platform": { async convert(ctx, input) {
  try {
    const file = (input.files || [])[0];
    const options = input.options || {};
    const sizes = Object.entries(await ctx.archive.list(file, options)).map(([name, size]) => `${name}=${size}`);
    const text = Object.entries(await ctx.archive.read(file, { ...options, match: input.match || ".*" })).map(([name, data]) => `${name}:${data}`);
    return { title: "Archive", items: [{ id: "item-1", title: "Archive", slug: "archive", parent: null, order: 0, content: [...sizes, ...text].join("|") }] };
  } catch (e) { return { error: e.message }; }
} } } };
