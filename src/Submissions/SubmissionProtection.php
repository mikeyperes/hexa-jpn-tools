<?php
/** Applies the city's saved Turnstile widget and Core's address rate limits. */

declare(strict_types=1);

namespace Hexa\JpnTools\Submissions;

use Hexa\PluginCore\FrontendForms\SubmissionStore;
use HWS\BaseTools\FormProtection\BotCheck;
use HWS\BaseTools\FormProtection\Settings;

final class SubmissionProtection
{
    /** Use Core's table for atomic per-address counters. */
    public function __construct(private SubmissionStore $store)
    {
    }

    /** Return only the public widget identifier when the managed pair is configured. */
    public function siteKey(): string
    {
        if (!class_exists(Settings::class)) {
            return '';
        }
        $state = Settings::state();
        return $state['turnstile_configured'] ? $state['site_key'] : '';
    }

    /** Bound each IP and normalized sender before verifying the single-use Turnstile response. */
    public function allows(string $token, string $email, array $server): bool
    {
        $ip = SubmissionStore::client_ip($server);
        if ($ip === '' || !$this->store->allow('jpn-ip:' . $ip)
            || ($email !== '' && !$this->store->allow('jpn-email:' . strtolower($email), 6))
            || $token === '' || strlen($token) > 2048 || $this->siteKey() === '') {
            return false;
        }

        $verifier = new BotCheck(static function (string $url, array $data): ?array {
            $response = wp_safe_remote_post($url, ['body' => $data, 'timeout' => 8, 'redirection' => 0]);
            if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
                return null;
            }
            $payload = json_decode(wp_remote_retrieve_body($response), true);
            return is_array($payload) ? $payload : null;
        });
        $host = (string) wp_parse_url(home_url('/'), PHP_URL_HOST);
        return $verifier->reason('turnstile', $token, Settings::get(), $host, $ip) === null;
    }

    /** Queue the provider script only beside an active form. */
    public function widget(): string
    {
        $key = $this->siteKey();
        if ($key === '') {
            return '';
        }
        wp_enqueue_script('hexa-jpn-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js', [], null, true);
        return '<div class="cf-turnstile" data-sitekey="' . esc_attr($key)
            . '" data-action="' . esc_attr(BotCheck::action('turnstile')) . '"></div>';
    }
}
