<?php
/** Identifies likely duplicate events and matching organization email domains for reviewers. */

declare(strict_types=1);

namespace Hexa\JpnTools\Submissions;

use Hexa\JpnTools\Events\EventDates;
use Hexa\JpnTools\PluginMetadata;
use Hexa\PluginCore\FrontendForms\ModeratedSubmissions;

final class SubmissionFlags
{
    /** Compare submissions within this site's single collection. */
    public function __construct(private ModeratedSubmissions $store)
    {
    }

    /** Return short review hints without changing the submission's status. */
    public function for(string $type, array $payload, int $exclude = 0): array
    {
        if ($type === 'claim') {
            return self::claimDomainStatus($payload) === 'Matches the host website.'
                ? ['Email domain matches the host website.'] : [];
        }

        return array_values(array_unique(array_column($this->similarEvents($payload, $exclude), 'reason')));
    }

    /** Compare the verified host profile’s current website with the sender address. */
    public static function claimDomainStatus(array $payload): string
    {
        $host = !empty($payload['host_id']) ? get_userdata((int) $payload['host_id']) : null;
        $website = $host ? ((string) get_user_meta($host->ID, 'website', true) ?: $host->user_url) : '';
        $site = strtolower((string) wp_parse_url($website, PHP_URL_HOST));
        $site = preg_replace('/^www\./', '', $site) ?? '';
        $email = strtolower(substr(strrchr($payload['email'], '@') ?: '', 1));
        return match (true) {
            $site === '' => 'No host website is available to compare.',
            $site === $email => 'Matches the host website.',
            default => 'Does not match the host website.',
        };
    }

    /** Locate exact title and local-date matches and include links for staff to compare them. */
    public function similarEvents(array $payload, int $exclude = 0): array
    {
        $fields = $payload['fields'];
        $title = mb_strtolower((string) ($fields['title'] ?? ''));
        $date = substr((string) ($fields['start_date'] ?? ''), 0, 10);
        if ($title === '' || $date === '') {
            return [];
        }

        $start = (new EventDates())->parse($date);
        $posts = get_posts([
            'post_type' => 'event', 'post_status' => 'publish', 'title' => $fields['title'],
            'posts_per_page' => 5, 'no_found_rows' => true,
            'meta_query' => [
                ['key' => 'start_date_timestamp', 'value' => [$start->getTimestamp(), $start->modify('+1 day')->getTimestamp() - 1], 'compare' => 'BETWEEN', 'type' => 'NUMERIC'],
            ],
        ]);
        $matches = [];
        foreach ($posts as $post) {
            $matches[] = [
                'title' => get_the_title($post), 'url' => (string) get_permalink($post),
                'reason' => 'A published event has the same title and start date.',
            ];
        }
        foreach ($this->store->list('pending', PHP_INT_MAX, 100) as $row) {
            if (count($matches) >= 5) {
                break;
            }
            $candidate = $row['payload']['fields'] ?? [];
            if ($row['id'] !== $exclude && $row['type'] === 'event' && mb_strtolower((string) ($candidate['title'] ?? '')) === $title
                && substr((string) ($candidate['start_date'] ?? ''), 0, 10) === $date) {
                $matches[] = [
                    'title' => $candidate['title'] . ' (pending #' . $row['id'] . ')',
                    'url' => add_query_arg('submission', $row['id'], PluginMetadata::adminUrl('submissions')),
                    'reason' => 'A pending submission has the same title and start date.',
                ];
            }
        }
        return $matches;
    }
}
