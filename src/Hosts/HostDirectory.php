<?php

declare(strict_types=1);

namespace Hexa\JpnTools\Hosts;

use Hexa\JpnTools\Frontend\FrontendAssets;
use Hexa\JpnTools\Shortcodes\ShortcodeCatalog;
use Hexa\JpnTools\Events\EventDates;
use Hexa\JpnTools\Events\RecentlyAdded;
use Hexa\JpnTools\Rest\HostController;
use Hexa\JpnTools\Submissions\SubmissionConfig;
use Hexa\PluginCore\Map\MapLocations;
use Hexa\PluginCore\Search\SearchRegistry;

/**
 * JPN host directory: registers the `jpn_hosts` profile with Hexa WP Core's
 * the one Hexa Core search and supplies JPN-specific data and card markup.
 *
 * Core owns search, filters, sorting mechanics, pagination, and interaction.
 * This class owns host event statistics, the area vocabulary, and the card.
 */
final class HostDirectory
{
    public const PROFILE = 'jpn_hosts';
    public const CLAIM_PROFILE = 'jpn_hosts_claim';
    private const EVENTS_PER_CARD = 3;

    /** @var array<int,array{total:int,upcoming:int,next_ts:int,last_ts:int}>|null */
    private ?array $stats = null;
    private string $statsVersion = '';

    public function __construct(private EventDates $dates)
    {
    }

    public function register(): void
    {
        ShortcodeCatalog::add('jpn_event_host', [$this, 'eventHost'], 'Event host', 'Shows the event host card or a selected value.');
        ShortcodeCatalog::add('jpn_host_field', [$this, 'hostField'], 'Host field', 'Shows a selected public host value.', 'key="website"');
        ShortcodeCatalog::add('jpn_host_url', [$this, 'hostUrl'], 'Host URL', 'Shows a public link for the host in context.');
        add_action('wp_enqueue_scripts', [$this, 'enqueueClaimScript']);
        if (!class_exists(SearchRegistry::class)) {
            return;
        }

        $config = [
            'source' => 'users',
            'roles' => ['host'],
            'fields' => ['display_name', 'nicename', 'url'],
            'meta_keys' => ['address', 'instagram_url', 'instagram_handle', 'website', 'description'],
            'term_logic' => 'all',
            'word_matching' => 'prefix',
            'wildcards' => true,
            'min_chars' => 2,
            'per_page' => 12,
            'filters' => [
                'area' => [
                    'type' => 'meta',
                    'meta_key' => 'area',
                    'compare' => 'serialized',
                    'label' => __('Area', 'hexa-jpn-tools'),
                    'all_label' => __('All areas', 'hexa-jpn-tools'),
                    'options' => [$this, 'areaOptions'],
                ],
                'upcoming' => [
                    'type' => 'callback',
                    'control' => 'toggle',
                    'label' => __('Has upcoming events', 'hexa-jpn-tools'),
                    'apply' => [$this, 'hostsWithUpcoming'],
                ],
            ],
            'sorts' => [
                'active' => ['type' => 'callback', 'label' => __('Upcoming first', 'hexa-jpn-tools'), 'callback' => [$this, 'sortActive']],
                'events' => ['type' => 'callback', 'label' => __('Most events', 'hexa-jpn-tools'), 'callback' => [$this, 'sortByEvents']],
                'recent' => ['type' => 'callback', 'label' => __('Recently active', 'hexa-jpn-tools'), 'callback' => [$this, 'sortRecent']],
                'name' => ['type' => 'field', 'field' => 'name', 'label' => __('Name A–Z', 'hexa-jpn-tools')],
            ],
            'default_sort' => 'active',
            'prepare' => [$this, 'prepare'],
            'render_item' => [$this, 'renderCard'],
            'labels' => [
                'search' => __('Search hosts', 'hexa-jpn-tools'),
                'placeholder' => __('Name, venue, neighborhood… (try chab*)', 'hexa-jpn-tools'),
                'empty' => __('No hosts match your search. Try fewer words or clear a filter.', 'hexa-jpn-tools'),
                'results_one' => __('%d host', 'hexa-jpn-tools'),
                'results_many' => __('%d hosts', 'hexa-jpn-tools'),
            ],
            'cache_ttl' => 300,
            'cache_version' => $this->statsVersion(),
            'class' => 'jpn-hosts-directory',
        ];
        SearchRegistry::register(self::PROFILE, $config);
        ShortcodeCatalog::profile('jpn_hosts', 'hexa_search', self::PROFILE, 'Host directory', 'Shows the searchable host listing.');
        ShortcodeCatalog::profile('jpn_hosts_claim', 'hexa_search', self::CLAIM_PROFILE, 'Claim directory', 'Shows the host list on the Claim a Profile page.');

        // Claim a profile: the same search, with a compact card that links to the selected claim form.
        SearchRegistry::register(self::CLAIM_PROFILE, array_merge($config, [
            'render_item' => [$this, 'renderClaimCard'],
            'load_mode' => 'load_more',
            'labels' => array_merge($config['labels'], [
                'search' => __('Find your organization', 'hexa-jpn-tools'),
                'placeholder' => __('Organization, synagogue or venue name', 'hexa-jpn-tools'),
            ]),
            'class' => 'jpn-hosts-directory jpn-claim-directory',
        ]));
    }

    /**
     * Loads the claim form script on any page that shows the claim directory. Checked from the
     * page itself, because cached directory results skip the card renderer.
     */
    public function enqueueClaimScript(): void
    {
        $id = (int) get_queried_object_id();
        if ($id <= 0 || !is_singular()) {
            return;
        }
        $source = (string) get_post_field('post_content', $id) . (string) get_post_meta($id, '_elementor_data', true);
        if (str_contains($source, self::CLAIM_PROFILE)) {
            // Summary: keep the scoped directory stylesheet ahead of Elementor's page styles.
            // Issue: footer loading made the plugin button CSS override the existing claim layout.
            // Solution: enqueue early only when the configured claim directory is used on this page.
            // Test: the Claim a Profile browser style comparison.
            FrontendAssets::enqueueStyle();
            wp_enqueue_script('hexa-jpn-claim-profile', HEXA_JPN_TOOLS_PLUGIN_URL . 'assets/claim-profile.js', [], HEXA_JPN_TOOLS_VERSION, true);
        }
    }

    /** @return array<string,string> term_id => name, for areas actually used by hosts. */
    public function areaOptions(): array
    {
        $terms = get_terms(['taxonomy' => 'area', 'hide_empty' => false, 'orderby' => 'name', 'order' => 'ASC']);
        if (!is_array($terms)) {
            return [];
        }

        $used = $this->usedAreaIds();
        $options = [];
        foreach ($terms as $term) {
            if (isset($used[(int) $term->term_id])) {
                $options[(string) $term->term_id] = (string) $term->name;
            }
        }

        return $options;
    }

    /** @return int[]|null */
    public function hostsWithUpcoming(string $value): ?array
    {
        if ($value !== '1') {
            return null;
        }

        return array_keys(array_filter($this->stats(), static fn (array $row): bool => $row['upcoming'] > 0));
    }

    /** Hosts with upcoming events first (soonest next event), then most recently active, then inactive A–Z (input order). @param int[] $ids @return int[] */
    public function sortActive(array $ids): array
    {
        $stats = $this->stats();
        $position = array_flip($ids);
        usort($ids, static function (int $a, int $b) use ($stats, $position): int {
            $sa = $stats[$a] ?? null;
            $sb = $stats[$b] ?? null;
            $ua = $sa && $sa['upcoming'] > 0;
            $ub = $sb && $sb['upcoming'] > 0;
            if ($ua !== $ub) {
                return $ua ? -1 : 1;
            }
            if ($ua && $ub && $sa['next_ts'] !== $sb['next_ts']) {
                return $sa['next_ts'] <=> $sb['next_ts'];
            }
            $la = $sa['last_ts'] ?? 0;
            $lb = $sb['last_ts'] ?? 0;
            if ($la !== $lb) {
                return $lb <=> $la;
            }

            return $position[$a] <=> $position[$b];
        });

        return $ids;
    }

    /** @param int[] $ids @return int[] */
    public function sortByEvents(array $ids): array
    {
        return $this->sortByMetric($ids, 'total');
    }

    /** @param int[] $ids @return int[] */
    public function sortRecent(array $ids): array
    {
        $stats = $this->stats();
        $position = array_flip($ids);
        usort($ids, static function (int $a, int $b) use ($stats, $position): int {
            $ra = max($stats[$a]['last_ts'] ?? 0, ($stats[$a]['upcoming'] ?? 0) > 0 ? ($stats[$a]['next_ts'] ?? 0) : 0);
            $rb = max($stats[$b]['last_ts'] ?? 0, ($stats[$b]['upcoming'] ?? 0) > 0 ? ($stats[$b]['next_ts'] ?? 0) : 0);

            return $rb <=> $ra ?: $position[$a] <=> $position[$b];
        });

        return $ids;
    }

    /**
     * Batch data for one results page: host profile fields plus up to three
     * upcoming (or, failing that, most recent) events per host.
     *
     * @param int[] $ids
     * @return array<int,array<string,mixed>>
     */
    public function prepare(array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }

        cache_users($ids);
        do_action('hexa_jpn_tools_prepare_host_links', $ids);
        $stats = $this->stats();
        $events = $this->cardEvents($ids);
        $areaNames = [];
        $data = [];

        foreach ($ids as $id) {
            $summary = HostController::summary($id);
            if ($summary === []) {
                continue;
            }
            $user = get_userdata($id);
            $areaId = (int) ($summary['area_term_id'] ?? 0);
            if ($areaId > 0 && !isset($areaNames[$areaId])) {
                $term = get_term($areaId, 'area');
                $areaNames[$areaId] = $term && !is_wp_error($term) ? (string) $term->name : '';
            }
            $website = (string) ($summary['website'] ?: ($user ? $user->user_url : ''));
            $address = trim((string) preg_replace('/\s+/u', ' ', wp_strip_all_tags((string) get_user_meta($id, 'address', true))));

            $data[$id] = [
                'id' => $id,
                'name' => (string) $summary['display_name'],
                'url' => get_author_posts_url($id, (string) $summary['slug']),
                'area' => $areaId > 0 ? $areaNames[$areaId] : '',
                'address' => mb_substr($address, 0, 90),
                'website' => $website,
                'instagram' => (string) ($summary['instagram_handle'] ?? ''),
                                'description' => trim((string) preg_replace('/\s+/u', ' ', wp_strip_all_tags($user ? (string) $user->description : ''))),
                'contact' => HostContact::preferred($id),
                'stats' => $stats[$id] ?? ['total' => 0, 'upcoming' => 0, 'next_ts' => 0, 'last_ts' => 0],
                'events' => $events[$id] ?? [],
            ];
        }

        return $data;
    }

    /**
     * `[jpn_event_host]`: the current event's host as a full card (photo, bio, links,
     * preferred contact, events); nothing when the event has no host.
     */
    public function eventHost(): string
    {
        $eventId = (int) get_the_ID();
        if ($eventId <= 0 || get_post_type($eventId) !== 'event') {
            return '';
        }
        $hostId = (int) get_post_meta($eventId, 'event_host', true) ?: (int) get_post_field('post_author', $eventId);
        $host = $hostId > 0 ? ($this->prepare([$hostId])[$hostId] ?? []) : [];

        return $this->card($hostId, $host, true);
    }

    /** Scalar current-author profile value for native Elementor dynamic controls. */
    public function hostField(array|string $attributes = []): string
    {
        $attributes = shortcode_atts(['key' => ''], $attributes, 'jpn_host_field');
        $hostId = HostContext::currentAuthorId();
        $user = $hostId > 0 ? get_userdata($hostId) : false;
        if (!$user) {
            return '';
        }

        $key = sanitize_key((string) $attributes['key']);
        $summary = HostController::summary($user);
        $stats = $this->statsFor($hostId);
        $website = trim((string) $user->user_url) ?: trim((string) get_user_meta($hostId, 'website', true));
        $handle = trim((string) ($summary['instagram_handle'] ?? ''));
        $value = match ($key) {
            'name' => (string) $user->display_name,
            'first_name' => (string) $user->first_name,
            'last_name' => (string) $user->last_name,
            'description' => trim((string) preg_replace('/\s+/u', ' ', wp_strip_all_tags((string) $user->description))),
            'address' => $this->userMetaText($hostId, 'address'),
            'area' => $this->hostAreaNames($hostId),
            'email' => is_email($this->userMetaText($hostId, 'email')) ? $this->userMetaText($hostId, 'email') : '',
            'website' => $this->httpsUrl($website),
            'website_label' => $this->websiteLabel($website),
            'facebook' => $this->httpsUrl($this->userMetaText($hostId, 'facebook_url')),
            'instagram' => $handle !== '' ? 'https://www.instagram.com/' . rawurlencode($handle) . '/' : '',
            'instagram_handle' => $handle !== '' ? '@' . $handle : '',
            'avatar_url' => HostAvatar::url($hostId, 'large'),
            'event_count' => (string) $stats['total'],
            'upcoming_count' => (string) $stats['upcoming'],
            'past_count' => (string) $stats['past'],
            'next_event_date' => $stats['next_ts'] > 0 ? $this->dates->formatTimestamp($stats['next_ts'], 'M j') : '',
            'member_since' => $user->user_registered !== '' ? wp_date('M Y', strtotime($user->user_registered . ' UTC'), $this->dates->timezone()) : '',
            default => '',
        };

        return in_array($key, ['website', 'facebook', 'instagram', 'avatar_url'], true)
            ? esc_url($value)
            : esc_html($value);
    }

    /** Scalar current-author action URL for native Elementor button/link controls. */
    public function hostUrl(array|string $attributes = []): string
    {
        $attributes = shortcode_atts(['key' => ''], $attributes, 'jpn_host_url');
        $hostId = HostContext::currentAuthorId();
        $user = $hostId > 0 ? get_userdata($hostId) : false;
        if (!$user) {
            return '';
        }

        $key = sanitize_key((string) $attributes['key']);
        $summary = HostController::summary($user);
        $email = $this->userMetaText($hostId, 'email');
        $address = $this->userMetaText($hostId, 'address');
        $website = trim((string) $user->user_url) ?: $this->userMetaText($hostId, 'website');
        $handle = trim((string) ($summary['instagram_handle'] ?? ''));
        $value = match ($key) {
            'email' => is_email($email) ? 'mailto:' . $email : '',
            'website' => $this->httpsUrl($website),
            'facebook' => $this->httpsUrl($this->userMetaText($hostId, 'facebook_url')),
            'instagram' => $handle !== '' ? 'https://www.instagram.com/' . rawurlencode($handle) . '/' : '',
            'maps' => $address !== '' ? 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($address) : '',
            default => '',
        };

        return esc_url($value, ['http', 'https', 'mailto']);
    }

    /** @return array{total:int,upcoming:int,past:int,next_ts:int,last_ts:int} */
    public function statsFor(int $hostId): array
    {
        $stats = $this->stats()[$hostId] ?? ['total' => 0, 'upcoming' => 0, 'next_ts' => 0, 'last_ts' => 0];
        $stats['past'] = max(0, $stats['total'] - $stats['upcoming']);

        return $stats;
    }

    /**
     * One directory result. Core's search calls this with extra arguments (the request),
     * so the card variant lives in card(), not in this callback's signature.
     *
     * @param array<string,mixed> $host
     */
    public function renderCard(int $id, array $host): string
    {
        return $this->card($id, $host, false);
    }

    /**
     * Claim a profile card: the directory card without events or bio, with one action that
     * hands this host to the claim form on the page.
     *
     * @param array<string,mixed> $host
     */
    public function renderClaimCard(int $id, array $host): string
    {
        return $this->card($id, $host, false, true);
    }

    /**
     * One host card: the directory result, or with $feature the larger card on an event page.
     *
     * @param array<string,mixed> $host
     */
    private function card(int $id, array $host, bool $feature, bool $claim = false): string
    {
        if ($host === []) {
            return '';
        }

        $name = (string) $host['name'];
        $url = (string) $host['url'];
        $stats = $host['stats'];
        $upcoming = (int) $stats['upcoming'];

        $avatar = HostAvatar::url($id, 'medium');
        $media = $avatar !== ''
            ? '<img' . ($this->avatarIsSquare($id) ? '' : ' class="jpn-host__logo"') . ' src="' . esc_url($avatar) . '" alt="' . esc_attr($feature ? $name : '') . '" loading="lazy" width="' . ($feature ? 160 : 96) . '" height="' . ($feature ? 160 : 96) . '">'
            : '<span class="jpn-host__monogram" aria-hidden="true">' . esc_html(HostAvatar::initials($name)) . '</span>';

        $meta = [];
        if ($host['area'] !== '') {
            $meta[] = '<span class="jpn-host__chip jpn-host__chip--area">' . esc_html((string) $host['area']) . '</span>';
        }
        if ($host['address'] !== '') {
            $meta[] = '<span class="jpn-host__chip">' . esc_html((string) $host['address']) . '</span>';
        }
        if ($host['website'] !== '') {
            $domain = (string) preg_replace('#^www\.#i', '', (string) wp_parse_url((string) $host['website'], PHP_URL_HOST));
            if ($domain !== '') {
                $meta[] = '<a class="jpn-host__chip jpn-host__chip--link" href="' . esc_url((string) $host['website']) . '" target="_blank" rel="noopener nofollow">' . esc_html($domain) . '</a>';
            }
        }
        if ($host['instagram'] !== '') {
            $meta[] = '<a class="jpn-host__chip jpn-host__chip--link" href="' . esc_url('https://www.instagram.com/' . rawurlencode((string) $host['instagram']) . '/') . '" target="_blank" rel="noopener nofollow">@' . esc_html((string) $host['instagram']) . '</a>';
        }

        $eventsHtml = '';
        if (!$claim && $host['events'] !== []) {
            $label = $upcoming > 0 ? __('Upcoming', 'hexa-jpn-tools') : __('Recent events', 'hexa-jpn-tools');
            $eventsHtml = '<div class="jpn-host__events"><p class="jpn-host__events-label">' . esc_html($label) . '</p><ul>';
            foreach ($host['events'] as $event) {
                $eventsHtml .= '<li' . ($event['upcoming'] ? ' class="is-upcoming"' : '') . '><a href="' . esc_url($event['url']) . '">'
                    . '<time datetime="' . esc_attr(gmdate('c', $event['ts'])) . '">' . esc_html($this->dates->formatTimestamp($event['ts'], 'M j')) . '</time>'
                    . '<span>' . RecentlyAdded::marker((int) $event['id'], 'jpn-new jpn-new--inline', true) . esc_html($event['title']) . '</span></a></li>';
            }
            $eventsHtml .= '</ul></div>';
        }

        if ($upcoming > 0 && $stats['next_ts'] > 0) {
            $when = sprintf(__('Next: %s', 'hexa-jpn-tools'), $this->dates->formatTimestamp((int) $stats['next_ts'], 'D, M j'));
        } elseif ($stats['last_ts'] > 0) {
            $when = sprintf(__('Last: %s', 'hexa-jpn-tools'), $this->dates->formatTimestamp((int) $stats['last_ts'], 'M j, Y'));
        } else {
            $when = __('No events yet', 'hexa-jpn-tools');
        }

        $bio = !$claim && (string) ($host['description'] ?? '') !== '' ? '<p class="jpn-host__bio">' . esc_html((string) $host['description']) . '</p>' : '';
        $contact = is_array($host['contact'] ?? null)
            ? '<a class="jpn-host__contact jpn-host__contact--' . esc_attr((string) $host['contact']['method']) . '" href="' . esc_url((string) $host['contact']['url']) . '"'
                . ((string) $host['contact']['value'] !== '' ? ' title="' . esc_attr((string) $host['contact']['value']) . '"' : '')
                . (str_starts_with((string) $host['contact']['url'], 'http') ? ' target="_blank" rel="noopener nofollow"' : '') . '>'
                . esc_html((string) $host['contact']['label']) . '</a>'
            : '';

        $facts = '<div class="jpn-host__facts">'
            . '<div class="jpn-host__stats">'
            . '<p class="jpn-host__stat"><b>' . esc_html(number_format_i18n((int) $stats['total'])) . '</b><span>' . esc_html(_n('event', 'events', (int) $stats['total'], 'hexa-jpn-tools')) . '</span></p>'
            . '<p class="jpn-host__stat' . ($upcoming > 0 ? ' is-live' : '') . '"><b>' . esc_html(number_format_i18n($upcoming)) . '</b><span>' . esc_html__('upcoming', 'hexa-jpn-tools') . '</span></p>'
            . '</div>'
            . '<p class="jpn-host__when">' . esc_html($when) . '</p>'
            . '</div>';

        return '<article class="jpn-host' . ($feature ? ' jpn-host--feature' : '') . ($claim ? ' jpn-host--claim' : '') . ($upcoming > 0 ? ' has-upcoming' : '') . '">'
            . ($feature ? '<p class="jpn-host__kicker">' . esc_html__('Host', 'hexa-jpn-tools') . '</p>' : '')
            . '<a class="jpn-host__media" href="' . esc_url($url) . '" tabindex="-1" aria-hidden="true">' . $media . '</a>'
            . '<div class="jpn-host__main">'
            . '<h3 class="jpn-host__name"><a href="' . esc_url($url) . '">' . esc_html($name) . '</a></h3>'
            . ($meta !== [] ? '<div class="jpn-host__meta">' . implode('', $meta) . '</div>' : '')
            . ($feature ? $facts : '')
            . $bio
            . $eventsHtml
            . '</div>'
            . '<div class="jpn-host__side">'
            . ($feature ? '' : $facts)
            . '<div class="jpn-host__actions">'
            . ($claim
                ? '<a class="jpn-host__cta jpn-host__claim" href="' . esc_url(SubmissionConfig::claimUrl($id)) . '" data-jpn-claim="' . esc_attr($name) . '" data-jpn-claim-url="' . esc_url($url) . '">' . esc_html__('Claim this profile', 'hexa-jpn-tools') . '</a>'
                : $contact . '<a class="jpn-host__cta" href="' . esc_url($url) . '">' . esc_html__('View host', 'hexa-jpn-tools') . '</a>')
            . '</div>'
            . '</div>'
            . '</article>';
    }

    /** Keep Core's directory and map payloads on the same event revision and local day. */
    public function statsVersion(): string
    {
        return md5(HEXA_JPN_TOOLS_VERSION . '|' . (int) has_action('hexa_jpn_tools_prepare_host_links') . '|' . MapLocations::generation() . '|' . EventDates::startOfToday());
    }

    /**
     * Event statistics for every host with events, from one aggregate query.
     *
     * @return array<int,array{total:int,upcoming:int,next_ts:int,last_ts:int}>
     */
    private function stats(): array
    {
        // Summary: share one host aggregate across page builds until local midnight.
        // Issue: request-only memoization rescanned all events for every host card page.
        // Solution: Core advances the map generation after event saves, trash and metadata
        // changes. Bypass stored results during that write and isolate concurrent rebuilds.
        $version = $this->statsVersion();
        $writing = has_action('shutdown', [MapLocations::class, 'bump']) !== false;
        if (!$writing && $this->stats !== null && $this->statsVersion === $version) {
            return $this->stats;
        }

        $key = 'hexa_jpn_host_stats_' . $version;
        $cached = $writing ? false : get_transient($key);
        if (is_array($cached)) {
            $this->statsVersion = $version;
            return $this->stats = $cached;
        }

        global $wpdb;
        [$today, $tomorrow] = $this->dates->calendarWindow('today');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT p.post_author AS host_id,
                    COUNT(*) AS total,
                    SUM(CAST(m.meta_value AS SIGNED) >= %d) AS upcoming,
                    MIN(CASE WHEN CAST(m.meta_value AS SIGNED) >= %d THEN CAST(m.meta_value AS SIGNED) END) AS next_ts,
                    MAX(CASE WHEN CAST(m.meta_value AS SIGNED) < %d THEN CAST(m.meta_value AS SIGNED) END) AS last_ts
             FROM {$wpdb->posts} p
             LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = 'start_date_timestamp'
             WHERE p.post_type = 'event' AND p.post_status = 'publish' AND p.post_author > 0
             GROUP BY p.post_author",
            $today,
            $today,
            $today
        ), ARRAY_A);

        if ($wpdb->last_error !== '' || !is_array($rows)) {
            return [];
        }

        $this->statsVersion = $version;
        $this->stats = [];
        foreach ($rows as $row) {
            $this->stats[(int) $row['host_id']] = [
                'total' => (int) $row['total'],
                'upcoming' => (int) $row['upcoming'],
                'next_ts' => (int) $row['next_ts'],
                'last_ts' => (int) $row['last_ts'],
            ];
        }

        if (!$writing) {
            set_transient($key, $this->stats, max(1, $tomorrow - time()));
        }

        return $this->stats;
    }

    /**
     * Up to EVENTS_PER_CARD events per host: the soonest upcoming ones, or the
     * most recent past ones when the host has nothing upcoming.
     *
     * @param int[] $ids
     * @return array<int,array<int,array{url:string,title:string,ts:int,upcoming:bool}>>
     */
    private function cardEvents(array $ids): array
    {
        global $wpdb;
        [$today] = $this->dates->calendarWindow('today');
        $in = implode(',', array_map('intval', $ids));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT host_id, ID, ts, is_upcoming FROM (
                SELECT p.post_author AS host_id, p.ID, CAST(m.meta_value AS SIGNED) AS ts,
                       (CAST(m.meta_value AS SIGNED) >= %d) AS is_upcoming,
                       MAX(CAST(m.meta_value AS SIGNED) >= %d) OVER (PARTITION BY p.post_author) AS host_has_upcoming,
                       ROW_NUMBER() OVER (
                           PARTITION BY p.post_author
                           ORDER BY (CAST(m.meta_value AS SIGNED) >= %d) DESC,
                                    CASE WHEN CAST(m.meta_value AS SIGNED) >= %d THEN CAST(m.meta_value AS SIGNED) END ASC,
                                    CAST(m.meta_value AS SIGNED) DESC, p.ID DESC
                       ) AS rn
                FROM {$wpdb->posts} p
                INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = 'start_date_timestamp'
                WHERE p.post_type = 'event' AND p.post_status = 'publish' AND p.post_author IN ({$in})
            ) ranked WHERE rn <= %d AND (is_upcoming = 1 OR host_has_upcoming = 0) ORDER BY host_id, rn",
            $today,
            $today,
            $today,
            $today,
            self::EVENTS_PER_CARD
        ), ARRAY_A);

        $postIds = array_map(static fn (array $row): int => (int) $row['ID'], (array) $rows);
        if ($postIds !== []) {
            _prime_post_caches($postIds, false, false);
        }

        $events = [];
        foreach ((array) $rows as $row) {
            $postId = (int) $row['ID'];
            $events[(int) $row['host_id']][] = [
                'id' => $postId,
                'url' => (string) get_permalink($postId),
                'title' => wp_strip_all_tags(get_the_title($postId)),
                'ts' => (int) $row['ts'],
                'upcoming' => (bool) (int) $row['is_upcoming'],
            ];
        }

        return $events;
    }

    /** @param int[] $ids @return int[] */
    private function sortByMetric(array $ids, string $metric): array
    {
        $stats = $this->stats();
        $position = array_flip($ids);
        usort($ids, static fn (int $a, int $b): int => (($stats[$b][$metric] ?? 0) <=> ($stats[$a][$metric] ?? 0)) ?: $position[$a] <=> $position[$b]);

        return $ids;
    }

    /** @return array<int,true> */
    private function usedAreaIds(): array
    {
        global $wpdb;
        $values = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT um.meta_value FROM {$wpdb->usermeta} um
             INNER JOIN {$wpdb->usermeta} cap ON cap.user_id = um.user_id AND cap.meta_key = %s AND cap.meta_value LIKE %s
             WHERE um.meta_key = 'area' AND um.meta_value <> ''",
            $wpdb->get_blog_prefix() . 'capabilities',
            '%' . $wpdb->esc_like('"host"') . '%'
        ));

        $used = [];
        foreach ((array) $values as $value) {
            foreach ((array) maybe_unserialize($value) as $termId) {
                if (is_numeric($termId) && (int) $termId > 0) {
                    $used[(int) $termId] = true;
                }
            }
        }

        return $used;
    }

    private function userMetaText(int $hostId, string $key): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', wp_strip_all_tags((string) get_user_meta($hostId, $key, true))));
    }

    private function hostAreaNames(int $hostId): string
    {
        $raw = get_user_meta($hostId, 'area', true);
        $ids = is_array($raw) ? $raw : (array) maybe_unserialize($raw);
        $names = [];
        foreach (array_values(array_unique(array_filter(array_map('intval', $ids)))) as $termId) {
            $term = get_term($termId, 'area');
            if ($term && !is_wp_error($term)) {
                $names[] = html_entity_decode((string) $term->name, ENT_QUOTES, 'UTF-8');
            }
        }

        return implode(', ', $names);
    }

    private function httpsUrl(string $value): string
    {
        $value = trim($value);
        if ($value !== '' && !preg_match('#^https?://#i', $value)) {
            $value = 'https://' . ltrim($value, '/');
        }

        return (string) esc_url_raw($value, ['http', 'https']);
    }

    private function websiteLabel(string $value): string
    {
        $url = $this->httpsUrl($value);
        $host = (string) wp_parse_url($url, PHP_URL_HOST);

        return (string) preg_replace('#^www\.#i', '', $host);
    }

    /** Non-square logos get an inset so the round frame never clips them. */
    private function avatarIsSquare(int $userId): bool
    {
        global $wpdb;
        $meta = wp_get_attachment_metadata((int) get_user_meta($userId, $wpdb->get_blog_prefix() . 'user_avatar', true));

        return !empty($meta['width']) && (int) $meta['width'] === (int) ($meta['height'] ?? 0);
    }
}
