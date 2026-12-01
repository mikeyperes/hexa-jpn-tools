<?php
/** Queues JPN assets only when a matching shortcode produces front-end output. */

declare(strict_types=1);

namespace Hexa\JpnTools\Frontend;

use Hexa\JpnTools\Events\EventCalendar;
use Hexa\JpnTools\Events\RecentlyAdded;
use Hexa\JpnTools\Hosts\HostDirectory;
use Hexa\JpnTools\Hosts\HostMap;
use Hexa\JpnTools\Search\EventFilters;

final class FrontendAssets
{
    private const STYLED = [
        'events-photos', 'jpn_upcoming_event_banner', 'jpn_event_photos', 'jpn_event_badges',
        'jpn_event_facts', 'jpn_event_actions', 'jpn_event_date_stack', 'jpn_event_place',
        'jpn_event_flyer', 'jpn_event_host',
    ];

    /** Watch output rather than relying on raw post content or preloading on every page. */
    public function register(): void
    {
        add_filter('do_shortcode_tag', [$this, 'load'], 10, 3);
    }

    /** Keep the shortcode's markup and load the assets its visible content uses. */
    public function load(string $output, string $tag, array|string $attributes): string
    {
        if ($output === '' || is_admin()) {
            return $output;
        }

        $attributes = (array) $attributes;
        $profile = $attributes['id'] ?? '';
        $directory = $tag === 'hexa_search' && in_array($profile, [HostDirectory::PROFILE, HostDirectory::CLAIM_PROFILE], true);
        $showsEvents = $tag === 'hexa_search' && $profile === HostDirectory::PROFILE;
        $calendar = $tag === 'hexa_calendar' && $profile === EventCalendar::PROFILE;
        $map = $tag === 'hexa_map' && $profile === HostMap::PROFILE;
        $styled = in_array($tag, self::STYLED, true) || $directory || $calendar || $map;
        if ($styled && ($attributes['style'] ?? '') !== 'none') {
            self::enqueueStyle();
        }
        // Summary: load badge assets on rendered markers and listings that fetch them dynamically.
        // Issue: the claim directory loaded the assets even though its cards omit events.
        // Solution: omit the claim directory and match dynamic event and calendar views explicitly.
        // Test: tests/wp-phase2.php.
        if ($showsEvents || $calendar || $tag === EventFilters::SHORTCODE || str_contains($output, 'data-jpn-new-until=')) {
            RecentlyAdded::enqueue();
        }
        return $output;
    }

    /** Queue the shared styles once for shortcode output or the related-events component. */
    public static function enqueueStyle(): void
    {
        wp_enqueue_style('hexa-jpn-frontend', HEXA_JPN_TOOLS_PLUGIN_URL . 'assets/frontend.css', [], HEXA_JPN_TOOLS_VERSION);
    }
}
