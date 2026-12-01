<?php
/** Identifies likely duplicate events and matching organization email domains for reviewers. */

declare(strict_types=1);

namespace Hexa\JpnTools\Submissions;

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
            $host = $payload['host_id'] > 0 ? get_userdata($payload['host_id']) : null;
            $website = $host ? ((string) get_user_meta($host->ID, 'website', true) ?: $host->user_url) : '';
            $site = strtolower((string) wp_parse_url($website, PHP_URL_HOST));
            $site = preg_replace('/^www\./', '', $site) ?? '';
            return $site !== '' && $site === substr(strrchr($payload['email'], '@') ?: '', 1)
                ? ['Email domain matches the host website.'] : [];
        }

        $fields = $payload['fields'];
        $title = mb_strtolower($fields['title']);
        $date = substr($fields['start_date'], 0, 10);
        $matches = get_posts([
            'post_type' => 'event', 'post_status' => 'publish', 'title' => $fields['title'],
            'meta_key' => 'start_date', 'meta_value' => $date, 'meta_compare' => 'LIKE',
            'posts_per_page' => 1, 'fields' => 'ids', 'no_found_rows' => true,
        ]);
        if ($matches !== []) {
            return ['A published event has the same title and start date.'];
        }

        foreach ($this->store->list('pending', PHP_INT_MAX, 100) as $row) {
            $candidate = $row['payload']['fields'] ?? [];
            if ($row['id'] !== $exclude && $row['type'] === 'event' && mb_strtolower((string) ($candidate['title'] ?? '')) === $title
                && substr((string) ($candidate['start_date'] ?? ''), 0, 10) === $date) {
                return ['A pending submission has the same title and start date.'];
            }
        }

        return [];
    }
}
