<?php
/** Preserves the existing JPN options and URLs shared by Events and Services. */

declare(strict_types=1);

namespace Hexa\JpnTools\ContentTypes;

final class LegacyPostTypeSettings
{
    /** Preserve registration labels, REST support, and existing rewrite behavior. */
    public static function arguments(string $plural, string $singular, bool $author): array
    {
        $slug = strtolower($singular);
        $supports = ['title', 'editor', 'thumbnail', 'custom-fields'];
        if ($author) {
            $supports[] = 'author';
        }

        return [
            'labels' => [
                'name'               => __($plural, 'hexa-jpn-tools'),
                'singular_name'      => __($singular, 'hexa-jpn-tools'),
                'menu_name'          => __($plural, 'hexa-jpn-tools'),
                'all_items'          => sprintf(__('All %s', 'hexa-jpn-tools'), $plural),
                'edit_item'          => sprintf(__('Edit %s', 'hexa-jpn-tools'), $singular),
                'view_item'          => sprintf(__('View %s', 'hexa-jpn-tools'), $singular),
                'add_new_item'       => sprintf(__('Add New %s', 'hexa-jpn-tools'), $singular),
                'add_new'            => sprintf(__('Add New %s', 'hexa-jpn-tools'), $singular),
                'new_item'           => sprintf(__('New %s', 'hexa-jpn-tools'), $singular),
                'search_items'       => sprintf(__('Search %s', 'hexa-jpn-tools'), $plural),
                'not_found'          => sprintf(__('No %s found', 'hexa-jpn-tools'), strtolower($plural)),
                'not_found_in_trash' => sprintf(__('No %s found in Trash', 'hexa-jpn-tools'), strtolower($plural)),
            ],
            'public'             => true,
            'publicly_queryable' => true,
            'show_ui'            => true,
            'show_in_menu'       => true,
            'show_in_rest'       => true,
            'rest_namespace'     => 'wp/v2',
            'hierarchical'       => false,
            'supports'           => $supports,
            'taxonomies'         => ['category', 'post_tag'],
            'has_archive'        => false,
            'rewrite'            => ['slug' => $slug, 'with_front' => true, 'feeds' => false, 'pages' => true],
            'query_var'          => $slug,
            'menu_icon'          => 'dashicons-admin-post',
        ];
    }
}
