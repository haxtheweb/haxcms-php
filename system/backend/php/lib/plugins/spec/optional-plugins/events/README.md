# Events

Keeps a site's events and venues in one place. Pages show them with a block, people subscribe in their own calendar, and nobody retypes a schedule.

## Use it

1. Turn on **Events** for a site and choose **Configure**. Set the time zone.
2. Add venues first ("A new venue" under **Working on**), then events. A venue has one name, and changing it changes every event held there.
3. Put the **Events** block on a page. Layouts: coming up, agenda, month, or one event. Leave **Group** and **Category** empty to show everything.

Write times like `2027-01-15 18:00`, or just `2027-01-15` for an all-day event. An event can have its own time zone.

### With the Views plugin

When **Views** is on, events are a source with each time of a repeating one on its own, and any view with a date, such as pages by when they were made, can be shown as a **Month calendar** or an **Agenda by day**.

### Events that repeat

The start and end you type are the first time. Under **Repeats** choose every day, week, month (same date, same weekday or the last such weekday) or year. **Repeat every** 2 makes it every other one, **Days of the week** takes a list such as `Mon, Wed`, and **Last date** ends it.

- **Not on**: dates it does not happen, such as a holiday. They are left out everywhere.
- **Cancelled on**: dates people may already have. They stay in the calendars, shown as cancelled.
- To move one date, put it under **Not on** and add an event of its own.

A month without the date (the 31st) is passed over. The hour stays the same when the clocks change. The calendars list dates two years ahead; any change to an event or a rebuild moves that on, so a site nobody touches for two years needs one.

### Groups and status

- **Group** is a team, section or track. Each group and category gets its own calendar.
- **Status** is scheduled, tentative, cancelled or postponed. Cancel an event people may already have; deleting it takes it off their calendar without a word.

## Import a schedule

**Import a schedule** on the plugin's screen takes a `.csv` (from Excel or Google Sheets, save or download as CSV) or an `.ics` calendar, up to 500 events. To leave The Events Calendar or JEvents, `hax port records <dump> --to events` writes such files from a dump of the old site's database. Nothing is added until you have looked it over.

A CSV needs a row that names its columns, with at least a title and a date. These are read when they are there: title or event, date, time or start time, end time, end date, location or venue, room or field, address, team or group, type or category, notes, status, time zone, id. Times can be written the usual ways, such as `6:00 PM`, `6-7:30 pm` or `18:00`.

The review shows each event as new, changed, the same, left out or not readable, with what to check first:

- **Names that look alike.** "Pegula Community Rink" when you have "Pegula Ice Arena": say whether it is the same place or a new one. Group names are asked about when they look like a slip. Nothing is added until each is answered.
- **Odd dates.** A date without a year, a time that could be morning or evening, and `3/4/2027` when nothing in the file says which way round it is.
- **Titles** that look cut off, and placeholders such as TBD or HOLD, which are added as tentative.
- **Events that are over** are left out unless you ask for them.

Import the same schedule again when it changes: events are updated, not added twice. An event is known by its id when the file has one, and otherwise by its title, day and group, so one that moved to another day comes in as a new event. An event that is no longer in the file stays; cancel or delete it yourself.

## Subscribe

`events.ics` holds every event; `events-group-<name>.ics` and `events-category-<name>.ics` hold one group or category. The block links to the right one. Google Calendar, Apple Calendar and Outlook take the address and pick up changes themselves. How often is up to them: Google can take most of a day.

An address never changes once it is written. If a group is renamed, its old calendar is emptied and the new name gets a new one.

## Static copies

The block and the calendars read generated files, so they work in a static copy. They are as current as the last publish.

## For search engines and agents

Pages that show events, or that an event names as its page, carry schema.org `Event` data. Tentative events are left out. For an event that repeats, that is the next time.

Agents on the page get `events_list_upcoming` and `events_get`. For someone who can edit the site they also get `events_add`, `events_change` and `events_cancel`; the person is asked before each one.

Over MCP, agents a person approved can read events and venues. With write access (the MCP plugin's **Read only** off, and an approval that includes changes) they can also add events and venues and change what an event says. Nobody is asked before each of those calls, so they can't cancel or delete an event, take one of its dates away or change how it repeats. All of it stops when this plugin is turned off.

## What is public

Everything except a file waiting to be looked over, which is kept privately until you add or discard it. Events live in the site's own `_config/data/events/` and in the generated files, like any page. Keep private notes out of descriptions.

## Not here

Sign-ups, tickets and attendance are not part of this plugin.

<!-- implements:start (generated by scripts/plugin-docs.mjs from plugin.yaml and the docblocks in the code; do not edit by hand) -->
## What it implements

| Kind | Name | Runs when | What this plugin does |
|---|---|---|---|
| hook | `config.before.save` | configuration is about to be written (dashboard, `hax plugin config set`, install migration) | Refuses a time zone that is not a known one. |
| hook | `entity.before.create` | an entity is about to be created (any entity type the subscription lists) | Holds a new event or venue to the rules, whoever writes it: a title and a real time, an end that is not before the start, a known zone, status, venue and page; a venue's name only once. |
| hook | `entity.before.update` | an entity is about to be updated | The same rules for a change; an event's sequence goes up, so subscribed calendars take the newer version. |
| hook | `entity.before.delete` | an entity is about to be deleted | Keeps a venue that events still name. |
| hook | `entity.after.create` | the entity was created and stored | Writes the files again after an event or a venue was added. |
| hook | `entity.after.update` | the update was stored | Writes the files again after an event or a venue changed. |
| hook | `entity.after.delete` | the entity was deleted | Writes the files again after an event or a venue was deleted. |
| hook | `config.after.save` | configuration was written; requirements are re-evaluated after this | Writes the files again, which name the site's time zone. |
| hook | `rebuild.after` | managed files were regenerated | Writes events.json and the calendars with everything else the site generates, static publishes included. |
| hook | `describe.before` | the site's machine-readable description is about to be written: the schema.org JSON-LD graph that goes in each page's head (live request, editor preview or static publish) | Adds a schema.org Event for each coming event the page is about or shows in an event-schedule block, the next time of one that repeats. |
| operation | `eventsList` | `GET /x/api/v1/plugins/<id>/events` (anonymous or bearerAuth) | Events in time order with their venues: from now on, or between from and to; one group or category when asked. |
| operation | `eventsCreate` | `POST /x/api/v1/plugins/<id>/events` (bearerAuth + siteTokenHeader) | Adds an event. |
| operation | `eventsGet` | `GET /x/api/v1/plugins/<id>/events/{id}` (anonymous or bearerAuth) | One event with its venue. |
| operation | `eventsUpdate` | `PUT /x/api/v1/plugins/<id>/events/{id}` (bearerAuth + siteTokenHeader) | Changes an event; fields left out stay as they are. |
| operation | `eventsDelete` | `DELETE /x/api/v1/plugins/<id>/events/{id}` (bearerAuth + siteTokenHeader) | Deletes an event. |
| operation | `eventsCancel` | `POST /x/api/v1/plugins/<id>/events/{id}/cancel` (bearerAuth + siteTokenHeader) | Marks an event cancelled, or one date of a repeating event. |
| operation | `eventsVenues` | `GET /x/api/v1/plugins/<id>/venues` (anonymous or bearerAuth) | The site's venues by name. |
| operation | `eventsVenueCreate` | `POST /x/api/v1/plugins/<id>/venues` (bearerAuth + siteTokenHeader) | Adds a venue. |
| operation | `eventsVenueUpdate` | `PUT /x/api/v1/plugins/<id>/venues/{id}` (bearerAuth + siteTokenHeader) | Changes a venue, and with it every event held there. |
| operation | `eventsVenueDelete` | `DELETE /x/api/v1/plugins/<id>/venues/{id}` (bearerAuth + siteTokenHeader) | Deletes a venue no event uses. |
| operation | `eventsScreen` | `GET /x/api/v1/plugins/<id>/screen` (bearerAuth + siteTokenHeader) | The screen Configure opens: a form for one event or venue, and the events and venues the site has. |
| operation | `eventsScreenSave` | `POST /x/api/v1/plugins/<id>/screen` (bearerAuth + siteTokenHeader) | Saves the screen's form: a new event or venue, or changes to the one that is open. |
| operation | `eventsScreenCancel` | `POST /x/api/v1/plugins/<id>/screen/cancel` (bearerAuth + siteTokenHeader) | Marks the events checked on the screen as cancelled. |
| operation | `eventsScreenDelete` | `POST /x/api/v1/plugins/<id>/screen/delete` (bearerAuth + siteTokenHeader) | Deletes the events and venues checked on the screen; a venue that events still use stays. |
| operation | `eventsImport` | `POST /x/api/v1/plugins/<id>/screen/import` (bearerAuth + siteTokenHeader) | Takes a .csv or .ics file to be looked over. |
| operation | `eventsImportAccept` | `POST /x/api/v1/plugins/<id>/screen/import/accept` (bearerAuth + siteTokenHeader) | Adds what the review shows to the site: new venues, new events and changes to ones imported before. |
| operation | `eventsImportDiscard` | `POST /x/api/v1/plugins/<id>/screen/import/discard` (bearerAuth + siteTokenHeader) | Forgets the file that is waiting to be looked over. |
| operation | `eventsAgentAdd` | `POST /x/api/v1/plugins/<id>/agents/events` (bearerAuth + siteTokenHeader) | Adds an event for an agent over MCP, scheduled, or tentative when it says so. |
| operation | `eventsAgentChange` | `PUT /x/api/v1/plugins/<id>/agents/events/{id}` (bearerAuth + siteTokenHeader) | Changes what an event says for an agent over MCP; it can't cancel it, take a date away or change how it repeats. |
| element | `event-schedule` | block |  |
| WebMCP tool | `events_add` |  | Add an event to this site, with its time in the site's own zone unless timeZone says otherwise. It shows on the site's pages and in people's calendars at once. Use repeats for one that happens again instead of adding it many times. Look first with events_list_upcoming, so it is not added twice. |
| WebMCP tool | `events_cancel` |  | Mark an event as cancelled by its uuid. It stays in people's calendars, shown as cancelled. For one date of an event that repeats, give date (the occurrence from events_list_upcoming); without it every date is cancelled. |
| WebMCP tool | `events_change` |  | Change an event by its uuid (from events_get or events_list_upcoming); fields left out stay as they are. A new start or end for one that repeats moves every date: for one date only, add that date to skip and add an event of its own. |
| WebMCP tool | `events_get` |  | Get one event of this site by its uuid (from events_list_upcoming), with its venue. |
| WebMCP tool | `events_list_upcoming` |  | List this site's events in time order with their venue, status and time zone: what is coming up unless from says otherwise. Use group or category for one team, section, track or kind of event. |

Each code row matches a docblock (`Implements hook ...`, `Implements operation ...`) directly above the implementation in `src/nodejs` and `src/php`.
<!-- implements:end -->
