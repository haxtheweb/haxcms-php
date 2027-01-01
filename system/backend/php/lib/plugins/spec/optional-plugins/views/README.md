# Views

A view is a saved list: where records come from, which ones, in what order and how they are shown. Build it once in **Site Settings, Views**, and put it on any page. Changing the view changes every page that shows it.

- **Sources:** the site's pages, tags and files, and whatever other plugins offer (Events its events and venues, Glossary its terms, Feed remix posts from other sites' feeds, Forms what people sent, Comments, Page feedback and Quick poll what they collect, Quiz who passed).
- **Files** lists the files published pages use, with those pages. It never lists what is only in the folder. **All files** is private: every file, with how many pages, regions and site settings use it. **All pages** is private too: every page, with whether it is published, unpublished or hidden from the menu.
- **Site totals** counts pages, words, minutes of reading, tags and files over published pages only. **Regions**, **Templates** (the ones saved with the site) and **Saved views** are private.
- **Pages** also has each page's type and reading time, and fields other plugins add to pages, such as when Publish scheduler will publish one. They show only where you choose them.
- **Comes with ten views:** Recent pages, Tags, Search, Site totals, Related pages and Files on this page, and for people who can edit the site, Largest files, Unused files, Pages not updated in a year and Pages missing a description. Views that come with a plugin are read-only; **Make a copy** gives the site one of its own to change.
- **Ways to show it:** core's own (list, table, grid, files to download, one large number and so on), and those plugins add, such as the month calendar of Events. With that plugin off, the view is a list.
- **Group by** a text, tags or date field: each value has a heading and its count, and a date groups by month. A chart or a number of a grouped view shows the counts.
- **For visitors:** a search box, up to four fields to filter by, and **Show more** for what comes after the first ones.
- **This page:** a filter on a page or on tags can mean the page the view is on. One view then shows each page's related pages, files or subpages, wherever it is placed. It can't be a feed.
- **On a page:** the core **Site View** block with its **Saved view** setting, or **Embed in page** and **Create as new page** in the builder. The page keeps only the view's uuid.
- **Private views** are only for people who can edit the site: turn on **Only people who can edit this site see this**. Everyone else sees nothing in its place, and it is never in a static copy. A view of something private, such as what people sent with a form, is always private.
- **Export CSV:** a view with this on can be downloaded by people who can edit the site, on this screen. The file has everything the view matches, however many a page shows. Visitors never get it.
- **Public feed:** a view with this on can be read by anyone, or by another site or a spreadsheet, at an address of its own: `views-<uuid>.xml` (RSS), `.csv` and `.json` next to the site's pages. The builder links to all three. They carry as many records as the view shows and follow every change, on a live site and in a static copy as of the last publish. RSS needs the site's Domain (Site Settings). A private view or a private site has no feed, and a feed that is turned off is emptied. A filter such as "in the last 30 days" is counted when the files are written.
- **What visitors see** of any other view is what anyone may see: published pages that are in the menu. The author sees the same, so nothing surprises anyone later. A private site shows its views to people who are signed in.
- **When something is off or deleted,** visitors see nothing in its place. Someone signed in sees a note naming the plugin to turn back on, or saying that the view was deleted.
- **Static copies** show each view as it was at the last publish. A search box, filters and Show more work there too, over up to 500 records. A view about "this page" is worked out for every page, from up to 2,000 records.

## For other plugins

- **Ship a view:** put one file per view in `registries/records/view/`, with a fixed `uuid`, and list `views` in `dependencies` (or `suggests`). No code is needed. `optional-plugins/feed-remix/registries/records/view/feed-remix.yaml` is an example.
- **Your entity is a source with no code:** say what a view can use of it with `views` in `config/entities.yaml` (spec/04, What a view can use). `optional-plugins/glossary/config/entities.yaml` is an example. The source is named `<plugin id>.<entity type>`, such as `glossary.glossary-term`.
- **A field you keep on pages:** add `view: { title, type }` to it under `metadata.page.fields` (spec/04, What a view can use). `optional-plugins/publish-scheduler/config/entities.yaml` is an example.
- **Offer any other source:** implement `views.source` (`config/contracts.yaml` says what each operation answers). Give every record you have; views filters, searches, sorts and cuts them.
- **Offer a way to show a view:** implement `views.display` and name one of your elements. It gets the results in its `results` property. Say which types of field it needs, and it is offered only for sources that have them. `optional-plugins/events` offers a month and an agenda for anything with a date.
- **Your records are private?** Say so where the source describes itself (`private: true`). Every view of it is then private, whatever its author chose.
- **Your records changed on their own?** Call `views.snapshots` `write`, so static copies get them at the next publish.

<!-- implements:start (generated by scripts/plugin-docs.mjs from plugin.yaml and the docblocks in the code; do not edit by hand) -->
## What it implements

| Kind | Name | Runs when | What this plugin does |
|---|---|---|---|
| hook | `entity.before.create` | an entity is about to be created (any entity type the subscription lists) | Holds every new view to the same rules, whoever writes it: a title, a source, whole filters, a known display. |
| hook | `entity.before.update` | an entity is about to be updated | Holds a changed view to the same rules as a new one. |
| hook | `entity.after.create` | the entity was created and stored | Notes that a record views can use was added, so the files static copies read are written again. |
| hook | `entity.after.update` | the update was stored | Writes the files static copies read, so they show the view, or the records it lists, as they are now. |
| hook | `entity.after.delete` | the entity was deleted | Empties a deleted view's file, so a static copy shows nothing in its place, and takes a deleted record out of the others. |
| hook | `transaction.before.end` | the work is done and the transaction is about to close | Writes the files static copies read once, however many records views can use were saved together. |
| hook | `rebuild.after` | managed files were regenerated | Writes the results of every view a page or region shows, for copies of the site with no server. |
| hook | `plugin.after.enable` | enable finished | A plugin that ships views or offers a source is on: the files are written again with what it brought. |
| hook | `plugin.after.disable` | disable finished | A plugin's views and sources are gone: the files of views that needed them are emptied. |
| hook | `plugin.after.upgrade` | upgrade finished | A new version may ship its views changed: the files are written again. |
| operation | `viewsList` | `GET /x/api/v1/plugins/<id>/views` (bearerAuth + siteTokenHeader) | Every view the site can show, by title: its own and those active plugins ship (marked shipped), each saying whether its source is there, and the sources with their fields for the builder. |
| operation | `viewsCreate` | `POST /x/api/v1/plugins/<id>/views` (bearerAuth + siteTokenHeader) | Saves a new view after checking it against its source. |
| operation | `viewsGet` | `GET /x/api/v1/plugins/<id>/views/{id}` (bearerAuth + siteTokenHeader) | One view, and the pages that show it, so someone about to change or delete it knows where it is used. |
| operation | `viewsUpdate` | `PUT /x/api/v1/plugins/<id>/views/{id}` (bearerAuth + siteTokenHeader) | Changes one of the site's own views; every page that shows it follows. |
| operation | `viewsDelete` | `DELETE /x/api/v1/plugins/<id>/views/{id}` (bearerAuth + siteTokenHeader) | Deletes one of the site's own views. |
| operation | `viewsCopy` | `POST /x/api/v1/plugins/<id>/views/{id}/copy` (bearerAuth + siteTokenHeader) | Saves a view's settings under a new uuid as the site's own, which is how a shipped view is changed. |
| operation | `viewsResults` | `GET /x/api/v1/plugins/<id>/views/{id}/results` (anonymous or bearerAuth) | What a page shows for a view. |
| operation | `viewsDownload` | `GET /x/api/v1/plugins/<id>/views/{id}/download` (bearerAuth + siteTokenHeader) | Everything a view matches as a spreadsheet (CSV), however many it shows on a page, when the view allows it. |
| operation | `viewsMissing` | `GET /x/api/v1/plugins/<id>/views/{id}/missing` (bearerAuth + siteTokenHeader) | Why a page shows nothing for a view, so someone editing it can be told: the plugin that ships it or its source is off, or it was deleted. |
| operation | `viewsPreview` | `POST /x/api/v1/plugins/<id>/preview` (bearerAuth + siteTokenHeader) | Runs a view that is not saved, for the builder's live preview. |
| element | `views-builder` | admin |  |
| dashboard | `views-menu` |  | Views |
| shipped record | `Largest files` |  | The files that take the most space, and the pages that use them |
| shipped record | `Pages missing a description` |  | Search engines and lists of pages show the description |
| shipped record | `Pages not updated in a year` |  | The oldest first, to look over and update |
| shipped record | `Files on this page` |  | The files the page this is on uses, to open or download |
| shipped record | `Recent pages` |  | The pages changed last |
| shipped record | `Related pages` |  | Pages that share a tag with the page this is on |
| shipped record | `Search` |  | Every page, with a search box |
| shipped record | `Tags` |  | Every tag, the most used first |
| shipped record | `Site totals` |  | Counted over published pages, and the files they use |
| shipped record | `Unused files` |  | Files that no page, region or site setting uses. A theme or custom code can still use one, so look before deleting |

Each code row matches a docblock (`Implements hook ...`, `Implements operation ...`) directly above the implementation in `src/nodejs` and `src/php`.
<!-- implements:end -->
