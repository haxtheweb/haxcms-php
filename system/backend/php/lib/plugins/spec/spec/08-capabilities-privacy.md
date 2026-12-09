# Capabilities, privacy and consent

Part of the HAXcms plugin specification (decision source: https://github.com/haxtheweb/issues/issues/3176).

## Security model, capabilities, privacy

### 8.1 Capabilities
Declared in `plugin.yaml` and shown when an admin enables a plugin, like OAuth scopes. Open vocabulary while the platform settles (manifest accepts any well-formed `area:action` string; the loader warns on an unknown one). Starting vocabulary: `items:read|write`, `files:read|write`, `site:create|read|write|delete`, `users:read`, `userData:read|write` (own stores), `network:egress` (hosts listed under `egress`; an entry may instead name a setting holding the URLs admins chose, `{ setting }`, or, for a plugin that cannot know its destinations such as a link checker, `{ any: true, reason }`; derived tags `admin-chosen-hosts` and `reaches-any-host` show both, deployments may refuse them, and private, loopback and link-local addresses are refused for every fetch), `settings:secret` (each secret field may bind its value to its hosts with `x-secret-egress`, spec/07), `output:inject`, `output:managedFiles`. Enforced on host API calls and entity access; audited. Plugins reach the platform through a controlled host API (create site, write files, guarded fetch, log, storage); the existing SSRF guard in PHP is the model for guarded outbound fetches.

### 8.2 Privacy and consent (worked example)
A plugin that tracks users declares `privacy.tracking: true`, its categories (`analytics`), cookies it sets, hosts that receive data, and `requiresConsent`. The `cookie-consent` plugin (optional core) defines the contract `consent.subject`. Trackers implement it. Flow:
- Enabling `google-analytics` auto-enables `cookie-consent` (after confirmation), because the first depends on the second.
- Consent UI (toast or modal element, injected via `render.after.body`) loads only when at least one enabled plugin has a declared tracking subject active for that site. With no trackers, nothing loads even if the plugin is enabled ("enabled, not in use").
- The analytics script is injected through `render.before.head` as a loader that waits for the client-side consent state before running.
- `google-analytics` has its own settings panel (spec/07, 7.1) for the tracking id. Legacy support reads or migrates today's `metadata.site.settings.gaID`.
- Honoring a visitor's choice (opt-out means the tracker does not inject itself) is each tracking plugin's responsibility; the consent contract details are deferred.
- Fully client-side, so static-capable and portable.

### 8.3 Child processes (`exec:run`)
Most plugins never run a command: hooks and registries (themes, skeletons, components, routes) cover what they do. A plugin that must (for example an rsync after a commit) declares the `exec:run` capability, lists the command names in `exec` in the manifest, and calls `ctx.exec` (spec/13 section 4), which enforces that list at run time, uses no shell and can be faked in tests. No shell does not stop a command from reading an argument as one of its own options: a value that came from a request (a file name, a URL, a search term) is never an argument on its own. The plugin hands it over as a file (`opts.files`) or after the command's end-of-options marker (`--`). Core does not check this; it is the plugin's to keep. Plugin code runs in the host process, so this is not a sandbox: the audit also scans backend code for process spawning, and the validator fails a plugin that spawns without declaring it. The browser target has no processes at all, so such a plugin is inactive there (spec/14).
