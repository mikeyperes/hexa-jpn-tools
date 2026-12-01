<?php
/** Registers the existing event content type without changing its identifiers. */

declare(strict_types=1);

namespace Hexa\JpnTools\ContentTypes\Event;

use Hexa\JpnTools\ContentTypes\LegacyPostTypeSettings;

final class EventContentType
{
    /** Keep WordPress registration identical for stored content and REST clients. */
    public function register(): void
    {
        register_post_type('event', LegacyPostTypeSettings::arguments('Events', 'Event', true));

        register_taxonomy('area', ['event'], [
            'labels' => [
                'name'          => __('Areas', 'hexa-jpn-tools'),
                'singular_name' => __('Area', 'hexa-jpn-tools'),
                'menu_name'     => __('Areas', 'hexa-jpn-tools'),
                'all_items'     => __('All Areas', 'hexa-jpn-tools'),
                'edit_item'     => __('Edit Area', 'hexa-jpn-tools'),
                'view_item'     => __('View Area', 'hexa-jpn-tools'),
                'update_item'   => __('Update Area', 'hexa-jpn-tools'),
                'add_new_item'  => __('Add New Area', 'hexa-jpn-tools'),
                'new_item_name' => __('New Area Name', 'hexa-jpn-tools'),
                'search_items'  => __('Search Areas', 'hexa-jpn-tools'),
                'not_found'     => __('No areas found', 'hexa-jpn-tools'),
                'no_terms'      => __('No areas', 'hexa-jpn-tools'),
                'back_to_items' => __('← Go to areas', 'hexa-jpn-tools'),
            ],
            'public'             => true,
            'publicly_queryable' => true,
            'hierarchical'       => true,
            'show_ui'            => true,
            'show_in_menu'       => true,
            'show_in_rest'       => true,
            'rest_namespace'     => 'wp/v2',
            'rewrite'            => ['slug' => 'area', 'with_front' => true, 'hierarchical' => false],
            'query_var'          => 'area',
            'show_admin_column'  => true,
        ]);
    }
}
