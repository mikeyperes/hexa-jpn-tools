<?php
/** Mirror public WordPress host fields without copying login information. */

declare(strict_types=1);

namespace Hexa\JpnTools\VerifiedProfiles;

use Hexa\JpnTools\Admin\HostRole;
use Hexa\JpnTools\Rest\HostController;

/** Coalesce profile form writes and reconcile a bounded range of users on each run. */
final class Hosts
{
    private const OFFSET = 'hexa_jpn_tools_host_offset';
    private const BATCH = 25;
    private array $changed = [];

    /** Observe portal, staff, role and deletion changes after the site opts in. */
    public function register(): void
    {
        foreach (['user_register', 'profile_update', 'set_user_role', 'add_user_role', 'remove_user_role', 'deleted_user'] as $hook) {
            add_action($hook, [$this, 'queue']);
        }
        foreach (['added_user_meta', 'updated_user_meta', 'deleted_user_meta'] as $hook) {
            add_action($hook, [$this, 'meta'], 10, 3);
        }
        add_action('shutdown', [$this, 'flush']);
    }

    /** Multiple fields can change in one submission. Read the final state once. */
    public function queue(int $id): void
    {
        $this->changed[$id] = true;
    }

    /** Ignore private account changes, sign-ins and unrelated metadata. */
    public function meta(mixed $meta, int $id, string $key): void
    {
        global $wpdb;
        if (in_array($key, ['area', 'address', 'email', 'phone', 'description', 'facebook_url', 'website',
            'whatsapp_url', 'instagram_handle', 'jpn_instagram_handle', 'instagram_url', $wpdb->get_blog_prefix() . 'user_avatar'], true)) {
            $this->queue($id);
        }
    }

    /** Reconcile users changed in this request after all form handlers finish. */
    public function flush(): void
    {
        // The regular sweep covers large bulk edits without blocking a staff request.
        foreach (array_slice(array_keys($this->changed), 0, self::BATCH) as $id) {
            $this->sync($id);
        }
    }

    /** Progress through the role in stable order, then start over to catch missed updates. */
    public function batch(): array
    {
        $offset = (int) get_option(self::OFFSET, 0);
        $ids = get_users(['role' => HostRole::ROLE, 'fields' => 'ID', 'orderby' => 'ID', 'order' => 'ASC',
            'offset' => $offset, 'number' => self::BATCH, 'count_total' => false]);
        cache_users($ids);
        $results = [];
        foreach ($ids as $id) {
            $status = $this->sync((int) $id);
            $results[$status][] = get_userdata($id)->user_nicename ?? '';
        }
        $next = count($ids) < self::BATCH ? 0 : $offset + count($ids);
        update_option(self::OFFSET, $next, false);
        // The role query cannot see former hosts removed while the integration was inactive.
        $orphans = get_posts(['post_type' => 'host', 'meta_key' => Entries::SOURCE, 'numberposts' => self::BATCH,
            'fields' => 'ids', 'offset' => $offset, 'orderby' => 'ID', 'order' => 'ASC']);
        foreach ($orphans as $post) {
            $owner = (int) get_post_meta($post, Entries::SOURCE, true);
            if (!self::eligible($owner)) {
                Entries::remove((int) $post);
            }
        }
        return ['next' => $next, 'counts' => array_map('count', $results), 'collisions' => $results['collision'] ?? []];
    }

    /** Other roles do not disqualify a current host. */
    public static function eligible(int $id): bool
    {
        $user = get_userdata($id);
        return $user && in_array(HostRole::ROLE, $user->roles, true);
    }

    /** Use the existing public host projection and the original uploaded logo. */
    public function sync(int $id): string
    {
        global $wpdb;
        if (!self::eligible($id)) {
            Entries::remove(Entries::find('host', (string) $id));
            return 'absent';
        }
        $host = HostController::summary($id);
        if (!$host) {
            return 'absent';
        }
        $area = $host['area_term_id'] ? get_term($host['area_term_id'], 'area') : null;
        $logo = $host['photo'] ? (int) get_user_meta($id, $wpdb->get_blog_prefix() . 'user_avatar', true) : 0;
        $address = sanitize_text_field((string) get_user_meta($id, 'address', true));
        $region = $area instanceof \WP_Term ? $area->name : '';
        return Entries::save('host', (string) $id, $host['slug'], $host['display_name'], $id, [
            'profile_type' => 'company',
            'biography' => $host['description'],
            'url_instagram' => $host['instagram_handle'] ? 'https://www.instagram.com/' . rawurlencode($host['instagram_handle']) . '/' : '',
            'url_website' => $host['website'],
            'url_facebook' => $host['facebook_url'],
            'email' => $host['email'],
            'phone' => $host['phone'],
            'whatsapp_url' => $host['whatsapp_url'],
            'area' => $region,
            'address' => $address,
            'location' => implode(', ', array_filter([$address, $region])),
        ], $logo);
    }
}
