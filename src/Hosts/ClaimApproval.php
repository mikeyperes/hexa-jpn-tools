<?php
/** Attaches an approved claimant to one existing host or records an organization draft. */

declare(strict_types=1);

namespace Hexa\JpnTools\Hosts;

use Hexa\JpnTools\Admin\HostRole;
use Hexa\JpnTools\PluginMetadata;
use Hexa\JpnTools\Rest\HostController;
use Hexa\PluginCore\FrontendForms\ModeratedSubmissions;
use RuntimeException;
use WP_User;

final class ClaimApproval
{
    public const DRAFT_TYPE = 'jpn_host_draft';
    private const OWNER = '_' . PluginMetadata::PREFIX . '_claim_submission';

    /** Use the shared store's advisory lock for concurrent claims on one profile. */
    public function __construct(private ModeratedSubmissions $store)
    {
    }

    /** Register a private organization draft type with no new user-account capability. */
    public function register(): void
    {
        add_action('init', [$this, 'registerDrafts']);
    }

    /** Accept organization drafts only inside the submissions workflow. */
    public function registerDrafts(): void
    {
        register_post_type(self::DRAFT_TYPE, [
            'label' => __('Host Drafts', PluginMetadata::SLUG),
            'public' => false,
            'show_ui' => true,
            'show_in_menu' => false,
            'show_in_rest' => false,
            // Summary: keep private host drafts restricted to the administrator's existing capability.
            // Issue: remapping manage_options as a post capability denied access to other admin screens.
            // Solution: check manage_options directly so draft registration cannot alter its global mapping.
            // Test: tests/wp-submissions.php verifies the capability remains available after init.
            'map_meta_cap' => false,
            'capabilities' => array_fill_keys([
                'edit_post', 'read_post', 'delete_post', 'edit_posts', 'edit_others_posts', 'publish_posts',
                'read_private_posts', 'delete_posts', 'delete_private_posts', 'delete_published_posts',
                'delete_others_posts', 'edit_private_posts', 'edit_published_posts', 'create_posts',
            ], PluginMetadata::CAPABILITY),
            'supports' => ['title', 'editor'],
            'rewrite' => false,
            'query_var' => false,
        ]);
    }

    /** Apply the accepted claim once to a draft or qualified existing host. */
    public function attach(array $row): array
    {
        $id = (int) $row['payload']['host_id'];
        return $id > 0
            ? $this->store->locked('host:' . $id, fn (): array => $this->attachHost($id, $row))
            : $this->draft($row);
    }

    /** Keep a claimed host pinned to that first verified decision. */
    private function attachHost(int $id, array $row): array
    {
        $host = get_user_by('id', $id);
        if (!$host instanceof WP_User || array_values($host->roles) !== [HostRole::ROLE]) {
            throw new RuntimeException('This WordPress account is not a claimable host.');
        }
        $owner = (int) get_user_meta($id, self::OWNER, true);
        if ($owner > 0 && $owner !== $row['id']) {
            throw new RuntimeException('This host already has an approved claim.');
        }

        $payload = $row['payload'];
        $other = email_exists($payload['email']);
        if ($other && (int) $other !== $id) {
            throw new RuntimeException('This email is already used by another WordPress account.');
        }

        // The approved template is the only email for this change of ownership.
        $skip = static fn (): bool => false;
        add_filter('send_email_change_email', $skip);
        try {
            $updated = wp_update_user([
                'ID' => $id,
                'user_email' => $payload['email'],
            ]);
        } finally {
            remove_filter('send_email_change_email', $skip);
        }
        if (is_wp_error($updated)) {
            throw new RuntimeException('WordPress could not attach the claimant email.');
        }

        $instagram = $payload['instagram'] ?? '';
        if ($instagram !== '' && !HostController::storeInstagram($id, $instagram)) {
            throw new RuntimeException('WordPress could not save the claimed Instagram profile.');
        }
        foreach (['name', 'phone'] as $field) {
            update_user_meta($id, 'jpn_claimant_' . $field, $payload[$field]);
        }
        update_user_meta($id, self::OWNER, $row['id']);
        if ((int) get_user_meta($id, self::OWNER, true) !== $row['id']) {
            throw new RuntimeException('WordPress could not record the claim owner.');
        }

        return ['host_id' => $id, 'username' => $host->user_login];
    }

    /** Save an unknown organization for staff review without creating an account. */
    private function draft(array $row): array
    {
        $slug = 'jpn-host-claim-' . $row['id'];
        $existing = get_page_by_path($slug, OBJECT, self::DRAFT_TYPE);
        if ($existing !== null) {
            return ['draft_id' => (int) $existing->ID];
        }

        $payload = $row['payload'];
        $draft = wp_insert_post([
            'post_type' => self::DRAFT_TYPE,
            'post_status' => 'draft',
            'post_title' => $payload['organization'],
            'post_name' => $slug,
            'post_content' => $payload['website'],
            'meta_input' => [
                self::OWNER => $row['id'],
                'instagram_handle' => $payload['instagram'] ?? '',
            ],
        ], true);
        if (is_wp_error($draft) || (int) $draft <= 0) {
            throw new RuntimeException('WordPress could not create the pending host draft.');
        }
        // WordPress may leave post_name empty on drafts when filters alter the input.
        if (get_post_field('post_name', $draft) !== $slug) {
            wp_update_post(['ID' => $draft, 'post_name' => $slug]);
        }

        return ['draft_id' => (int) $draft];
    }
}
