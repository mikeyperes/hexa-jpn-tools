# JPN submissions

The public event and claim forms are off until the site's submission setting
is enabled. Render them with `[jpn_submit_event]` and
`[jpn_claim_profile_form]` in the site's pages. A host directory button sends
the selected WordPress host ID to the claim form, and a host's author page
links to the same form with its host selected. A selected organization is
shown as plain text with its uploaded photo or directory initials. The
form checks the selected ID against its nonce and resolves the current
host name on the server. Direct links and invalid selections show a labeled
organization field with help underneath.

The forms use the site's HWS Base Tools Turnstile widget, a WordPress nonce,
and separate IP and sender rate limits. The public form POST and signed
confirmations use front-end WordPress paths, including when wp-admin is restricted. WordPress keeps each distinct intake
in the Core moderated store. A reviewer sees domain and duplicate hints in
Submissions and can approve or deny through the dashboard or a seven-day
signed link. A link opens a cookie-free confirmation page. Only confirming
its button records a decision.

An approved event enters the selected city's Code pending queue with a
stable WordPress submission ID. Website submissions require a JPG, PNG or
WebP flyer up to 10 MB. The original is saved with the submission and
attached to the Code pending record. The optional WhatsApp number is linked
in Submissions and in the review email. The form links to the site’s direct
WhatsApp chat when it is configured. An approved existing-host claim attaches
the claimant fields to that account and sends a WordPress set-password
link with a 48-hour lifetime. An approved unknown organization becomes a
staff-only draft without creating a WordPress login. Denials can include a
reason. All templates, sample previews, and test sends are under Emails.
The test recipient is the site's configured reviewer.

The form wrapper is `.jpn-submission`. Style its `label`, `input`, and
`textarea` elements, `.jpn-submission-note`, `.jpn-submission-status`, and
`.jpn-submission-button`. Use `style="none"` to omit the bundled stylesheet.
The profile link can be styled with `.jpn-profile-claim`. The selected
organization uses `.jpn-claim-selection`, `.jpn-claim-avatar`,
`.jpn-claim-name`, and `.jpn-claim-change`. The manual field uses
`.jpn-claim-help` for its instructions.

Site setup needs an approved reviewer email, a saved managed Turnstile
widget, a Code event intake URL, and matching vault credentials provisioned
through the service owners. Store no credential in the source.


## Review emails

Profile claim review and Event submission review each have their own
editable template on JPN Tools → Emails. The default From is the site's
no-reply address. Reply-To is the submitter's email. Preview uses inert
sample links, and the review messages include a plain-text alternative.

The review sections cover the host profile, recent events, claimant
details, event fields, the flyer, and likely duplicates. Individual fields,
review actions, and the exact dashboard link are also available as
shortcodes in the editor. A claim can include an optional message. Date-only events show a calendar date and timed events show their local time.

## Inbound email

Enable `hexa_jpn_tools_inbound_email_enabled` only after the city has a
configured Code connection. The Code integration signs a request to
`/wp-json/hexa-jpn-inbound/v1/email`, including the exact city, request body,
and timestamp. Email deliveries have a stable receipt identity and use the
same moderation list, review links, and decision templates.

Email can include one JPG, PNG or WebP flyer up to 3 MB. Missing dates stay
blank for Code's pending queue. Automated sender replies require SPF
for MAIL FROM, DKIM and DMARC to pass. Staff review mail retains the sender
Reply-To and shows whether automated replies are enabled.

## Host portal

Hosts and administrators use the site's configured WordPress sign-in
(`/hexa-admin/` in Miami). Hosts land on My Profile and can access
My Events and Submit an Event. The former host sign-in URL permanently
redirects to the configured WordPress sign-in. The dedicated host role
gets basic read access and the three custom tools. Profile saves target the
current user, and My Events is scoped to that user's event authorship.

The logo writes to the avatar metadata already used by the public profile.
Hosts can edit public details and social URLs. Instagram is first and has a
note explaining the daily scan. Only a staff-set `jpn_auto_approve` value
allows a host's signed-in event to skip the WordPress review. The same Code
receipt and email delivery rules apply.
