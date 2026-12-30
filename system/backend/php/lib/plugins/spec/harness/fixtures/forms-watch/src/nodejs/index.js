// Refuses submissions with links, and keeps word of the ones that were kept.
export default {
  hooks: {
    "forms.before.submit": async (ctx) => (ctx.subject.answers.some((a) => String(a.value).includes("http")) ? ctx.veto("No links, please", 422) : undefined),
    "forms.after.submit": async (ctx) => { await ctx.entities.save("formsHeard", { id: ctx.subject.id, said: ctx.subject.answers.map((a) => `${a.label}: ${a.value}`) }); },
  },
};
