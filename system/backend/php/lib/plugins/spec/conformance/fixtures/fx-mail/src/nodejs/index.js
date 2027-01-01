// Mail probe: sends body.message as it is given. fxMailAtomic sends it inside an atomic operation, which body.fail
// makes throw after the message was handed over.
async function send(ctx, message) {
  try { return await ctx.mail.send(message); } catch (e) { return { error: e.message }; }
}
export default { operations: {
  fxMailSend: async (ctx, req) => send(ctx, req.body.message),
  fxMailAtomic: async (ctx, req) => {
    const sent = await send(ctx, req.body.message);
    if (req.body.fail) throw new Error("fx-mail failed after sending");
    return sent;
  },
  fxMailText: async (ctx, req) => {
    const { name, values } = req.body;
    try {
      const text = await ctx.mail.text(name, values);
      return { text, ...(await ctx.mail.send({ to: { setting: "notify" }, subject: "Hi", text })) };
    } catch (e) { return { error: e.message }; }
  },
  fxMailAround: async (ctx, req) => ctx.contracts.call("mail.transport", "send", req.body.message, { plugin: "fx-mail-transport" }),
  fxMailLink: async (ctx, req) => ({ available: await ctx.mail.available(), home: await ctx.mail.link(), page: await ctx.mail.link(req.body.path) }),
} };
