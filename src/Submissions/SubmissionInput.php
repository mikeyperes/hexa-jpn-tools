<?php
/** Validates public event and claim data before storing or emailing it. */

declare(strict_types=1);

namespace Hexa\JpnTools\Submissions;

use Hexa\JpnTools\Admin\HostRole;
use Hexa\JpnTools\Events\EventDates;
use InvalidArgumentException;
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
            'phone' => $this->text($input, 'phone', 60),
            'source' => $source,
            'reply' => $reply,
        ];

        return match ($type) {
            'event' => $payload + $this->event($input, $source === 'email'),
            'claim' => $payload + $this->claim($input),
            default => throw new InvalidArgumentException('Unknown submission type.'),
        };
    }

    /** Shape one event for the WordPress reviewer and Code pending queue. */
    private function event(array $input, bool $allowMissingStart): array
    {
        $title = $this->text($input, 'title', 200);
        $start = $this->date($input, 'start_date');
        $end = $this->date($input, 'end_date');
        $link = $this->scalar($input['external_url'] ?? '');
        $link = $link === '' ? '' : esc_url_raw($link, ['http', 'https']);
        if ($title === '' || (!$allowMissingStart && $start === null)
            || ($end !== null && ($start === null || $end['timestamp'] < $start['timestamp']))) {
            throw new InvalidArgumentException('Enter an event title and a start time before the end time.');
        }

        return [
            // Summary: retain the date parser’s precision for local displays.
            // Issue: a date-only input was stored as midnight and the review email displayed a time.
            // Solution: preserve precision separately from the Code fields so an explicit midnight remains timed.
            // Test: tests/wp-review-emails.php checks a date-only start and a timed midnight end.
            'date_precision' => ['start' => $start['precision'] ?? '', 'end' => $end['precision'] ?? ''],
            'fields' => [
                'title' => $title,
                'start_date' => $start['storage'] ?? '',
                'end_date' => $end['storage'] ?? '',
                'description' => mb_substr(sanitize_textarea_field($this->scalar($input['description'] ?? '')), 0, 8000),
                'location_name' => $this->text($input, 'location_name', 200),
                'location_address' => $this->text($input, 'location_address', 300),
                'external_url' => mb_substr($link, 0, 2048),
                'host_name' => $this->text($input, 'host_name', 200),
            ],
        ];
    }

    /** Keep a selected organization tied to its live WordPress host record. */
    private function claim(array $input): array
    {
        $id = absint($this->scalar($input['host_id'] ?? '0'));
        $host = $id > 0 ? get_userdata($id) : null;
        $organization = $this->text($input, 'organization', 200);
        if ($id > 0 && (!$host instanceof WP_User || !in_array(HostRole::ROLE, $host->roles, true))) {
            throw new InvalidArgumentException('The selected organization does not have an active host profile.');
        }
        if ($host instanceof WP_User) {
            $organization = $host->display_name;
        }
        $role = $this->text($input, 'role', 120);
        if ($organization === '' || $role === '' || $this->text($input, 'phone', 60) === '') {
            throw new InvalidArgumentException('Enter your organization, phone number, and role.');
        }

        return [
            'host_id' => $id,
            'organization' => $organization,
            'role' => $role,
            'message' => mb_substr(sanitize_textarea_field($this->scalar($input['message'] ?? '')), 0, 4000),
            'website' => esc_url_raw($this->scalar($input['website'] ?? ''), ['http', 'https']),
        ];
    }

    /** Parse the site's date-time control with DST and wall-time checks. */
    private function date(array $input, string $field): ?array
    {
        $value = $this->text($input, $field, 40);
        if ($value === '') {
            return null;
        }
        if (preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}\z/D', $value)) {
            $value = str_replace('T', ' ', $value) . ':00';
        }
        return $this->dates->normalize($value);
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
