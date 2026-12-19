# AGENTS.md (remix-button)

## Purpose
Places the Remix with HAX button (`<site-remix-button>`, webcomponents haxcms-elements) in a site's footer region when the plugin is turned on for that site, and removes it when turned off (https://github.com/haxtheweb/issues/issues/2743). Optional: off until a site turns it on, or the system turns it on for every site.

## Rules
- Only ever write or delete the one region record `remix-with-hax`. Never touch the site's other regions.
- Turning it on again leaves an existing record where it is; turning it off deletes it even after the owner moved or edited it.
- It is turned on site by site only (`enableScopes: [site]`): a plain system enable answers 409, and `everySite` offers every site instead. Its lifecycle hooks are scoped to `site` too.
- Whether remixing is allowed is the button's job (it reads the license), not the plugin's.
- Node and PHP behave the same (parity run).

## Build, test, validate
`hax plugin validate`; `node harness/run-cases.mjs optional-plugins/remix-button`.

## Diagnose
- No button on a site: the theme has no region of the chosen name, the site's license doesn't allow derivatives, or it was never turned on for that site.
