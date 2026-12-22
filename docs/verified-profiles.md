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

`RsvpSource` reads public upcoming city events and the going and maybe responses, including overflow pages. Only public references go to the refresh queue. Signing in alone cannot be detected through these calls. A future authorized discovery source implements `MemberSource` and supplies public references without changing the refresh or removal logic.

The public profile response supplies the username, display name, public answers, links, verification flag, membership date and remote photo URL. New snapshots replace old values. A removed answer, photo or link disappears on refresh. No media file is downloaded. Existing entries keep refreshing after an RSVP withdrawal. Only the profile endpoint's confirmed missing-profile response triggers permanent removal. Network failures, malformed responses and rate limits preserve the prior post. No member account credentials or internal app identifiers are needed.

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
| `role` | `jpn_member_role` | Public answer with the app key `bio` |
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

The repeater stores its row count under `jpn_member_answers`. Core reads its subfields together. The role is separate and appears only once in the existing SMP `biography` alongside the other answers. The SMP `profile_type` stays `person`. Neither legacy field is a shortcode key.

A valid refresh replaces the role and rows, removing withdrawn values. New public questions need no template change in the full list. Contact details and internal identifiers are excluded. A profile lookup requires HTTP 404 and error code `not_found` to remove the managed entry. Message wording has no effect.

To check a refreshed member, run `wp eval-file wp-content/plugins/hexa-jpn-tools/tests/wp-member-fields.php <username>`. The check renders a temporary Image widget in memory, checks missing values, reads the stored values and simulates missing-profile responses without deleting a member.
