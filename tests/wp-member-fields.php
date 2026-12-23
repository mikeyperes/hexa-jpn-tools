<?php
/** Check published member fields and simulate API failures without changing a post. */

use Hexa\JpnTools\VerifiedProfiles\Entries;
use Hexa\JpnTools\VerifiedProfiles\MemberEvents;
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
            $this->expect(do_shortcode('[jpn_member_field key="bio"]') === esc_html(get_post_meta($id, 'jpn_member_bio', true)), 'bio');
            $this->expect(do_shortcode('[jpn_member_field key="title"]') === do_shortcode('[jpn_member_field key="role"]'), 'title alias');
            $this->attendance($id);
            $this->expect(do_shortcode('[jpn_member_field key="' . Entries::SOURCE . '"]') === '', 'non-public key');
            $this->expect(do_shortcode('[jpn_member_answer key=""]') === '', 'empty answer key');
            $rows = Field::get(MemberFields::ANSWERS, $id) ?: [];
            $this->expect(count($rows) === (int) get_post_meta($id, 'jpn_member_answers', true), 'repeater count');
            $lines = [];
            foreach ($rows as $index => $row) {
                $this->expect(!in_array($row['answer_key'], ['title', 'bio'], true), 'title and bio excluded from answer list');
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
            $this->publicMedia($id);
            $post = clone $post;
            $post->post_status = 'draft';
            $this->expect(do_shortcode('[jpn_member_field key="username"]') === '', 'draft');
            $this->emptyMedia('draft');
            $post->post_status = 'publish';
            $post->post_type = 'host';
            $this->expect(do_shortcode('[jpn_member_field key="username"][jpn_member_answers]') === '', 'host');
            $this->emptyMedia('host');
        } finally {
            $post = $previous;
        }
        $this->missingProfile();
        WP_CLI::success($this->checks . ' member field checks passed.');
    }

    /** Check the start boundary, failed and empty replies, and both real paginated queries without saving. */
    private function attendance(int $id): void
    {
        $now = time();
        $rows = [];
        foreach (['going', 'maybe'] as $i => $status) {
            $rows[] = ['event_id' => $i + 1, 'status' => $status, 'starts_at' => gmdate('Y-m-d\TH:i:s\Z', $now)];
        }
        $this->expect(count(MemberEvents::select($rows, 'upcoming', $now - 1)) === 2, 'before start');
        $this->expect(MemberEvents::select($rows, 'upcoming', $now) === [], 'at start');
        $this->expect(array_keys(MemberEvents::select($rows, 'past', $now)) === [1], 'only going rolls over');
        $this->expect(MemberEvents::snapshot(null) === [] && MemberEvents::snapshot(['past' => []]) === [], 'preserve on failure');
        $empty = MemberEvents::snapshot(['upcoming' => [], 'past' => []]);
        $this->expect($empty === array_fill_keys(array_values(MemberFields::EVENTS), []), 'withdraw both lists');

        $previous = get_query_var('pagination_base_url');
        try {
            set_query_var('pagination_base_url', get_permalink($id));
            foreach (array_keys(MemberFields::EVENTS) as $period) {
                $tag = '[jpn_member_events period="' . $period . '"]';
                $list = do_shortcode($tag);
                $ids = array_map('intval', array_column(MemberEvents::rows($id, $period), 'event_id'));
                $this->expect(substr_count($list, '<li class="jpn-member-event">') === count($ids), $period . ' list');
                $this->expect(($list === '') === !$ids, $period . ' empty wrapper');
                $query = new WP_Query();
                $query->set('posts_per_page', 2);
                $query->set('paged', 2);
                do_action('elementor/query/jpn_member_' . $period . '_events', $query);
                $this->expect($query->get('post__in') === ($ids ?: [0]), $period . ' grid selection');
                $page = new WP_Query($query->query_vars);
                $this->expect(wp_list_pluck($page->posts, 'ID') === array_slice($ids, 2, 2), $period . ' second page');
            }
            set_query_var('pagination_base_url', 'https://example.invalid/profile/unknown/');
            $query = new WP_Query();
            do_action('elementor/query/jpn_member_upcoming_events', $query);
            $this->expect($query->get('post__in') === [0], 'never fall back to all events');
        } finally {
            set_query_var('pagination_base_url', $previous);
        }
    }

    /** Check the real tag and widget against the current snapshot without saving a template. */
    private function publicMedia(int $id): void
    {
        $photo = get_post_meta($id, 'photo_gallery', true)[0]['url'] ?? '';
        $website = get_post_meta($id, 'url_website', true);
        $label = do_shortcode('[jpn_member_field key="website_label"]');
        $this->expect($label === esc_html(untrailingslashit(str_replace('https://', '', $website))), 'website label');
        $tag = \Elementor\Plugin::$instance->dynamic_tags->create_tag('membercheck', 'jpn-member-photo');
        $this->expect($tag && in_array('image', $tag->get_categories(), true), 'registered image tag');
        $this->expect($tag->get_content() === ['id' => '', 'url' => $photo], 'remote photo without attachment');
        $html = $this->imageWidget();
        $this->expect($photo === '' ? $html === '' : str_contains($html, 'src="' . esc_url($photo) . '"'), 'image widget');
        WP_CLI::line('jpn-member-photo = ' . $tag->get_content()['url']);
        WP_CLI::line('website_label = ' . $label);

        // Simulate withdrawn fields for this post only. Leave the stored snapshot untouched.
        $missing = static fn ($value, $postId, $key) => $postId === $id && in_array($key, ['photo_gallery', 'url_website'], true)
            ? [''] : $value;
        add_filter('get_post_metadata', $missing, 10, 3);
        try {
            $this->emptyMedia('withdrawn fields');
            $this->expect($this->imageWidget() === '', 'no empty widget wrapper or placeholder');
        } finally {
            remove_filter('get_post_metadata', $missing, 10);
        }
    }

    /** Render a fresh Elementor Image widget to check the complete dynamic binding. */
    private function imageWidget(): string
    {
        $elementor = \Elementor\Plugin::$instance;
        $binding = $elementor->dynamic_tags->tag_data_to_tag_text('membercheck', 'jpn-member-photo');
        $widget = $elementor->elements_manager->create_element_instance([
            'id' => 'memberimage', 'elType' => 'widget', 'widgetType' => 'image',
            'settings' => ['__dynamic__' => ['image' => $binding]],
        ]);
        ob_start();
        try {
            $widget->print_element();
            return trim(ob_get_contents());
        } finally {
            ob_end_clean();
        }
    }

    /** Confirm both public fields disappear outside an eligible member context. */
    private function emptyMedia(string $case): void
    {
        $image = \Elementor\Plugin::$instance->dynamic_tags->get_tag_data_content('membercheck', 'jpn-member-photo');
        $this->expect($image === ['id' => '', 'url' => ''], $case . ' photo');
        $this->expect(do_shortcode('[jpn_member_field key="website_label"]') === '', $case . ' website label');
    }

    /** Stub transport locally so a simulated deletion can never reach the importer. */
    private function missingProfile(): void
    {
        $api = new PublicApi('https://example.org');
        foreach (['/m/user-profile/people/fixture', '/m/user-profile/usernames/fixture'] as $path) {
            $this->missingReplies($api, $path);
        }
    }

    /** Every reply a missing member can give on one route. */
    private function missingReplies(PublicApi $api, string $path): void
    {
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
