# AGENTS.md (google-analytics)

## Purpose
Consent-gated Google Analytics per site. Contrib: off until a site enables it. Consent is core's HaxConsent store (service `google-analytics`), asked with core's `hax-consent-gate` bar; there is no consent plugin.

## Rules
- Never load gtag before HaxConsent says "allow" for `google-analytics`; stop measuring when it is withdrawn; never bake anything but the validated id into output.
- Keep the legacy read path documented in `legacy.settings` until every site has migrated.
- Node and PHP behave the same (parity run).

## Build, test, validate
`hax plugin validate`; `node harness/run-cases.mjs optional-plugins/google-analytics`.

## Diagnose
- Inactive: no measurement id; set it in the plugin's settings for the site.
- Nothing in the page head: the id failed validation, or the plugin is inactive.
