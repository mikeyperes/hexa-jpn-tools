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
