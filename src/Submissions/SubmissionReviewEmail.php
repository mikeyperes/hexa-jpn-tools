<?php
/** Builds the review subject and editable sections for event and claim emails. */

declare(strict_types=1);

namespace Hexa\JpnTools\Submissions;

use DateTimeImmutable;
use DateTimeZone;
use Hexa\JpnTools\Admin\HostRole;
use Hexa\JpnTools\Events\EventDates;
use Hexa\JpnTools\Hosts\HostDirectory;
use WP_Query;
use WP_User;

final class SubmissionReviewEmail
{
    public const SECTIONS = ['review_host', 'recent_events', 'claimant_details', 'event_details', 'review_flyer', 'duplicate_events'];
    private const SHELL = '<div style="max-width:620px;margin:0 auto;padding:24px 16px;color:#252020;font-family:Arial,sans-serif;font-size:16px;line-height:1.5;overflow-wrap:anywhere;">';
    private const ACTIONS = '<p style="margin:24px 0 12px;"><a href="[approve_link]" style="display:inline-block;padding:12px 24px;margin:0 8px 8px 0;background:#14532d;color:#ffffff;border-radius:6px;text-decoration:none;font-weight:bold;">Approve</a> '
        . '<a href="[deny_link]" style="display:inline-block;padding:12px 24px;margin-bottom:8px;background:#7f1d1d;color:#ffffff;border-radius:6px;text-decoration:none;font-weight:bold;">Deny</a></p>'
        . '<p><a href="[dashboard_link]">Open in dashboard</a></p></div>';

    /** Register each review as its own editable template with shared section names. */
    public static function definitions(): array
    {
        return [
            'claim_review' => ['Profile claim review', [
                'subject' => '[claim_subject_prefix]: [review_host_name] by [sender_name]',
                'body' => self::SHELL . '<h1 style="font-size:25px;margin:0 0 16px;">[claim_subject_prefix]</h1>'
                    . '[review_host][recent_events][claimant_details]' . self::ACTIONS,
            ]],
            'event_review' => ['Event submission review', [
                'subject' => 'Event submission: [title] ([review_host_name]) [event_date]',
                'body' => self::SHELL . '<h1 style="font-size:25px;margin:0 0 16px;">[title]</h1>'
                    . '[review_flyer][event_details][review_host][duplicate_events]' . self::ACTIONS,
            ]],
        ];
    }

    /** Render one record with public host details and links to any duplicate candidates. */
    public function values(array $row): array
    {
        $payload = $row['payload'];
        $fields = $payload['fields'] ?? [];
        $claim = $row['type'] === 'claim';
        $precision = $payload['date_precision'] ?? [];
        $eventStart = $this->date($fields['start_date'] ?? '', $precision['start'] ?? '');
        $eventEnd = $this->date($fields['end_date'] ?? '', $precision['end'] ?? '');
        $typed = $claim ? ($payload['organization'] ?? '') : ($fields['host_name'] ?? '');
        $host = $this->matchHost((int) ($payload['host_id'] ?? $payload['host_user_id'] ?? 0), $claim ? '' : $typed);
        $profile = $host ? (new HostDirectory(new EventDates()))->prepare([$host->ID])[$host->ID] ?? [] : [];
        $hostName = $host ? $host->display_name : ($typed ?: 'Host not provided');
        $submitted = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string) ($row['created_at'] ?? ''), new DateTimeZone('UTC'));
        $submitted = $submitted ? $submitted->setTimezone(new DateTimeZone('-05:00'))->format('M j, Y g:i A') . ' EST' : '';
        $source = match ($payload['source']) {
            'public_form' => 'Website form',
            'host_form' => 'Host portal',
            'email' => 'Email',
            default => (string) $payload['source'],
        };
        $whatsApp = (string) ($payload['whatsapp_number'] ?? '');
        $whatsAppUrl = SubmissionWhatsApp::url($whatsApp);
        $sender = [
            'Name' => esc_html($payload['name']),
            'Email' => esc_html($payload['email']),
            'Phone' => esc_html($payload['phone'] ?? ''),
            'WhatsApp number' => SubmissionWhatsApp::link($whatsApp),
            'Source' => esc_html($source),
            'Submitted' => esc_html($submitted),
        ];

        $instagram = (string) ($payload['instagram'] ?? '');
        $instagramUrl = self::instagramUrl($instagram);
        $flyerId = (int) ($payload['flyer_id'] ?? 0);
        $photo = $profile === [] ? '' : self::hostPhoto((int) $profile['id']);
        if ($payload['source'] === 'email') {
            $sender['Automated reply'] = !empty($payload['reply'])
                ? 'Enabled · SPF, DKIM and DMARC passed.'
                : 'Disabled · Sender authentication could not be verified.';
        }
        return [
            'host_profile_url' => $profile['url'] ?? '',
            'host_photo_url' => $photo,
            'host_area' => $profile['area'] ?? '',
            'host_website_url' => $profile['website'] ?? '',
            'host_instagram' => $profile['instagram'] ?? '',
            'host_instagram_url' => empty($profile['instagram']) ? '' : 'https://www.instagram.com/' . rawurlencode($profile['instagram']) . '/',
            'host_events_total' => (string) ($profile['stats']['total'] ?? ''),
            'host_events_upcoming' => (string) ($profile['stats']['upcoming'] ?? ''),
            'sender_phone' => $payload['phone'] ?? '',
            'sender_whatsapp_number' => $whatsAppUrl === '' ? '' : SubmissionWhatsApp::label($whatsApp),
            'sender_whatsapp_url' => $whatsAppUrl,
            'submission_source' => $source,
            'submitted_time' => $submitted,
            'claim_instagram' => $instagram,
            'claim_instagram_url' => $instagramUrl,
            'claim_message' => $payload['message'] ?? '',
            'claim_email_domain' => $claim ? SubmissionFlags::claimDomainStatus($payload) : '',
            'event_start' => $eventStart,
            'event_end' => $eventEnd,
            'event_venue' => $fields['location_name'] ?? '',
            'event_address' => $fields['location_address'] ?? '',
            'event_rsvp_url' => $fields['external_url'] ?? '',
            'event_description' => $fields['description'] ?? '',
            'event_price' => $fields['price'] ?? '',
            'event_extraction' => self::extractionStatus($payload),
            'flyer_url' => $flyerId > 0 ? (string) wp_get_attachment_url($flyerId) : '',
            'claim_subject_prefix' => $host ? 'Profile claim' : 'New organization claim',
            'review_host_name' => $hostName,
            'event_date' => $this->date((string) ($fields['start_date'] ?? ''), 'date'),
            'review_host' => $this->hostSection($profile, $hostName, $photo),
            'recent_events' => $claim && $host ? $this->recentEvents($host->ID) : '',
            'claimant_details' => $claim ? self::section('Claimant', self::rows($sender + [
                'Email domain' => esc_html(SubmissionFlags::claimDomainStatus($payload)),
                'Instagram profile' => self::link($instagramUrl, '@' . $instagram),
                'Organization website supplied' => self::link($payload['website'] ?? ''),
                'Message' => nl2br(esc_html($payload['message'] ?? '')),
            ])) : '',
            'event_details' => $claim ? '' : self::section('Event details', self::rows(
                $this->eventDetails($payload, true) + $sender,
            )),
            'review_flyer' => self::flyer($flyerId),
            'duplicate_events' => self::duplicates($payload['similar_events'] ?? []),
        ];
    }

    /** Format the same event facts for the web dashboard and email. */
    public function eventDetails(array $payload, bool $html = false): array
    {
        $fields = $payload['fields'] ?? [];
        $precision = $payload['date_precision'] ?? [];
        $start = (string) ($fields['start_date'] ?? '');
        $end = (string) ($fields['end_date'] ?? '');
        $status = self::extractionStatus($payload);
        $facts = [
            'Event name' => $fields['title'] ?? '',
            'Date' => $this->date($start, 'date'),
            'Starts' => $status !== '' && ($precision['start'] ?? '') === 'date' ? '' : $this->date($start, $precision['start'] ?? ''),
            'Ends' => $this->date($end, $precision['end'] ?? ''),
            'Venue' => $fields['location_name'] ?? '',
            'Address' => $fields['location_address'] ?? '',
            'Host or organizer' => $fields['host_name'] ?? '',
            'RSVP or ticket link' => $fields['external_url'] ?? '',
            'Price' => $fields['price'] ?? '',
        ];
        if ($status !== '') {
            $facts = ['Extraction' => $status] + array_map(static fn (string $value): string => $value === '' ? 'Not found' : $value, $facts);
        }
        $details = $facts + ['Description / additional information' => $fields['description'] ?? ''];
        if (!$html) {
            return $details;
        }
        $escaped = array_map(static fn (string $value): string => nl2br(esc_html($value)), $details);
        if (!empty($fields['external_url'])) {
            $escaped['RSVP or ticket link'] = self::link($fields['external_url']);
        }
        return $escaped;
    }

    /** Label the persisted extraction outcome without guessing about older submissions. */
    private static function extractionStatus(array $payload): string
    {
        return match ($payload['extraction_status'] ?? '') {
            'complete' => 'Extracted from flyer or description',
            'failed' => 'Extraction failed',
            default => '',
        };
    }

    /** Link an approved or proposed Instagram handle without treating it as an arbitrary URL. */
    public static function instagramUrl(string $handle): string
    {
        return $handle === '' ? '' : 'https://www.instagram.com/' . rawurlencode($handle) . '/';
    }

    /** Give both Preview and Send me a test complete examples with inert action links. */
    public static function sample(): array
    {
        $image = (string) get_site_icon_url(192);
        return [
            'host_profile_url' => 'https://example.test/author/community-center/',
            'host_photo_url' => $image,
            'host_area' => 'Example neighborhood',
            'host_website_url' => 'https://example.test/',
            'host_instagram' => 'example',
            'host_instagram_url' => 'https://www.instagram.com/example/',
            'host_events_total' => '24',
            'host_events_upcoming' => '2',
            'sender_phone' => '555-0100',
            'sender_whatsapp_number' => '+1 202 555 0147',
            'sender_whatsapp_url' => 'https://wa.me/12025550147',
            'submission_source' => 'Website form',
            'submitted_time' => 'Dec 1, 2030 6:00 PM EST',
            'claim_instagram' => 'example',
            'claim_instagram_url' => 'https://www.instagram.com/example/',
            'claim_message' => 'I manage the center’s events.',
            'claim_email_domain' => 'Matches the host website.',
            'event_start' => 'Dec 12, 2030, 6:00 PM',
            'event_end' => 'Dec 12, 2030, 8:00 PM',
            'event_venue' => 'Example Community Center',
            'event_address' => '100 Example Avenue',
            'event_rsvp_url' => 'https://example.test/rsvp/',
            'event_description' => 'A community dinner with music.',
            'event_price' => '$20',
            'event_extraction' => 'Extracted from flyer or description',
            'flyer_url' => $image,
            'claim_subject_prefix' => 'Profile claim',
            'review_host_name' => 'Example Community Center',
            'event_date' => 'Dec 12, 2030',
            'review_host' => self::section('Host profile', self::image($image, 'Example organization logo', 96) . self::rows([
                'Name' => 'Example Community Center',
                'Profile' => self::link('https://example.test/author/community-center/'),
                'Area' => 'Example neighborhood',
                'Website' => self::link('https://example.test/'),
                'Instagram' => self::link('https://www.instagram.com/example/', '@example'),
                'Events' => '24 total · 2 upcoming',
            ])),
            'recent_events' => self::section('Recent events', '<p>Dec 12, 2030 · ' . self::link('https://example.test/events/community-dinner/', 'Community dinner') . '</p>'),
            'claimant_details' => self::section('Claimant', self::rows([
                'Name' => 'Sam Example', 'Email' => 'sender@example.test', 'Email domain' => 'Matches the host website.',
                'Phone' => '555-0100', 'Instagram profile' => self::link('https://www.instagram.com/example/', '@example'), 'Message' => 'I manage the center’s events.',
                'Source' => 'Website form', 'Submitted' => 'Dec 1, 2030 6:00 PM EST',
            ])),
            'event_details' => self::section('Event details', self::rows([
                'Extraction' => 'Extracted from flyer or description', 'Event name' => 'Community dinner', 'Date' => 'Dec 12, 2030',
                'Starts' => 'Dec 12, 2030, 6:00 PM', 'Ends' => 'Not found', 'Venue' => 'Example Community Center', 'Address' => '100 Example Avenue',
                'RSVP or ticket link' => self::link('https://example.test/rsvp/'), 'Price' => '$20', 'Description / additional information' => 'A community dinner with music.',
                'Name' => 'Sam Example', 'Email' => 'sender@example.test', 'WhatsApp number' => SubmissionWhatsApp::link('12025550147'), 'Source' => 'Website form',
            ])),
            'review_flyer' => self::image($image, 'Sample flyer image', 320),
            'duplicate_events' => self::duplicates([['title' => 'Community dinner', 'url' => 'https://example.test/events/community-dinner/']]),
        ];
    }

    /** Resolve only a selected host or an unambiguous exact organization name. */
    private function matchHost(int $id, string $typed): ?WP_User
    {
        if ($id > 0) {
            $host = get_userdata($id);
            return $host instanceof WP_User && in_array(HostRole::ROLE, $host->roles, true) ? $host : null;
        }
        if ($typed === '' || str_contains($typed, '*')) {
            return null;
        }
        $matches = get_users(['role' => HostRole::ROLE, 'search' => $typed, 'search_columns' => ['display_name'], 'number' => 2]);
        return count($matches) === 1 ? $matches[0] : null;
    }

    /** Show the same public profile information used on the host directory. */
    private function hostSection(array $profile, string $typed, string $photo): string
    {
        if ($profile === []) {
            return self::section('Host profile', '<p>' . esc_html($typed) . ' · No matching profile</p>');
        }
        return self::section('Host profile', self::image($photo, $profile['name'] . ' logo', 96) . self::rows([
            'Name' => esc_html($profile['name']),
            'Profile' => self::link($profile['url']),
            'Area' => esc_html($profile['area'] ?: 'Not listed'),
            'Website' => self::link($profile['website']) ?: 'Not listed',
            'Instagram' => $profile['instagram'] === '' ? 'Not listed' : self::link('https://www.instagram.com/' . rawurlencode($profile['instagram']) . '/', '@' . $profile['instagram']),
            'Events' => sprintf('%d total · %d upcoming', $profile['stats']['total'], $profile['stats']['upcoming']),
        ]));
    }

    /** Use the organization’s uploaded WordPress avatar, or the site logo as a fallback. */
    private static function hostPhoto(int $id): string
    {
        global $wpdb;
        $avatar = (int) get_user_meta($id, $wpdb->get_blog_prefix() . 'user_avatar', true);
        return (string) (wp_get_attachment_image_url($avatar, 'thumbnail') ?: get_site_icon_url(96));
    }

    /** List the next upcoming events followed by the most recent previous events, up to five. */
    private function recentEvents(int $hostId): string
    {
        $limit = 5;
        $today = EventDates::startOfToday();
        $base = ['post_type' => 'event', 'post_status' => 'publish', 'author' => $hostId, 'no_found_rows' => true,
            'meta_key' => 'start_date_timestamp', 'orderby' => ['meta_value_num' => 'ASC', 'ID' => 'ASC']];
        $upcoming = (new WP_Query($base + ['posts_per_page' => $limit, 'meta_query' => [
            ['key' => 'start_date_timestamp', 'type' => 'NUMERIC', 'value' => $today, 'compare' => '>='],
        ]]))->posts;
        $remaining = $limit - count($upcoming);
        $past = $remaining > 0 ? (new WP_Query(array_replace($base, [
            'posts_per_page' => $remaining, 'orderby' => ['meta_value_num' => 'DESC', 'ID' => 'DESC'], 'meta_query' => [
                ['key' => 'start_date_timestamp', 'type' => 'NUMERIC', 'value' => $today, 'compare' => '<'],
            ],
        ])))->posts : [];
        $items = '';
        foreach (array_merge($upcoming, $past) as $event) {
            $ts = (int) get_post_meta($event->ID, 'start_date_timestamp', true);
            $thumb = (string) get_the_post_thumbnail_url($event->ID, 'thumbnail');
            $items .= '<p style="margin:0 0 14px;">' . self::image($thumb, '', 56) . esc_html(wp_date('M j, Y', $ts))
                . ' · ' . self::link((string) get_permalink($event), get_the_title($event)) . '</p>';
        }
        return self::section('Recent events', $items ?: '<p>No published events.</p>');
    }

    /** Link to the submitted attachment and show a scaled image in the message. */
    private static function flyer(int $id): string
    {
        $full = $id > 0 ? (string) wp_get_attachment_url($id) : '';
        if ($full === '') {
            return '';
        }
        $image = (string) (wp_get_attachment_image_url($id, 'medium_large') ?: $full);
        return self::section('Submitted flyer', '<p><a href="' . esc_url($full) . '">' . self::image($image, 'Submitted flyer', 480) . '</a></p>');
    }

    /** Use live URLs for matching published events and staff URLs for pending records. */
    private static function duplicates(array $events): string
    {
        if ($events === []) {
            return '';
        }
        $items = '';
        foreach ($events as $event) {
            $items .= '<li>' . self::link($event['url'], $event['title']) . '</li>';
        }
        return self::section('Likely duplicates', '<ul>' . $items . '</ul>');
    }

    /** Show the event’s local date independently of the review email’s EST submission time. */
    private function date(string $value, string $precision): string
    {
        if ($value === '') {
            return '';
        }
        $dates = new EventDates();
        $parsed = $dates->normalize($value);
        $dateOnly = $precision === 'date' || $parsed['precision'] === 'date';
        return $dates->formatTimestamp($parsed['timestamp'], $dateOnly ? 'M j, Y' : 'M j, Y, g:i A T');
    }

    /** Render one card section with email-client-compatible inline styles. */
    private static function section(string $title, string $content): string
    {
        return '<div style="border-top:1px solid #e1d7d3;margin-top:16px;padding-top:12px;"><h2 style="font-size:18px;margin:0 0 10px;">'
            . esc_html($title) . '</h2>' . $content . '</div>';
    }

    /** Render labeled rows whose values have already been escaped by the caller. */
    private static function rows(array $values): string
    {
        $html = '';
        foreach ($values as $label => $value) {
            $html .= '<p style="margin:0 0 5px;"><strong>' . esc_html($label) . '</strong> · ' . ($value !== '' ? $value : '—') . '</p>';
        }
        return $html;
    }

    /** Use absolute, web-safe links and make the destination visible by default. */
    private static function link(string $url, string $label = ''): string
    {
        $href = esc_url($url, ['https', 'http']);
        return $href === '' ? '' : '<a href="' . $href . '" style="color:#7f1d1d;">' . esc_html($label ?: $url) . '</a>';
    }

    /** Keep images within a narrow screen while sizing logos and thumbnails consistently. */
    private static function image(string $url, string $alt, int $width): string
    {
        $src = esc_url($url, ['https', 'http']);
        return $src === '' ? '' : '<img src="' . $src . '" alt="' . esc_attr($alt) . '" width="' . $width
            . '" style="max-width:100%;height:auto;vertical-align:middle;margin:0 8px 6px 0;">';
    }
}
