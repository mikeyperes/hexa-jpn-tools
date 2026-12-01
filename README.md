# Hexa JPN Tools

Hexa JPN Tools owns each JPN city's WordPress-specific event, host, notification,
shortcode, and Code.Hexa integration behavior. The plugin replaces the legacy
`jpn-structure` plugin without changing its event post type, taxonomies, field
keys, shortcodes, options, or stored content.

## Features

- Hexa WP Core 3.68.0 provides editable email templates and expiring signed confirmations for the submissions workflow.

- PHP's local error log stays on the site and is excluded from Git and new releases.
- Hexa WP Core 3.64.0 registers and edits the existing event and host fields with their original keys.

- Any JPN city site: the plugin names no city. Visible labels (the WhatsApp feed sender and notification, the site search heading) use the site's own name, and photo ZIP downloads are named after the site's domain.
- City timezone: event parsing, calendar filters, current-day boundaries and the integration manifest follow WordPress Settings > General. Date maintenance preserves that setting.
- City map view: the host map opens on the city saved in the option `hexa_jpn_map_view` (`{"center":[lat,lng],"zoom":n}`); without it, the whole United States.

- Events: JPN event post type, fields and the "Recently added" marker for events published in the last 24 hours.
- Timeline pieces: `[jpn_event_date_stack]`, `[jpn_event_place]`, `[jpn_event_facts]`, `[jpn_event_actions]`, `[jpn_event_badges]`, `[jpn_event_time_range]`, `[jpn_event_venue]`, `[jpn_event_host]`, `[jpn_event_field]`, `[jpn_event_recent]`, `[jpn_event_photos]`.
- Event flyer (`[jpn_event_flyer]`): Core ImageZoom thumbnail; on hover a 0.4 s countdown ring, then a preview with an explainer line and the event details beside the flyer (title, when, where, host, short description, clickable RSVP and event page links), in JPN green; it stays open while the pointer is on it and closes when the pointer leaves or on a click outside; click or tap opens the full-screen viewer.
- Hosts: host directory, host profile fields (`[jpn_host_field]`, `[jpn_host_url]`), profile claiming and the host map.
- Events quick filters (`[jpn_event_filters]`): above the Elementor loop with Query ID `jpn_home_upcoming_events`, kids events are hidden until visitors switch on "Show kids events"; visitors also search, pick Today, Tomorrow, This week and/or This month, and tick one or more locations; the loop narrows in place without a page reload and "View more" keeps the filters. Location counts cover upcoming events only and empty locations are hidden. Built on Hexa WP Core's one search; `style="none"` drops the JPN look. Markup: [docs/event-filters.md](docs/event-filters.md).
- Event calendar (today's day is outlined in the accent colour with its date in a filled badge; the event popup has Previous event and Next event buttons with the event's place in the month ("4 of 18"), steps smoothly with the next photo already loaded, and keeps the open event in the address, `?hlb=<event ID>`, so a reload or shared link reopens it), site search, latest events video, upcoming event banner and the WhatsApp feed (`[jpn_whatsapp_feed]`; new messages slide the older ones up without moving the page).
- Code.Hexa REST contract (`hexa-jpn/v1`) for authenticated event and settings sync.

## Identity

- Display name: **Hexa JPN Tools**
- WordPress folder slug: `hexa-jpn-tools`
- Main file: `hexa-jpn-tools.php`
- Canonical basename: `hexa-jpn-tools/hexa-jpn-tools.php`
- PHP namespace: `Hexa\JpnTools`
- Repository: `mikeyperes/hexa-jpn-tools`

## Code.Hexa contract

The authenticated REST namespace is `hexa-jpn/v1`. It uses WordPress's native
Application Password authentication and the dedicated
`manage_jpn_integration` capability. The plugin creates a minimal
`hexa_jpn_integration` role with that capability during activation.

| Method | Endpoint | Purpose |
| --- | --- | --- |
| `GET` | `/wp-json/hexa-jpn/v1/health` | Readiness for the plugin, receipt table, role, and Hexa WP Core |
| `GET` | `/wp-json/hexa-jpn/v1/manifest` | Stable identity, capabilities, authentication, and endpoint discovery |
| `GET` | `/wp-json/hexa-jpn/v1/settings` | Bounded JPN settings, areas, and safe host summaries |
| `GET` | `/wp-json/hexa-jpn/v1/events` | Paginated event collection |
| `GET` | `/wp-json/hexa-jpn/v1/events/{external_ref}` | Event state and durable receipt |
| `PUT` | `/wp-json/hexa-jpn/v1/events/{external_ref}` | Idempotent draft-first event create or update |
| `GET` | `/wp-json/hexa-jpn/v1/operations/{operation_id}` | Durable operation receipt lookup |
| `PATCH` | `/wp-json/hexa-jpn/v1/hosts/{id}` | Bounded host Instagram and moderation settings |

Code.Hexa should use these endpoints instead of database access, HTML scraping,
or WordPress internals. The contract never returns application passwords,
emails, raw host access codes, database credentials, or authentication state.

## Hexa WP Core

The plugin vendors and registers Hexa WordPress Plugin Core (3.29.4: the host
directory runs on WordPress's own user query). Core owns package
selection, plugin update behavior, Core package update behavior, runtime
identity, and shared safety checks. JPN-specific event and host behavior stays
under `Hexa\JpnTools`.

## Host directory

`[hexa_search id="jpn_hosts"]` renders the searchable host directory through
Hexa WP Core's one search (`Hexa\PluginCore\Search`). Core owns the box,
filters, sorting mechanics, infinite loading, the loader and in-place refresh.
`Hexa\JpnTools\Hosts\HostDirectory` owns the profiles `jpn_hosts` and
`jpn_hosts_claim` (Claim a Profile): users with role `host`, prefix and `*`
wildcard matching over name, slug, website, address and Instagram, an area
filter (each area shows how many hosts it holds), an upcoming-events toggle,
Upcoming first / Most events / Recently active / A-Z sorts, event statistics
from one aggregate query, and the one-per-row card.

## Event calendar

`[hexa_calendar id="jpn_events"]` renders the event month calendar through
Hexa WP Core `Calendar`. Core owns the month grid, the bounded month query,
filters, month navigation (12 months back and ahead, `rel="nofollow"`), month
caching, the public REST endpoint
(`/wp-json/hexa-plugin-core/v1/calendar/jpn_events`), and live interaction.
`Hexa\JpnTools\Events\EventCalendar` owns the profile: published events by
`start_date_timestamp`/`end_date_timestamp` in the site's WordPress timezone (date-only events
keep their stored last day), Area / Dates (matching events that run during the
chosen days) / Kids events / Featured filters, and each event's time, title,
area, and badges. Within each day, the profile uses Core's generic sort criteria
to order areas A–Z, then events by their starting date and time (earliest first).
Events without an area follow named areas; continuing events use the same order.
Days are not clickable; each event links to its permalink.

## Site search

The Search page uses Hexa WP Core's one search box,
`[hexa_search id="jpn_site"]`, above Elementor Loop Grids. Each loop carries
the class `hexa-listing-results` and a Query ID: `jpn_search_upcoming` for
ongoing and upcoming events ordered by start time, or `jpn_search_all` for
every public searchable post type. The search results template's Current
Query loop is narrowed without the class. Core refreshes every marked loop in
place with one loader and infinite loading.

`Hexa\JpnTools\Search\SiteSearch` registers the `jpn_site` profile: title,
content, excerpt, slug, public taxonomies, authors, event location fields and
the organizer through the `event_host` user reference. JPN supplies its New
York date cutoff for upcoming events as one compiled meta constraint, avoiding
row-multiplying `WP_Meta_Query` joins. Core's `ElementorPublicTextIndex` also
searches visible text from public Elementor pages and reusable templates. It
refreshes after page and template saves.

Searches such as `24 hours`, `48 hours`, `one week` and `Chabad next 48 hours`
return only events that start in that window or are still running, including
date-only events active on the local day. Core removes only the recognized time
phrase from keyword matching.

Rebuild or inspect that public text source in bounded batches:

```bash
wp hexa-jpn search-index rebuild --dry-run
wp hexa-jpn search-index rebuild
```

The dry run reports only selected post IDs, character counts, change actions,
and before/after SHA-256 hashes. The write stores normalized public text in
`_hexa_elementor_public_text`; it never stores markup, scripts, style content,
tag attributes, form recipients, or raw `_elementor_data`.

## Host map

`[hexa_map id="jpn_hosts"]` renders the host map through Hexa WP Core `Map`.
Core owns geocoding and storing coordinates (user meta `hexa_map_geo`), the
MapLibre map on OpenFreeMap tiles, clustering, the area filter, a right-side
sliding selection panel, entry layout, paging, caching, and interaction.
`Hexa\JpnTools\Hosts\HostMap` owns the profile: users with the `host` role,
their `address` field, and their `area` term as the filter group. Selecting a
pin slides Core's panel in over the right of the map (up from the bottom on
narrow screens) without resizing the map.
`Hexa\JpnTools\Events\AreaMapDetails` supplies upcoming and ongoing events
across all hosts in the selected area, ordered by start date then ID. It uses
`EventQueries::pageBetween()` to count all matching events and load ten per
page, with "Show more events" appending the next page; the host directory's
three-title card limit does not limit the panel.
An unassigned area falls back to the selected host's own events.

Each event row shows a date badge, title, start time (or multi-day range)
and host, Happening now / Featured / Kids & families tags, its featured photo
(or first additional photo), and Details/RSVP links where available. A
location with one event shows it as a featured card that adds the large photo,
stored description, and When/Host/Where/Address facts. Photos and titles keep the existing
event lightbox. Private/password-protected events are excluded. No missing
prices or audience restrictions are inferred.

The detail endpoint is
`/wp-json/hexa-plugin-core/v1/map/jpn_hosts/details/{host_id}`. "Any time"
has no future upper bound and shows upcoming/ongoing events; ended timed
events are excluded, and date-only events remain through their last local day.
A selected date chip also limits sidebar events to its hour window. Hosts
with upcoming events pulse, and `next` (the host's next event start) drives
the "Events in the next 24 hours / 48 hours / 1 week / 2 weeks" chips.
The profile declares `event` as related content, so event edits invalidate
map/detail caches. Colors and optional `--hmap-sidebar-width` are CSS tokens
set in Elementor.

## Latest events video

The campaign video step publishes each export with
`wp hexa-jpn video publish <file.mp4> --caption="<window> · <n> events"`
(`wp hexa-jpn video status` shows the current one). The file goes into the
Media Library and the option fields `jpn_latest_video`,
`jpn_latest_video_updated` and `jpn_latest_video_caption` (Notifications
Dashboard → Latest Video); the previous export this command created is
deleted and LiteSpeed pages tagged `jpn_latest_video` are purged.
`[jpn_latest_video]` renders the player with "Last updated X ago" above it
(Hexa WP Core `RelativeTime`, recomputed in the browser so cached pages stay
accurate). Styling lives in Elementor.

## Elementor queries and shortcodes

| Name | Type | Purpose |
| --- | --- | --- |
| `jpn_home_upcoming_events` | Loop Grid query ID | Upcoming events, soonest first. |
| `jpn_past_events` | Loop Grid query ID | Events that started before today, newest first. |
| `[jpn_event_photos]` | Shortcode | Current event's Additional Photos gallery; renders nothing when empty. |
| `[jpn_event_time_range]` | Shortcode | Current event's time range. |
| `[jpn_event_badges]` | Shortcode | Current event's Featured / Kids badges; renders nothing when neither is set. |
| `[jpn_event_facts]` | Shortcode | Current event's labelled When / Where / Host / Who grid (Facts Card loop item). |
| `[jpn_event_actions]` | Shortcode | Current event's RSVP (registration link, when set) and Details buttons. |

## Verification

```bash
php tests/run.php
php tests/architecture.php
find . -name '*.php' -type f -print0 | xargs -0 -n1 php -l
```

After installation, run the WP-CLI smoke and REST fixtures from the exact live
WordPress root as the site owner:

```bash
wp eval-file wp-content/plugins/hexa-jpn-tools/tests/wp-bootstrap-smoke.php
wp eval-file wp-content/plugins/hexa-jpn-tools/tests/wp-rest-fixture.php
```

The REST fixture creates temporary draft records and removes them in `finally`.
It never publishes an event.

See [docs/architecture.md](docs/architecture.md),
[docs/api-contract.md](docs/api-contract.md), and
[docs/migration-runbook.md](docs/migration-runbook.md).
