// Sends mail through a made-up service (mail.example.org), the way a real provider plugin does. As a hook it puts a
// line under every plugin's message and vetoes one whose subject is "Stop".
const WHY = { 401: "auth", 403: "auth", 429: "limit" };

export default {
  contracts: {
    "mail.transport": {
      /**
       * Implements contract mail.transport, operation send.
       *
       * Hands one message to the service, with the message's id as the idempotency key.
       *
       * @param {object} ctx
       * @param {object} message  spec/13 section 4c.
       * @returns {Promise<object>}  { ok: true } or { error, notNow? }.
       */
      async send(ctx, message) {
        const { id, ...body } = message;
        const res = await ctx.fetch("https://mail.example.org/v1/messages", {
          method: "POST",
          headers: { authorization: `Bearer ${ctx.settings.apiKey}`, "content-type": "application/json", "idempotency-key": id },
          body: JSON.stringify(body),
        });
        if (res.status < 300) return { ok: true };
        return { error: WHY[res.status] || (res.status < 500 ? "refused" : "connect") };
      },
    },
  },
  hooks: {
    /**
     * Implements hook mail.before.send.
     *
     * Puts a line under the message, or vetoes it.
     *
     * @param {object} ctx  ctx.subject: { plugin, subject, text, replyTo }.
     * @returns {Promise<object>}  the message, or a veto.
     */
    "mail.before.send": async (ctx) => (ctx.subject.subject === "Stop" ? ctx.veto("not this one") : { ...ctx.subject, text: `${ctx.subject.text}\n\nSent by the club` }),
    /**
     * Implements hook mail.after.send.
     *
     * Writes to the log what became of the message.
     *
     * @param {object} ctx  ctx.subject: { plugin, subject, sent, reason }.
     * @returns {Promise<undefined>}
     */
    "mail.after.send": async (ctx) => { ctx.log.info(`${ctx.subject.subject}: ${ctx.subject.sent ? "sent" : ctx.subject.reason}`); },
  },
};
