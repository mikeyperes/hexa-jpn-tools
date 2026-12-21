<?php
/** Manage per-site opt-in and the public app connection. */

declare(strict_types=1);

namespace Hexa\JpnTools\VerifiedProfiles;

use Hexa\JpnTools\PluginMetadata;
use Hexa\PluginCore\WpAdminComponents\CoreUi;

/** Expose a single site-local switch and the inputs for public member discovery. */
final class Settings
{
    public const OPTION = 'hexa_jpn_tools_verified_profiles';

    /** Load only this site's saved configuration, disabled on first install. */
    public static function read(): array
    {
        return (array) get_option(self::OPTION, []) + ['enabled' => false, 'api' => '', 'city' => '', 'exclude' => []];
    }

    /** Use the WordPress Settings API for capability and nonce checks. */
    public static function register(): void
    {
        register_setting(self::OPTION, self::OPTION, ['sanitize_callback' => [self::class, 'sanitize']]);
    }

    /** Normalize excluded usernames and accept only HTTPS app roots without credentials. */
    public static function sanitize(array $input): array
    {
        $url = untrailingslashit(esc_url_raw(trim((string) ($input['api'] ?? '')), ['https']));
        $parts = wp_parse_url($url);
        if (($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts))) {
            $url = '';
        }
        $exclude = preg_split('/[\s,]+/', strtolower(implode(',', (array) ($input['exclude'] ?? []))), -1, PREG_SPLIT_NO_EMPTY);
        return [
            'enabled' => !empty($input['enabled']),
            'api' => $url,
            'city' => sanitize_title((string) ($input['city'] ?? '')),
            'exclude' => array_values(array_unique(array_map('sanitize_text_field', $exclude))),
        ];
    }

    /** Save through the same validation when provisioning a city from WP-CLI. */
    public static function configure(array $input): void
    {
        update_option(self::OPTION, self::sanitize($input));
    }

    /** Render the integration controls inside the existing Core dashboard. */
    public static function render(): void
    {
        if (!current_user_can(PluginMetadata::CAPABILITY)) {
            return;
        }
        $data = self::read();
        echo '<form method="post" action="' . esc_url(admin_url('options.php')) . '">';
        settings_fields(self::OPTION);
        echo '<h2>Verified Profiles</h2>';
        echo CoreUi::toggle(self::OPTION . '[enabled]', (bool) $data['enabled'], 'Sync hosts and public app profiles');
        foreach (['api' => 'Public app API address', 'city' => 'City slug', 'exclude' => 'Excluded usernames, separated by commas'] as $key => $label) {
            $value = $key === 'exclude' ? implode(', ', $data[$key]) : $data[$key];
            echo '<p><label>' . esc_html($label) . '<br><input class="regular-text" name="' .
                esc_attr(self::OPTION . '[' . $key . ']') . '" value="' . esc_attr($value) . '"></label></p>';
        }
        echo '<p>Public RSVPs identify members. A withdrawn RSVP does not delete a profile.</p>';
        submit_button();
        echo '</form>';
    }
}
