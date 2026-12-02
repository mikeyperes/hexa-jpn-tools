<?php
/** Validates public event and claim data before storing or emailing it. */

declare(strict_types=1);

namespace Hexa\JpnTools\Submissions;

use Hexa\JpnTools\Admin\HostRole;
use Hexa\JpnTools\Events\EventDates;
use Hexa\JpnTools\Rest\HostController;
use InvalidArgumentException;
use RuntimeException;
use WP_User;

final class SubmissionInput
{
    /** Use the same WordPress timezone and date parsing as the existing event tools. */
    public function __construct(private EventDates $dates)
    {
    }

    /** Return only permitted fields, independently of the browser's required markers. */
    public function validate(string $type, array $input, string $source = 'public_form', bool $reply = true): array
    {
        $email = strtolower(sanitize_email($this->scalar($input['email'] ?? '')));
        $name = $this->text($input, 'name', 200);
        if ($name === '' || !is_email($email)) {
            throw new InvalidArgumentException('Enter your name and a valid email address.');
        }

        $payload = [
            'name' => $name,
            'email' => $email,
            'phone' => $type === 'claim' ? $this->text($input, 'phone', 60) : '',
            'source' => $source,
            'reply' => $reply,
        ];

        return match ($type) {
            'event' => $payload + [
                'whatsapp_number' => SubmissionWhatsApp::normalize($this->scalar($input['whatsapp_number'] ?? '')),
                'extraction_status' => 'failed',
                'fields' => ['description' => mb_substr(sanitize_textarea_field($this->scalar($input['description'] ?? '')), 0, 8000)],
            ],
            'claim' => $payload + $this->claim($input),
            default => throw new InvalidArgumentException('Unknown submission type.'),
        };
    }

    /** Map Code's extracted facts to the local record, retaining the original description. */
    public function withExtraction(array $payload, array $facts): array
    {
        $start = $this->date($facts, 'start_date');
        $end = $this->date($facts, 'end_date');
        if ($start !== null && $end !== null && $end['timestamp'] < $start['timestamp']) {
            $end = null;
        }
        $link = esc_url_raw($this->scalar($facts['link'] ?? ''), ['http', 'https']);
        $link = filter_var($link, FILTER_VALIDATE_URL) ? $link : '';

        return array_replace($payload, [
            'extraction_status' => 'complete',
            // Summary: retain the date parser’s precision for local displays.
            // Issue: a date-only input was stored as midnight and the review email displayed a time.
            // Solution: preserve precision separately from the Code fields so an explicit midnight remains timed.
            // Test: tests/wp-review-emails.php checks a date-only start and a timed midnight end.
            'date_precision' => ['start' => $start['precision'] ?? '', 'end' => $end['precision'] ?? ''],
            'fields' => [
                'title' => $this->text($facts, 'title', 200),
                'start_date' => $start['storage'] ?? '',
                'end_date' => $end['storage'] ?? '',
                'description' => $payload['fields']['description'],
                'location_name' => $this->text($facts, 'location_name', 200),
                'location_address' => $this->text($facts, 'location_address', 300),
                'external_url' => strlen($link) <= 2048 ? $link : '',
                'host_name' => $this->text($facts, 'host_name', 200),
                'price' => $this->text($facts, 'price', 300),
            ],
        ]);
    }

    /** Read a site user ID or zero for the manual form, rejecting malformed selections. */
    public static function claimHostId(mixed $value): ?int
    {
        if (!is_int($value) && (!is_string($value) || !preg_match('/\A(?:0|[1-9][0-9]*)\z/', $value))) {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        return $id === false ? null : $id;
    }

    /** Resolve only a current WordPress host on the current city site. */
    public static function claimHost(int $id): ?WP_User
    {
        $user = $id > 0 ? get_userdata($id) : false;
        return $user instanceof WP_User && in_array(HostRole::ROLE, $user->roles, true) ? $user : null;
    }

    /** Keep a selected organization tied to its live WordPress host record. */
    private function claim(array $input): array
    {
        $id = self::claimHostId(array_key_exists('host_id', $input) ? $input['host_id'] : 0);
        $host = self::claimHost($id ?? 0);
        if ($id === null || ($id > 0 && $host === null)) {
            throw new InvalidArgumentException('The selected organization does not have an active host profile.');
        }
        $organization = $host?->display_name ?? $this->text($input, 'organization', 200);
        $instagram = $this->instagram($input['instagram'] ?? '');
        if ($organization === '' || $this->text($input, 'phone', 60) === '') {
            throw new InvalidArgumentException('Enter your organization and phone number.');
        }

        return [
            'host_id' => $id,
            'organization' => $organization,
            'instagram' => $instagram,
            'message' => mb_substr(sanitize_textarea_field($this->scalar($input['message'] ?? '')), 0, 4000),
            'website' => esc_url_raw($this->scalar($input['website'] ?? ''), ['http', 'https']),
        ];
    }

    /** Accept a profile URL or handle using the host profile's existing normalization rules. */
    private function instagram(mixed $value): string
    {
        $value = $this->scalar($value);
        if (preg_match('~\A(?:www\.)?instagram\.com/~i', $value)) {
            $value = 'https://' . $value;
        }
        if (filter_var($value, FILTER_VALIDATE_URL)) {
            $path = trim((string) wp_parse_url($value, PHP_URL_PATH), '/');
            if (!in_array(wp_parse_url($value, PHP_URL_SCHEME), ['http', 'https'], true)
                || str_contains($path, '/')) {
                throw new InvalidArgumentException('Enter an Instagram profile URL or @handle.');
            }
        }
        $handle = HostController::normalizeInstagram($value);
        if (is_wp_error($handle) || $handle === '') {
            throw new InvalidArgumentException('Enter an Instagram profile URL or @handle.');
        }
        return strtolower($handle);
    }

    /** Parse only supported event dates, keeping date-only precision and rejecting invalid wall times. */
    private function date(array $input, string $field): ?array
    {
        $value = $this->text($input, $field, 40);
        if (!preg_match('/\A\d{4}-\d{2}-\d{2}(?: \d{2}:\d{2}:\d{2})?\z/D', $value)) {
            return null;
        }
        try {
            return $this->dates->normalize($value);
        } catch (RuntimeException) {
            return null;
        }
    }

    /** Normalize bounded single-line text without accepting nested input. */
    private function text(array $input, string $key, int $length): string
    {
        return mb_substr(sanitize_text_field($this->scalar($input[$key] ?? '')), 0, $length);
    }

    /** Accept only strings for publicly editable fields. */
    private function scalar(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
