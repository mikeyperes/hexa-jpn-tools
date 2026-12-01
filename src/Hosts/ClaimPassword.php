<?php
/** Issues WordPress reset keys with a scoped 48-hour lifetime for approved claims. */

declare(strict_types=1);

namespace Hexa\JpnTools\Hosts;

use Hexa\JpnTools\Admin\HostRole;
use Hexa\JpnTools\PluginMetadata;
use RuntimeException;
use WP_User;

final class ClaimPassword
{
    private const KEY_HASH = '_' . PluginMetadata::PREFIX . '_claim_reset_hash';
    private const LIFETIME = 48 * 60 * 60;

    /** Attach the longer lifetime only to WordPress password reset requests. */
    public function register(): void
    {
        add_action('login_form_rp', [$this, 'scopeExpiration']);
        add_action('login_form_resetpass', [$this, 'scopeExpiration']);
        add_action('after_password_reset', [$this, 'forget'], 10, 1);
    }

    /** Issue a core-generated reset key and keep only its hash in the JPN marker. */
    public function url(WP_User $host): string
    {
        $key = get_password_reset_key($host);
        if (is_wp_error($key)) {
            throw new RuntimeException('Could not issue the WordPress host reset link.');
        }
        update_user_meta($host->ID, self::KEY_HASH, hash('sha256', $key));
        return add_query_arg([
            'action' => 'rp',
            'key' => $key,
            'login' => $host->user_login,
        ], wp_login_url());
    }

    /** Recognize the reset key WordPress is about to check and extend only that claim link. */
    public function scopeExpiration(): void
    {
        $login = is_string($_GET['login'] ?? null) ? wp_unslash($_GET['login']) : '';
        $key = is_string($_GET['key'] ?? null) ? wp_unslash($_GET['key']) : '';
        $cookieName = defined('COOKIEHASH') ? 'wp-resetpass-' . COOKIEHASH : '';
        if (($login === '' || $key === '') && is_string($_COOKIE[$cookieName] ?? null)) {
            [$login, $key] = array_pad(explode(':', wp_unslash($_COOKIE[$cookieName]), 2), 2, '');
        }
        if ($login === '' || $key === '') {
            return;
        }

        $host = get_user_by('login', $login);
        if (!$host instanceof WP_User || !in_array(HostRole::ROLE, $host->roles, true)) {
            return;
        }

        $hash = (string) get_user_meta($host->ID, self::KEY_HASH, true);
        if ($hash !== '' && hash_equals($hash, hash('sha256', $key))) {
            add_filter('password_reset_expiration', static fn (): int => self::LIFETIME);
        }
    }

    /** Discard the scope marker after WordPress consumes the reset key. */
    public function forget(WP_User $host): void
    {
        delete_user_meta($host->ID, self::KEY_HASH);
    }
}
