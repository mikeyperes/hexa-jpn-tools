<?php
/** Read only the configured public app API. */

declare(strict_types=1);

namespace Hexa\JpnTools\VerifiedProfiles;

/** Keep a missing public profile distinct from connection and response failures. */
final class PublicApi
{
    private const BACKOFF = 'hexa_jpn_tools_app_backoff';

    /** Use a city-specific root for all public calls. */
    public function __construct(private string $base)
    {
    }

    /** Only reference a public photo file returned by this app, without query data. */
    public function photo(string $url): string
    {
        $prefix = $this->base . '/m/user-profile/photos/';
        if (!str_starts_with($url, $prefix) || !preg_match('/^[a-z0-9_-]+\.(?:jpe?g|png|webp)$/iD', substr($url, strlen($prefix)))) {
            return '';
        }
        return esc_url_raw($url, ['https']);
    }

    /** Accept a successful JSON object or a confirmed profile-specific absence. */
    public function get(string $path, array $query = []): ?array
    {
        if (get_transient(self::BACKOFF)) {
            return null;
        }
        $response = wp_safe_remote_get(add_query_arg(array_filter($query, static fn ($value) => $value !== ''), $this->base . $path), [
            'timeout' => 5, 'redirection' => 0, 'limit_response_size' => 1048576,
            'headers' => ['Accept' => 'application/json'],
        ]);
        if (is_wp_error($response)) {
            return null;
        }
        $status = wp_remote_retrieve_response_code($response);
        // Summary: respect the app's anonymous request budget across batches.
        // Issue: running several setup passes together can exhaust the public rate limit.
        // Solution: share a pause across workers and leave all saved profile data untouched.
        if ($status === 429) {
            $retry = (int) wp_remote_retrieve_header($response, 'retry-after');
            set_transient(self::BACKOFF, 1, max(MINUTE_IN_SECONDS, $retry));
            return null;
        }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($data)) {
            return null;
        }
        // Summary: recognize a missing public profile by the endpoint's machine-readable response.
        // Issue: changing or translating the app's wording left removed profiles published.
        // Solution: require HTTP 404 and the not_found code on the supported routes only.
        // Test: tests/wp-member-fields.php covers changed text, absent messages and unrelated errors.
        if ($status === 404 && ($data['error']['code'] ?? '') === 'not_found'
            && (str_starts_with($path, '/m/user-profile/people/') || str_starts_with($path, '/m/user-profile/usernames/')
                || str_starts_with($path, '/m/jpn-rsvp/events/'))) {
            return [];
        }
        return $status === 200 && $data && !isset($data['error']) ? $data : null;
    }
}
