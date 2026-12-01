<?php
/** Catalogs JPN's ordinary pages and identifies layouts that use other owners. */

declare(strict_types=1);

namespace Hexa\JpnTools\Pages;

use Hexa\PluginCore\SiteStructure\PageStructureManager;

final class PageTypes
{
    /** Describe the page set without creating or updating a WordPress page. */
    public static function definitions(): array
    {
        $defaults = ['slugs' => [], 'parent' => '', 'design' => 'custom', 'conditions' => [], 'kind' => 'page'];
        $pages = [
            'home' => ['title' => 'Home', 'slug' => 'home', 'content_source' => 'WordPress front-page assignment and Elementor'],
            'upcoming_events' => ['title' => 'Upcoming Events', 'slug' => 'upcoming-events', 'content_source' => 'Elementor event loop'],
            'past_events' => ['title' => 'Past Events', 'slug' => 'past-events', 'content_source' => 'Elementor event archive loop'],
            'calendar' => ['title' => 'Calendar', 'slug' => 'calendar', 'content_source' => 'Hexa Core calendar profile jpn_events'],
            'live_map' => ['title' => 'Live Map', 'slug' => 'live-map', 'content_source' => 'Hexa Core JPN host map profile'],
            'daily_feed' => ['title' => 'Daily Feed', 'slug' => 'daily-feed', 'content_source' => 'JPN WhatsApp feed'],
            'hosts' => ['title' => 'Hosts', 'slug' => 'hosts', 'content_source' => 'Hexa Core JPN host directory'],
            'claim_profile' => ['title' => 'Claim a Profile', 'slug' => 'claim-a-profile', 'content_source' => 'Elementor and the JPN claim directory'],
            'weekly_event_photos' => ['title' => 'Weekly Events Photos', 'slug' => 'weekly-events-photos', 'slugs' => ['photos'], 'content_source' => 'JPN event photo shortcode'],
            'services' => ['title' => 'Services', 'slug' => 'services', 'content_source' => 'Elementor service listing'],
            'search' => ['title' => 'Search', 'slug' => 'search', 'content_source' => 'Hexa Core JPN site search'],
            'submit_event' => ['title' => 'Submit an Event', 'slug' => 'submit-event', 'optional' => true, 'content_source' => 'JPN event submission form'],
            'host_sign_in' => ['title' => 'Host Sign In', 'slug' => 'host-sign-in', 'optional' => true, 'content_source' => 'JPN host sign-in form'],
        ];
        return array_map(static fn (array $page): array => $page + $defaults + [
            'enabled_by_default' => empty($page['optional']),
        ], $pages);
    }

    /** Give Core only editable pages, leaving archives and profile templates to WordPress. */
    public static function manager(): PageStructureManager
    {
        return new PageStructureManager([
            'pages' => self::definitions(),
            'option_prefix' => 'hexa_jpn_page_',
            'managed_meta_key' => '_hexa_jpn_managed_page',
            'managed_key_meta_key' => '_hexa_jpn_page_key',
            'reuse_existing_pages' => true,
        ]);
    }
}
