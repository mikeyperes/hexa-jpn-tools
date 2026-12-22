<?php
/** Check published member fields and simulate API failures without changing a post. */

use Hexa\JpnTools\VerifiedProfiles\Entries;
use Hexa\JpnTools\VerifiedProfiles\MemberFields;
use Hexa\JpnTools\VerifiedProfiles\PublicApi;
use Hexa\PluginCore\Fields\Field;

if (!defined('WP_CLI') || !WP_CLI || empty($args[0])) {
    throw new RuntimeException('Run with wp eval-file and a managed member username.');
}

/** Exercise the live Core field reader and WordPress shortcode dispatcher. */
final class JpnMemberFieldsCheck
{
    private int $checks = 0;

    /** Stop at the first mismatch without revealing private post data. */
    private function expect(bool $pass, string $case): void
    {
        ++$this->checks;
        if (!$pass) {
            throw new RuntimeException('Member field check failed: ' . $case);
        }
    }

    /** Use a published snapshot and leave the original loop context intact. */
    public function run(string $username): void
    {
        global $post;
        $previous = $post;
        try {
            $post = get_page_by_path(str_replace('.', '-dot_', $username), OBJECT, 'profile');
            $this->expect($post && get_post_meta($post->ID, Entries::USERNAME, true) === $username, 'member context');
            $id = $post->ID;
            $this->expect(do_shortcode('[jpn_member_field key="username"]') === esc_html($username), 'username');
            $this->expect(do_shortcode('[jpn_member_field key="role"]') === esc_html(get_post_meta($id, 'jpn_member_role', true)), 'role');
            $this->expect(do_shortcode('[jpn_member_field key="' . Entries::SOURCE . '"]') === '', 'non-public key');
            $this->expect(do_shortcode('[jpn_member_answer key=""]') === '', 'empty answer key');
            $rows = Field::get(MemberFields::ANSWERS, $id) ?: [];
            $this->expect(count($rows) === (int) get_post_meta($id, 'jpn_member_answers', true), 'repeater count');
            $lines = [];
            foreach ($rows as $index => $row) {
                $this->expect($row['answer_key'] !== 'bio', 'role excluded from answer list');
                foreach (['question', 'answer'] as $part) {
                    $tag = sprintf('[jpn_member_answer key="%s" part="%s"]', $row['answer_key'], $part);
                    $stored = get_post_meta($id, 'jpn_member_answers_' . $index . '_' . $part, true);
                    $this->expect(do_shortcode($tag) === esc_html($stored), $part . ' stored separately');
                }
                $lines[] = $row['question'] . ': ' . $row['answer'];
            }
            $this->expect(do_shortcode('[jpn_member_answers]') === esc_html(implode("\n", $lines)), 'ordered plain text');
            foreach (MemberFields::LINKS as $key) {
                $url = get_post_meta($id, 'url_' . $key, true);
                $expected = $url === '' ? '' : '<a href="' . esc_url($url) . '">' . esc_html($url) . '</a>';
                $this->expect(do_shortcode('[jpn_member_field key="' . $key . '" format="link"]') === $expected, $key);
            }
            $post = clone $post;
            $post->post_status = 'draft';
            $this->expect(do_shortcode('[jpn_member_field key="username"]') === '', 'draft');
            $post->post_status = 'publish';
            $post->post_type = 'host';
            $this->expect(do_shortcode('[jpn_member_field key="username"][jpn_member_answers]') === '', 'host');
        } finally {
            $post = $previous;
        }
        $this->missingProfile();
        WP_CLI::success($this->checks . ' member field checks passed.');
    }

    /** Stub transport locally so a simulated deletion can never reach the importer. */
    private function missingProfile(): void
    {
        $api = new PublicApi('https://example.org');
        $path = '/m/user-profile/people/fixture';
        foreach ([
            [404, ['code' => 'not_found'], []],
            [404, ['code' => 'not_found', 'message' => 'Changed wording'], []],
            [404, ['code' => 'unknown'], null],
            [404, [], null],
            [503, ['code' => 'not_found'], null],
        ] as [$status, $error, $expected]) {
            $reply = static fn () => ['response' => ['code' => $status], 'body' => wp_json_encode(['error' => $error])];
            add_filter('pre_http_request', $reply);
            add_filter('pre_transient_hexa_jpn_tools_app_backoff', '__return_zero');
            try {
                $this->expect($api->get($path) === $expected, 'missing profile response ' . $status);
                $this->expect($api->get('/other') === null, 'unrelated route');
            } finally {
                remove_filter('pre_http_request', $reply);
                remove_filter('pre_transient_hexa_jpn_tools_app_backoff', '__return_zero');
            }
        }
    }
}

(new JpnMemberFieldsCheck())->run($args[0]);
