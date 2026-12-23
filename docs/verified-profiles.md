# Verified Profiles

## City setup

1. In SMP Verified Profiles, enable the standard profile fields, the default automatic single page and the two content types. Use the default type `profile` for app members and a standard-fields type keyed `host` for hosts. Set the labels and URL bases there. Leave SMP claiming, payments and manager workflows off.
2. In the SMP Sitemaps tab, include hosts and exclude members. The integration also excludes members from native sitemaps, public search, the REST collection and the public archive. Individual member links are public and noindex.
3. In Settings → JPN Tools → Verified Profiles, enter this city's slug, HTTPS app API root including its version, and comma-separated usernames to exclude. Turn on sync only after choosing the source. Do not switch an existing site to another city's API.
4. Run `wp jpn profiles sync` for one pass. The host offset returns to zero after the last batch. Resolve any reported slug collision at the source. The importer leaves an unrelated post untouched. An unchanged public snapshot leaves the post untouched.
5. Check the scheduler with `wp cron event list` for `hexa_jpn_tools_sync_verified_profiles`. Core requests a two-minute interval. Actual runs depend on the site's WordPress cron runner. One pass handles at most 25 host accounts, eight event or attendance pages, eight previously known members and eight newly queued references. Respect the app's anonymous request limit during provisioning.

## Public data and lifecycle

Hosts edit My Profile. Staff edit the WordPress user. The account is the post author, and only the separate public email field supplies email. The host's own logo stays in the media library. Changes on the user form run after the request's fields have been saved. The scheduled sweep catches missed changes. Removing the role or account removes the managed entry.

The directory, event cards, map and claim list use the same host URL. A host's old author page redirects only while its linked post is published. The existing `.jpn-profile-claim` link opens the JPN form. SMP owns the template and markup.

`RsvpSource` reads public upcoming city events and the going and maybe responses, including overflow pages. Only public references go to the refresh queue. A member who never answered an event gets a page when `/profile/<username>/` is first visited: `MemberVisits` asks `/m/user-profile/usernames/{username}`, copies the public profile and shows it. An unknown or private username stays a 404, which the page cache never keeps, and is asked for at most once a minute. A future authorized discovery source implements `MemberSource` and supplies public references without changing the refresh or removal logic.

The public profile response supplies the username, display name, public answers, links, verification flag, membership date and remote photo URL. New snapshots replace old values. A removed answer, photo or link disappears on refresh. No media file is downloaded. Existing entries keep refreshing after an RSVP withdrawal. Only the profile endpoint's confirmed missing-profile response triggers permanent removal. A private profile gives that same response. The app's server announces a changed or hidden member with `POST /wp-json/hexa-jpn/v1/profiles/refresh` (see the [API contract](api-contract.md#members)), so the page goes at once; the scheduled pass catches a missed announcement. Network failures, malformed responses and rate limits preserve the prior post. No member account credentials or internal app identifiers are needed.

## Member fields in Elementor

Use a Shortcode widget in the current member's single template or loop item. Each shortcode works only on a published, managed member in the enabled integration. There is no post ID parameter. Missing values, unknown keys, hosts and drafts return empty text. Put one shortcode alone in its widget to have Hexa WP Core omit the empty widget on the public page. Core keeps widgets visible to editors. It leaves surrounding sections and mixed content alone.

### Remote member photo

In an Elementor Image widget, choose Dynamic Tags → Post → **JPN Member Photo** (`jpn-member-photo`). It supplies the current member's public app URL with an empty attachment ID. No file is downloaded. A missing photo leaves the URL empty so Elementor omits the widget. The `photo` shortcode still returns text or a link.

### Single values

Use `[jpn_member_field key="role"]`. The default `format="text"` returns escaped text, including a photo or link address. For the photo and five web links, `format="link"` returns a plain anchor with the address as its text, for example `[jpn_member_field key="website" format="link"]`. No image, classes, styles or layout elements are added.

| Shortcode key | Stored field | Meaning |
| --- | --- | --- |
| `name` | `post_title` | Public display name, falling back to the username |
| `username` | `_hexa_jpn_tools_member_username` | Public app username |
| `role` or `title` | `jpn_member_role` | Public `title` only, empty when not provided |
| `bio` | `jpn_member_bio` | Public `bio` only |
| `photo` | `photo_gallery[0].url` | Remote public photo URL |
| `member_since` | `_jpn_member_since` | Membership date as supplied by the app |
| `verified` | `_jpn_member_verified` | `1` when verified, otherwise empty |
| `instagram` | `url_instagram` | Instagram URL |
| `website` | `url_website` | Website URL |
| `website_label` | Derived from `url_website` | Use `[jpn_member_field key="website_label"]` for plain text without the scheme or trailing slash, e.g. `michaelperes.com`. Paths are preserved. |
| `facebook` | `url_facebook` | Facebook URL |
| `linkedin` | `url_linkedin` | LinkedIn URL |
| `x` | `url_x` | X URL |

### Questions and answers

- `[jpn_member_answer key="shomer_shabbat" part="question"]` returns the question label, such as Shomer Shabbat.
- `[jpn_member_answer key="shomer_shabbat"]` returns the answer, such as Yes. The default is `part="answer"`.
- `[jpn_member_answer key="shomer_kosher"]` selects a different public answer. Use the app's question key even if the label changes or the rows move.
- `[jpn_member_answers]` repeats all public question and answer pairs in app order, separated by newline characters. A browser may collapse newlines in plain text. Place individual fields in separate widgets when layout matters.

Core group `group_jpn_profile` defines `field_jpn_profile_role` and the `jpn_member_answers` repeater (`field_jpn_profile_answers`). Each row has three subfields.

| Subfield | Core key | Stored name for zero-based row N |
| --- | --- | --- |
| `answer_key` | `field_jpn_profile_answer_key` | `jpn_member_answers_N_answer_key` |
| `question` | `field_jpn_profile_question` | `jpn_member_answers_N_question` |
| `answer` | `field_jpn_profile_answer` | `jpn_member_answers_N_answer` |

The repeater stores its row count under `jpn_member_answers`. Core reads its subfields together. The role and bio are separate and excluded from repeated answers. SMP `biography` still combines both with the other answers in app order. The SMP `profile_type` stays `person`. Neither legacy field is a shortcode key.

A valid refresh replaces the role and rows, removing withdrawn values. New public questions need no template change in the full list. Contact details and internal identifiers are excluded. A profile lookup requires HTTP 404 and error code `not_found` to remove the managed entry. Message wording has no effect.

## Member events in Elementor

The enabled profile refresh reads `/m/jpn-rsvp/people/{ref}` once per eligible profile. No front-end request, script or new schedule is needed. Two Core repeaters, `jpn_member_upcoming` and `jpn_member_past`, store the local event ID, public title, UTC start, venue or area, host and status. A failed, incomplete or rate-limited response leaves both saved lists intact. Valid empty lists remove the saved rows. Only the profile endpoint can remove a member.

Both views require a published, unprotected event on this site. They use its current permalink, featured image and start timestamp. At the start instant a going answer moves to past and a maybe answer disappears. Upcoming runs soonest first and past runs newest first. LiteSpeed tags the profile with its event posts so edits, withdrawals from publication and deletions invalidate the page. Its cache lifetime is capped at the next start. A changed member snapshot purges the member post and its URLs.

### Native Loop Grid

Use the same Loop Item template in both grids. Set Source to Events, Items Per Page to **8**, Pagination to **Load on Click**, button text to **Load more**, and Individual Pagination to **Yes**. Leave exclusions, duplicate avoidance, offsets and date filters off. Each grid retains its page number and reads the outer member or Elementor's local pagination base URL. A missing member or empty selection returns no posts.

- Upcoming Query ID `jpn_member_upcoming_events`. Set Advanced → CSS Classes to `jpn-member-has-upcoming` on the enclosing container to hide its heading and grid together when empty.
- Past Query ID `jpn_member_past_events`. Use `jpn-member-has-past` on the past container. Either class also works on the grid widget alone. Enter class names without a dot. Editing controls remain visible.

Inside the Loop Item use the **current event** for all bindings.

- Title uses Elementor **Post Title**. Link the title or card with **Post URL**.
- Image uses **Featured Image**, resolution **Thumbnail** (150 × 150 on Miami). The grid and list shortcode both set the alt text to the event title without changing the media library.
- `[jpn_event_field key="start_datetime"]` shows Tue, Dec 22 · 6:00 PM or Wed, Jan 13, 2027 · 7:00 PM when the year differs. All-day events omit the time. Past events always show the year and omit the time, for example Thu, Dec 17, 2026. Use `[jpn_event_field key="start_date"]` for that date-only format in either grid. Both follow the site's timezone, America/New_York on Miami.
- `[jpn_event_field key="venue_area"]` shows United Methodist Church, West Palm Beach, or just the area when the venue is absent. A repeated area appears once.
- `[jpn_member_event_maybe]` shows **Maybe** only for that member's upcoming maybe answer. Put it alone in a Shortcode widget for automatic omission when empty.

### Unstyled shortcode lists

Use `[jpn_member_events period="upcoming"]` (the default) and `[jpn_member_events period="past"]`. An empty list returns empty text. Core omits the standalone Shortcode widget on public pages. To hide its surrounding heading as well, use the matching container class above.

For a single value use `[jpn_member_events period="upcoming" index="1" part="title"]`. The first row is 1 by default. Parts are `title`, `date`, `venue`, `host`, `image` (URL), `url` (event page), `status` and `count` (whole list, empty when none). The list uses the local **medium** featured image (within 300 × 300 on Miami) with WordPress responsive attributes and the title as alt text. Missing images, venues and hosts have no placeholder.

The class names below are the styling contract. The past list uses `jpn-member-events--past` in place of `jpn-member-events--upcoming`. No plugin styles or scripts are attached. WordPress supplies the actual image attributes.

```html
<ul class="jpn-member-events jpn-member-events--upcoming">
  <li class="jpn-member-event">
    <a class="jpn-member-event__link" href="/event/grocery-packing-effort/">
      <img class="jpn-member-event__image" src="…" alt="Grocery Packing Effort">
      <span class="jpn-member-event__title">Grocery Packing Effort</span>
    </a>
    <time class="jpn-member-event__date" datetime="2026-12-22T23:00:00Z">Tue, Dec 22 · 6:00 PM</time>
    <span class="jpn-member-event__venue">United Methodist Church</span>
    <span class="jpn-member-event__host">Kohl Jewish Volunteer Center</span>
    <span class="jpn-member-event__status">going</span>
  </li>
</ul>
```

Refresh an existing member alone with `wp jpn profiles sync --member=<username>`. This uses the same worker lock and leaves host synchronization and discovery cursors alone.

To check a refreshed member, run `wp eval-file wp-content/plugins/hexa-jpn-tools/tests/wp-member-fields.php <username>`. The check renders a temporary Image widget in memory, checks missing values, reads the stored values and simulates missing-profile responses without deleting a member.
