# JPN submissions

The public event and claim forms are off until the site's submission setting
is enabled. Render them with `[jpn_submit_event]` and
`[jpn_claim_profile_form]` in the site's pages. A host directory button sends
the selected WordPress host ID to the claim form, and a host's author page
links to the same form with its host selected.

The forms use the site's HWS Base Tools Turnstile widget, a WordPress nonce,
and separate IP and sender rate limits. The public form POST and signed
confirmations use front-end WordPress paths, including when wp-admin is restricted. WordPress keeps each distinct intake
in the Core moderated store. A reviewer sees domain and duplicate hints in
Submissions and can approve or deny through the dashboard or a seven-day
signed link. A link opens a cookie-free confirmation page. Only confirming
its button records a decision.

An approved event enters the selected city's Code pending queue with a
stable WordPress submission ID. An approved existing-host claim attaches
the claimant fields to that account and sends a WordPress set-password
link with a 48-hour lifetime. An approved unknown organization becomes a
staff-only draft without creating a WordPress login. Denials can include a
reason. All templates, sample previews, and test sends are under Emails.
The test recipient is the site's configured reviewer.

The form wrapper is `.jpn-submission`. Style its `label`, `input`, and
`textarea` elements, `.jpn-submission-note`, `.jpn-submission-status`, and
`.jpn-submission-button`. Use `style="none"` to omit the bundled stylesheet.
The profile link can be styled with `.jpn-profile-claim`.

Site setup needs an approved reviewer email, a saved managed Turnstile
widget, a Code event intake URL, and matching vault credentials provisioned
through the service owners. Store no credential in the source.
