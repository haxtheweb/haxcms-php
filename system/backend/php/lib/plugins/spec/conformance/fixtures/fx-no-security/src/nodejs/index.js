// An operation that declares no security: the validator refuses the plugin, and a backend that loaded it anyway
// keeps the operation closed to anyone without both credentials (routes-003, routes-012).
export default { operations: {
  async fxNoSecurityOpen() { return { ok: true }; },
} };
