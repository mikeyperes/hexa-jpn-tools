# JPN Tools asset loading

JPN Tools queues front-end assets when a shortcode emits the matching content,
when the related-events component renders, or when the legacy claim directory
is assigned to the current WordPress page. The claim directory queues its
stylesheet before its Elementor overrides so its original layout stays visible. Unrelated public pages and the
WordPress admin receive no JPN front-end assets.

| Asset | Where it loads |
| --- | --- |
| hexa-jpn-frontend | JPN photo grids, banners, event cards and detail pieces, related events, the JPN host directories, calendar, and host map. WordPress prints the registered handle once. |
| hexa-jpn-recently-added | An expiring badge, the event filters, the host directory with event cards, or the JPN calendar. Those views can request badges through AJAX even when the first server render contains none. The claim directory omits event cards and does not load badge assets. |
| hexa-jpn-claim-profile | The claim directory's assigned page, including cached cards, for sites using the legacy Elementor form. |
| hexa-jpn-photo-downloads | The photo downloads toolbar. |
| hexa-jpn-whatsapp-feed | The WhatsApp-style feed shortcode. |
| hexa-jpn-submissions and hexa-jpn-turnstile | Only enabled submission forms and the host profile claim link. The provider script is limited to actual forms. |
| hexa-jpn-host-portal | The host sign-in shortcode for a signed-in host, and the three host-only admin pages. |
| hexa-login-card-css and hexa-jpn-host-signin-css (inline) | Printed beside the signed-out host sign-in card only (Core's dark card styles and the page rule that lets its content column span the container); `style="none"` omits both. |
| hexa-jpn-admin | The event and profile editing screens that display its controls. Notification ZIP links render as links and need no admin script. |

Before the refactor the shared stylesheet and badge assets loaded site-wide.
Check the home, sampled event, sampled host, claim page, an unrelated
WordPress page, and the Notifications tab. Compare the feature samples'
computed layout and styles. The unrelated page should have no JPN handles.
The Notifications tab loads Core field controls and ZIP links, while the
other tabs omit the Notifications field and export markup. LiteSpeed can
combine these handles into public CSS or JS files.
