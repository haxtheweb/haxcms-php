# AGENTS.md (rsync-deploy)

## Purpose
rsync deployment by hand or after commits, using ctx.exec and a secret key.

## Rules
- Only run rsync, only through ctx.exec, only with an argument list.
- Never log, return or bake the private key anywhere.
- Deploy after every save hangs on git.after.commit, which core fires; no plugin is needed for it.

## Build, test, validate
`hax plugin validate`; `node harness/run-cases.mjs optional-plugins/rsync-deploy`.

## Diagnose
- 502 from deploy now: read the log line 'rsync failed: ...' (often host key or permissions).
- Nothing happens after commits: deployOnCommit is off, or HAXcms has no git to make commits with.
