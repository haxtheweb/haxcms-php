// Reads its upload with ctx.upload.text; input.maxBytes is passed on. Proves what a plugin gets for a file that is no archive.
export default { contracts: { "import.platform": { async convert(ctx, input) {
  try {
    const text = await ctx.upload.text((input.files || [])[0], input.maxBytes ? { maxBytes: input.maxBytes } : {});
    return { title: "Text", items: [{ id: "item-1", title: "Text", slug: "text", parent: null, order: 0, content: `[${text}]` }] };
  } catch (e) { return { error: e.message }; }
} } } };
