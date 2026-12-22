<?php
/** Own only the WordPress posts created by this integration. */

declare(strict_types=1);

namespace Hexa\JpnTools\VerifiedProfiles;

use Hexa\PluginCore\Fields\Field;

/** Maintain a unique managed post per source and replace all public fields together. */
final class Entries
{
    public const SOURCE = '_hexa_jpn_tools_profile_source';
    public const USERNAME = '_hexa_jpn_tools_member_username';
    private const VERSION = '_hexa_jpn_tools_public_snapshot';

    /** Resolve ownership by source rather than adopting a post with a matching slug. */
    public static function find(string $type, string $source): int
    {
        $ids = get_posts([
            'post_type' => $type, 'post_status' => ['publish', 'draft', 'private', 'pending', 'trash'],
            'meta_key' => self::SOURCE, 'meta_value' => $source, 'fields' => 'ids', 'numberposts' => 1,
        ]);
        return (int) ($ids[0] ?? 0);
    }

    /** Keep old profile information out of revisions, trash, caches and slug history. */
    public static function remove(int $id): void
    {
        if (!$id || !get_post_meta($id, self::SOURCE, true)) {
            return;
        }
        $url = get_permalink($id);
        wp_delete_post($id, true);
        do_action('litespeed_purge_url', $url);
    }

    /** Refuse collisions and skip database writes for unchanged published records. */
    public static function save(string $type, string $source, string $slug, string $name, int $author, array $fields, int $logo = 0): string
    {
        $id = self::find($type, $source);
        $old = $id ? get_post($id) : null;
        $version = hash('sha256', (string) wp_json_encode([$slug, $name, $author, $fields, $logo]));
        if ($old && $old->post_status === 'publish' && (int) $old->post_author === $author
            && $version === get_post_meta($id, self::VERSION, true)) {
            return 'unchanged';
        }
        // Dots are valid in app usernames but WordPress collapses them in post_name.
        $internal = $type === 'profile' ? str_replace('.', '-dot_', $slug) : $slug;
        if ($internal === '' || sanitize_title($internal) !== $internal
            || wp_unique_post_slug($internal, $id, 'publish', $type, 0) !== $internal) {
            return 'collision';
        }
        $previous = $id ? get_permalink($id) : '';
        $record = [
            'ID' => $id, 'post_type' => $type, 'post_title' => $name, 'post_name' => $internal,
            'post_status' => 'publish', 'post_author' => $author, 'post_content' => '',
            'post_excerpt' => '', 'comment_status' => 'closed', 'ping_status' => 'closed',
            'meta_input' => [self::SOURCE => $source],
        ];
        if ($type === 'profile') {
            $record['meta_input'][self::USERNAME] = $slug;
        }
        // A host form save can overlap the scheduled backfill. Claim the source once
        // and recheck ownership before inserting so WordPress never creates a -2 copy.
        $lock = 'hexa_jpn_tools_create_' . hash('sha256', $type . ':' . $source);
        if (!$id) {
            $until = (int) get_option($lock, 0);
            if ($until && $until < time()) {
                delete_option($lock);
            }
            if (!add_option($lock, time() + MINUTE_IN_SECONDS, '', false)) {
                return 'busy';
            }
        }
        // Keep the prior member URL out of automatic redirect histories on a rename.
        $rename = $old && $type === 'profile' && $old->post_name !== $internal;
        if ($rename) {
            add_filter('post_type_link', [self::class, 'duringRename'], PHP_INT_MAX, 2);
        }
        try {
            if (!$id && self::find($type, $source)) {
                return 'busy';
            }
            $saved = wp_insert_post(wp_slash($record), true);
        } finally {
            if (!$id) {
                delete_option($lock);
            }
            if ($rename) {
                remove_filter('post_type_link', [self::class, 'duringRename'], PHP_INT_MAX);
            }
        }
        if (is_wp_error($saved) || !$saved) {
            return 'failed';
        }
        foreach ($fields as $key => $value) {
            if ($value === '' || $value === []) {
                // Core removes the row children and hidden field references along with the count.
                if ($type === 'profile' && (in_array($key, [MemberFields::ROLE, MemberFields::BIO, MemberFields::ANSWERS], true)
                    || in_array($key, MemberFields::EVENTS, true))) {
                    Field::delete($key, $saved);
                } else {
                    delete_post_meta($saved, $key);
                }
            } elseif ($key === 'photo_gallery') {
                // SMP reads remote gallery URLs directly. Never copy a member photo into uploads.
                update_post_meta($saved, $key, $value);
            } else {
                Field::update($key, $value, $saved);
            }
        }
        if ($logo) {
            set_post_thumbnail($saved, $logo);
        } else {
            delete_post_thumbnail($saved);
        }
        delete_post_meta($saved, '_wp_old_slug');
        update_post_meta($saved, self::VERSION, $version);
        clean_post_cache($saved);
        if ($type === 'profile') {
            do_action('litespeed_purge_post', $saved);
        }
        foreach (array_unique(array_filter([$previous, get_permalink($saved)])) as $url) {
            do_action('litespeed_purge_url', $url);
        }
        return $id ? 'updated' : 'created';
    }

    /** Give redirect watchers the same stable address before and after a member rename. */
    public static function duringRename(string $url, \WP_Post $post): string
    {
        return $post->post_type === 'profile' ? add_query_arg('p', $post->ID, home_url('/')) : $url;
    }

    /** Prevent both staff and hosts from editing, trashing or deleting managed copies. */
    public static function protect(array $caps, string $cap, int $user, array $args): array
    {
        if (in_array($cap, ['edit_post', 'delete_post', 'edit_post_meta', 'delete_post_meta', 'add_post_meta'], true)
            && !empty($args[0]) && get_post_meta((int) $args[0], self::SOURCE, true)) {
            return ['do_not_allow'];
        }
        return $caps;
    }

    /** Skip snapshots of old public values on managed posts only. */
    public static function revisions(int $count, \WP_Post $post): int
    {
        return get_post_meta($post->ID, self::SOURCE, true) ? 0 : $count;
    }
}
