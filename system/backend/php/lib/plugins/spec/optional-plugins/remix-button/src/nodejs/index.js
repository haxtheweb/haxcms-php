/**
 * Copyright 2026 The Pennsylvania State University
 * @license Apache-2.0, see LICENSE for full text.
 *
 * Remix with HAX button (mirrors src/php/Plugin.php). Invariants:
 * - it only ever writes or removes the one region record with REGION_ID, so regions a site owner made are never
 *   touched;
 * - turning it on again never adds a second button: a record already there is left as it is;
 * - turning it off removes that record even if the owner moved or edited it, since it exists only for this plugin;
 * - the lifecycle hooks answer for every plugin, so both act only when this one is turned on or off
 *   (haxtheweb/issues#3559 S97).
 */
export const REGION_ID = "remix-with-hax";
export const REGION_CONTENT = "<site-remix-button></site-remix-button>";
const ID = "remix-button";
const REGIONS = ["footerPrimary", "footerSecondary"];

export default {
  hooks: {
    /**
     * Implements hook plugin.after.enable.
     *
     * Turned on for a site (the subscription is scoped to site), places the button's one region record in the chosen
     * footer region, after what is already there. A record already there is left as it is.
     */
    "plugin.after.enable": async (ctx) => {
      if (ctx.subject.id !== ID) return;
      const options = ctx.subject.options || {};
      const region = REGIONS.includes(options.region) ? options.region : REGIONS[0];
      if (await ctx.entities.get("region", REGION_ID)) return;
      await ctx.entities.save("region", {
        id: REGION_ID,
        title: "Remix with HAX",
        order: 1000, // after what the owner put in the footer
        metadata: { region, visibility: "everywhere", page: null },
        content: REGION_CONTENT,
      });
      ctx.log.info(`remix-button placed in ${region}`);
    },

    /**
     * Implements hook plugin.after.disable.
     *
     * Turned off for a site, removes the button's region record, wherever the owner moved it.
     */
    "plugin.after.disable": async (ctx) => {
      if (ctx.subject.id !== ID) return;
      const r = await ctx.entities.delete("region", REGION_ID);
      if (r && r.deleted) ctx.log.info("remix-button removed");
    },
  },
};
