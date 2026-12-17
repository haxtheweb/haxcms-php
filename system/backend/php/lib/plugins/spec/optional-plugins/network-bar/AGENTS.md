# AGENTS.md (network-bar)

## Purpose
Puts the HAX network bar (`<hax-network-bar pinned>`, webcomponents hax-network-bar) first in the body of every page of a site that turns this on, above its theme, live and in static publish (https://github.com/haxtheweb/issues/issues/3535). Optional: off until a site turns it on. Core has no network bar code; this plugin is the only way a site gets the bar at the top of the page.

## Rules
- Only add to the page: one placement style in the head, one bar at the start of the body. Same bytes on every page, in every mode.
- Nothing from settings, the site or the request goes into the output; the bar works out which property it is on from the address.
- No front-end assets: the element comes from the shared build through the autoloader.
- Node and PHP behave the same (parity run).

## Build, test, validate
`hax plugin validate`; `node harness/run-cases.mjs optional-plugins/network-bar`.

## Diagnose
- No bar on a site: the plugin isn't on for that site, or the page wasn't rendered by a backend or static publish that runs plugin render hooks.
- Bar there but unstyled for a moment: its code is still loading from the shared build; the placement style keeps its space.
- A theme's pinned header under the bar: the theme should offset by `--haxcms-top-offset`, which the bar keeps at its height.
