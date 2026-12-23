# Hexa JPN Tools

> Feature base for HWS Skills. Read before building on this plugin; use or
> extend these features instead of rebuilding them.

**Purpose:** Manages JPN events, host profiles, public listings, and Code integration for the current WordPress site.

**Admin:** WP Admin → Settings → JPN Tools.

**Depends on:** WordPress and bundled Hexa WP Core. Existing Elementor designs use the plugin's shortcodes and queries.

## Design examples and styling

- [Event filters and appearance](docs/event-filters.md)
- [Scope, asset handles and verification](docs/asset-loading.md)
- See the site's event, host, calendar, map, feed, and photo pages for the current designs.

## Features

### Verified Profiles for hosts and members

- **Does** Publishes read-only copies of WordPress hosts and public app profiles through SMP Verified Profiles. Host cards and former author addresses lead to the host page. Member pages use usernames (`/profile/<username>/`), carry noindex and stay out of sitemaps. A public member's page opens the first time it is visited, and a member who makes their profile private in the app loses it at once. Elementor can place the public title (`role`), separate `bio`, photo, links and individual or repeated answers with `[jpn_member_field]`, `[jpn_member_answer]` and `[jpn_member_answers]`. Empty standalone widgets disappear on the public page.
- **Switch** Settings → JPN Tools → Verified Profiles (`hexa_jpn_tools_verified_profiles`). Off by default. Supply the city slug, public API root and excluded usernames for each site.
- **Use** Configure the two types and default template in SMP, then run bounded passes with `wp jpn profiles sync`. Use **JPN Member Photo** (`jpn-member-photo`) in an Elementor Image widget for the remote photo and `[jpn_member_field key="website_label"]` for the website without its scheme or trailing slash. See [setup, Elementor fields, discovery limits and privacy](docs/verified-profiles.md).
- **Extend** Implement `MemberSource` to change discovery independently of public profile reads. The existing JPN claim form remains the only claim action.
- **Code** `src/VerifiedProfiles/ProfileModule.php`, `src/VerifiedProfiles/MemberVisits.php`, `src/Rest/ProfileController.php`, `src/VerifiedProfiles/MemberPhotoTag.php`, `src/VerifiedProfiles/MemberShortcodes.php`, `src/Hosts/HostDirectory.php`, `src/Submissions/SubmissionForms.php`.

### Member event lists

- **Does:** Shows a member's published local events. Upcoming includes going and maybe, past includes going only. Local start labels omit the time for all-day and past events.
- **Switch:** The existing Verified Profiles setting enables the data. Place a grid or shortcode to display it.
- **Use:** Elementor Query IDs `jpn_member_upcoming_events` and `jpn_member_past_events`, or `[jpn_member_events period="upcoming"]` and `[jpn_member_events period="past"]`.
- **Example:** [Loop Item fields, empty sections, shortcode options and unstyled markup](docs/verified-profiles.md#member-events-in-elementor).
- **Code:** `src/VerifiedProfiles/MemberEvents.php`, `src/VerifiedProfiles/MemberEventLoops.php`, `src/VerifiedProfiles/MemberShortcodes.php`.

### JPN Tools dashboard

- **Does:** Opens Submissions, Emails, Notifications, Latest Video, Shortcodes, Verified Profiles, Sitemaps, Update Center and Hexa WP Core under Settings → JPN Tools. Section and status links navigate to their selected views. Old dashboard links retain their selected view and query parameters.
- **Use:** The Notifications tab preserves the stored message fields and exports event photo ZIPs for Today, Tomorrow and the next seven days.
- **Extend:** `hexa_jpn_tools_dashboard_tabs`, `hexa_jpn_tools_render_dashboard_tab`, and `hexa_jpn_tools_dashboard_tab_groups` add and arrange sections.
- **Code:** `src/Admin/Dashboard.php`, `src/Admin/EventExports.php`.

### Events, services, hosts and areas

- **Does:** Registers event and service post types, the area taxonomy, and the existing event and host fields with their stored keys and permalinks.
- **Use:** WordPress Events, Services, and Users. Event time calculations use the site's configured timezone.
- **Code:** `src/ContentTypes/`.

### Host public profile for the app

- **Does:** Each host row of `GET /wp-json/hexa-jpn/v1/settings` carries what the host publishes about itself: website (the profile field, else the address on its account), Instagram, public email, phone, WhatsApp, Facebook, its text and its uploaded photo (`photo`: `url`, `width`, `height`). The account (login) email is never included.
- **Use:** Code.Hexa copies these into the phone app's host pages. A host fills them on My Profile; staff on the user's edit screen.
- **Code:** `src/Rest/HostController.php` (`summary`, `publicProfile`).

### Pages and sitemaps

- **Does:** Catalogs ordinary pages and declares Rank Math recommendations for the plugin's event, service and area sitemaps.
- **Use:** JPN Tools → Sitemaps. The page catalog is available to site setup and preserves existing page designs.
- **Code:** `src/Pages/PageTypes.php`, `src/Sitemaps/SitemapTypes.php`.

### Event cards, dates, photos and flyer

- **Does:** Renders event time and location, RSVP links, host details, recent event badges, photos, and the flyer viewer.
- **Use:** See JPN Tools → Shortcodes for examples, or the Elementor shortcode and query notes below.
- **Style:** `.jpn-ds`, `.jpn-facts`, `.jpn-host`, `.jpn-badges`, `.jpn-flyer`. Use `style="none"` to skip loading the shared style for a supported shortcode.
- **Code:** `src/Frontend/Shortcodes.php`, `src/Hosts/HostDirectory.php`, `src/Events/RecentlyAdded.php`.

### Host directory and Claim a Profile listing

- **Does:** Shares host counts and upcoming dates across the directory, event cards and map. Counts refresh when Core records an event change and at the start of each local day.
- **Use:** `[hexa_search id="jpn_hosts"]` or `[hexa_search id="jpn_hosts_claim"]` for the searchable host directory and claim listing.
- **Code:** `src/Hosts/HostDirectory.php`.

### Event quick filters and live site search

- **Does:** Filters and orders event loops with a single start-date lookup. Paginated grids and Load More retain their result totals.
- **Use:** `[jpn_event_filters]` above the existing Elementor loop, or `[hexa_search id="jpn_site"]` on the search page.
- **Style:** `style="none"` omits the JPN quick-filter styling.
- **Code:** `src/Search/EventFilters.php`, `src/Search/SiteSearch.php`, `src/Events/EventQueries.php`, `src/Events/EventRelations.php`.

### Event calendar and host map

- **Use:** `[hexa_calendar id="jpn_events"]` for the calendar and `[hexa_map id="jpn_hosts"]` for the host map.
- **Switch:** The map opens at the center and zoom stored in `hexa_jpn_map_view`. A site without a saved view starts with the United States.
- **Code:** `src/Events/EventCalendar.php`, `src/Hosts/HostMap.php`.

### WhatsApp-style feed and latest event video

- **Use:** `[jpn_whatsapp_feed]` for the feed and `[jpn_latest_video]` for the current campaign export. The feed uses the site's WordPress name.
- **Code:** `src/Frontend/WhatsAppFeed.php`, `src/Content/LatestVideo.php`.

### Event submissions and profile claims

- **Does:** Saves protected forms locally, displays pending, approved and denied submissions, and sends editable review and decision emails. Event submitters provide name, email and a flyer up to 10 MB. They can include a WhatsApp number and event details, or send the event to the site’s configured WhatsApp number. Code extracts event facts before review. Profile claims collect Instagram, then save the approved handle to the host profile. Private host drafts use the site's existing administrator capability.
- **Switch:** The site's `hexa_jpn_tools_submissions_enabled` setting. Ships off.
- **Use:** `[jpn_submit_event]` and `[jpn_claim_profile_form]`. Administrators use JPN Tools → Submissions and Emails. Host profiles and directory results open a claim form with the organization name and photo (or its initials). Direct visits can enter an organization manually.
- **Style:** See [submissions](docs/submissions.md). Both shortcodes accept `style="none"` and keep the form markup.
- **Code:** `src/Submissions/`, `src/Hosts/ClaimApproval.php`, `src/Hosts/ClaimPassword.php`.

### Review emails

- **Does:** Gives reviewers the host profile, recent events, claimant or event details, flyer and likely duplicates, with an exact dashboard link. An event submitter’s WhatsApp number links directly to their chat. Reply-To uses the submitter's address.
- **Configure:** Edit or preview Profile claim review and Event submission review in JPN Tools → Emails.

### Inbound email

- **Does:** Saves Cloudflare-routed email and its flyer, when supplied, to the same moderation queue. Automated replies require verified sender authentication.
- **Configure:** Enable only on the city's site after its Code endpoint and exact Email Routing rule are ready. See [submission configuration](docs/submissions.md).

### Host portal

- **Does:** Gives a signed-in host My Profile, My Events, and Submit an Event. The host can update their logo, public details, and social accounts. Instagram is the first field because it supplies the event scan.
- **Switch:** The site's `hexa_jpn_tools_host_portal_enabled` setting. Ships off.
- **Use:** Hosts and administrators use the configured WordPress sign-in (`/hexa-admin/` in Miami). Hosts land on My Profile. The existing staff-controlled `jpn_auto_approve` flag skips local review for a signed-in host.
- **Code:** `src/Hosts/HostPortal.php`, `src/Hosts/HostPortalAccess.php`, `src/Hosts/HostProfile.php`.

### Code integration

- **Does:** Exposes the authenticated `hexa-jpn/v1` REST contract for Code.
- **Use:** See the REST operations below.
- **Code:** `src/Rest/`, `src/Security/IntegrationAccess.php`.

## Internals

Hexa WP Core supplies the shared admin tabs, shortcode catalog, sitemaps, updater, AJAX authorization, email templates, and signed actions.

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

The plugin vendors and registers Hexa WordPress Plugin Core. Core owns package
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
