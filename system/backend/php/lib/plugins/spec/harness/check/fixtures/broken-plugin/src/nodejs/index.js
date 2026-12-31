// Fails ESLint: a name nobody defined, and an unused variable.
export default {
  hooks: {
    "page.before.save"(ctx, page) {
      const unused = 1;
      return nowhere(page);
    },
  },
};
