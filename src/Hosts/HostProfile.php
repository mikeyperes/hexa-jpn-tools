<?php
/** Edits the signed-in host's public WordPress profile and logo. */

declare(strict_types=1);

namespace Hexa\JpnTools\Hosts;

use Hexa\JpnTools\PluginMetadata;
use Hexa\JpnTools\Rest\HostController;
use Hexa\JpnTools\Submissions\SubmissionFlyer;
use Hexa\PluginCore\WpAdminAjax\AjaxRequest;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use WP_User;

final class HostProfile
{
    public const SAVE_ACTION = PluginMetadata::PREFIX . '_save_host_profile';

    /** Accept profile saves only from a logged-in host. */
    public function register(): void
    {
        add_action('admin_post_' . self::SAVE_ACTION, [$this, 'handle']);
    }

    /** Render recognizable contact fields and identify Instagram as the event source. */
    public function render(): void
    {
        if (!HostPortalAccess::isHost()) {
            return;
        }
        $user = wp_get_current_user();
        $avatar = wp_get_attachment_image($this->avatarId($user->ID), 'thumbnail', false, ['class' => 'jpn-host-avatar']);
        $result = (new AjaxRequest())->key('jpn_profile', '', 'get');
        echo '<div class="wrap jpn-host-portal"><h1>' . esc_html__('My Profile', PluginMetadata::SLUG) . '</h1>';
        if ($result !== '') {
            echo '<p role="status">' . esc_html($result === 'saved'
                ? __('Your profile was saved.', PluginMetadata::SLUG)
                : __('The profile could not be saved. Check the fields and image before trying again.', PluginMetadata::SLUG)) . '</p>';
        }
        echo '<p>' . esc_html__('If you post your events on Instagram, please skip the event submission form. We pick them up automatically.', PluginMetadata::SLUG) . '</p>'
            . '<form class="jpn-host-profile" method="post" enctype="multipart/form-data" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::SAVE_ACTION) . '">'
            . wp_nonce_field(self::SAVE_ACTION, '_wpnonce', false, false);
        echo $this->input('instagram', __('Instagram handle (important)', PluginMetadata::SLUG), (string) (HostController::summary($user)['instagram_handle'] ?? ''));
        echo '<p class="description">' . esc_html__('Use the public account where you share event flyers.', PluginMetadata::SLUG) . '</p>';
        echo '<label>' . esc_html__('Logo (JPG, PNG or WebP, up to 3 MB)', PluginMetadata::SLUG)
            . $avatar . '<input type="file" name="host_logo" accept="image/jpeg,image/png,image/webp"></label>';
        echo $this->input('display_name', __('Organization name', PluginMetadata::SLUG), $user->display_name);
        echo '<label>' . esc_html__('About your organization', PluginMetadata::SLUG) . '<textarea name="description" rows="5" maxlength="4000">'
            . esc_textarea($user->description) . '</textarea></label>';
        foreach ($this->fields() as $key => [$label, $type]) {
            $value = (string) get_user_meta($user->ID, $key, true);
            if ($key === 'website' && $value === '') {
                $value = $user->user_url;
            }
            echo $this->input($key, $label, $value, $type);
        }

        $preferred = (string) get_user_meta($user->ID, 'preferred_contact', true);
        echo '<label>' . esc_html__('Preferred public contact method', PluginMetadata::SLUG) . '<select name="preferred_contact"><option value="">'
            . esc_html__('Automatic', PluginMetadata::SLUG) . '</option>';
        foreach (HostContact::CHOICES as $key => $label) {
            echo '<option value="' . esc_attr($key) . '"' . selected($preferred, $key, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></label><p>' . esc_html__('Sign-in email', PluginMetadata::SLUG) . ' <strong>' . esc_html($user->user_email) . '</strong></p>';
        submit_button(__('Save profile', PluginMetadata::SLUG));
        echo '</form></div>';
    }

    /** Authorize every change by the session identity and a WordPress nonce. */
    public function handle(): void
    {
        if (!HostPortalAccess::isHost() || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die(esc_html__('You cannot edit this profile.', PluginMetadata::SLUG), '', ['response' => 403]);
        }
        check_admin_referer(self::SAVE_ACTION);
        $status = 'saved';
        try {
            $this->save(wp_get_current_user(), (new AjaxRequest())->all('post'));
        } catch (Throwable) {
            $status = 'failed';
        }
        wp_safe_redirect(add_query_arg('jpn_profile', $status, HostPortalAccess::url()), 303);
        exit;
    }

    /** Persist only known profile data and preserve the host's email and authorization. */
    public function save(WP_User $user, array $data): void
    {
        if (!HostPortalAccess::isHost($user) || $user->ID !== get_current_user_id()) {
            throw new RuntimeException('A host may edit only their own profile.');
        }
        $instagram = HostController::normalizeInstagram($data['instagram'] ?? HostController::summary($user)['instagram_handle']);
        if (is_wp_error($instagram)) {
            throw new InvalidArgumentException($instagram->get_error_message());
        }
        $name = sanitize_text_field($data['display_name'] ?? $user->display_name);
        if ($name === '') {
            throw new InvalidArgumentException('Enter an organization name.');
        }
        $details = [];
        foreach ($this->fields() as $key => [$label, $type]) {
            if (!isset($data[$key]) || !is_string($data[$key])) {
                continue;
            }
            $raw = trim($data[$key]);
            $details[$key] = match ($type) {
                'url' => esc_url_raw($raw, ['http', 'https']),
                'email' => sanitize_email($raw),
                default => mb_substr(sanitize_text_field($raw), 0, 200),
            };
            if ($raw !== '' && $details[$key] === '') {
                throw new InvalidArgumentException('Enter a valid contact value.');
            }
        }
        if (isset($data['preferred_contact']) && is_string($data['preferred_contact'])) {
            $method = $data['preferred_contact'];
            if ($method !== '' && !isset(HostContact::CHOICES[$method])) {
                throw new InvalidArgumentException('Select a valid preferred contact method.');
            }
            $details['preferred_contact'] = $method;
        }
        $logo = $this->uploadLogo($user->ID);
        try {
            $updated = wp_update_user([
                'ID' => $user->ID,
                'display_name' => mb_substr($name, 0, 200),
                'description' => mb_substr(sanitize_textarea_field($data['description'] ?? $user->description), 0, 4000),
                'user_url' => $details['website'] ?? $user->user_url,
            ]);
            if (is_wp_error($updated) || !HostController::storeInstagram($user->ID, $instagram)) {
                throw new RuntimeException('WordPress did not save the host profile.');
            }
            foreach ($details as $key => $value) {
                update_user_meta($user->ID, $key, $value);
            }
            if ($logo > 0 && !update_user_meta($user->ID, self::avatarKey(), $logo)) {
                throw new RuntimeException('WordPress did not associate the logo with this host.');
            }
        } catch (Throwable $error) {
            if ($logo > 0) {
                wp_delete_attachment($logo, true);
            }
            throw $error;
        }
        do_action('litespeed_purge_url', get_author_posts_url($user->ID));
    }

    /** Reuse the live profile avatar metadata for uploaded organization logos. */
    private function uploadLogo(int $id): int
    {
        $file = $_FILES['host_logo'] ?? null;
        if ($file === null || ($file['error'] ?? null) === UPLOAD_ERR_NO_FILE) {
            return 0;
        }
        if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
            throw new InvalidArgumentException('Select one valid logo.');
        }
        SubmissionFlyer::inspect($file['tmp_name']);
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        $image = media_handle_upload('host_logo', 0, ['post_author' => $id], [
            'test_form' => false,
            'mimes' => ['jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'],
        ]);
        if (is_wp_error($image) || $image <= 0) {
            throw new RuntimeException('WordPress did not save the uploaded logo.');
        }
        return $image;
    }

    /** Return the attachment that the existing public host template already reads. */
    private function avatarId(int $id): int
    {
        return (int) get_user_meta($id, self::avatarKey(), true);
    }

    /** Address the profile logo key for the current WordPress site. */
    private static function avatarKey(): string
    {
        global $wpdb;
        return $wpdb->get_blog_prefix() . 'user_avatar';
    }

    /** Maintain the site's public profile and social metadata keys. */
    private function fields(): array
    {
        return [
            'website' => [__('Website', PluginMetadata::SLUG), 'url'],
            'address' => [__('Public address', PluginMetadata::SLUG), 'text'],
            'email' => [__('Public email', PluginMetadata::SLUG), 'email'],
            'phone' => [__('Public phone', PluginMetadata::SLUG), 'tel'],
            'facebook_url' => [__('Facebook', PluginMetadata::SLUG), 'url'],
            'whatsapp_url' => [__('WhatsApp', PluginMetadata::SLUG), 'text'],
            'linkedin_url' => [__('LinkedIn', PluginMetadata::SLUG), 'url'],
            'youtube_url' => [__('YouTube', PluginMetadata::SLUG), 'url'],
            'tiktok_url' => [__('TikTok', PluginMetadata::SLUG), 'url'],
            'twitter_url' => [__('X / Twitter', PluginMetadata::SLUG), 'url'],
            'threads_url' => [__('Threads', PluginMetadata::SLUG), 'url'],
            'telegram_url' => [__('Telegram', PluginMetadata::SLUG), 'url'],
        ];
    }

    /** Render labeled one-column profile inputs. */
    private function input(string $name, string $label, string $value, string $type = 'text'): string
    {
        return '<label>' . esc_html($label) . '<input type="' . esc_attr($type) . '" name="' . esc_attr($name)
            . '" value="' . esc_attr($value) . '" maxlength="' . ($type === 'url' ? '2048' : '200') . '"></label>';
    }
}
