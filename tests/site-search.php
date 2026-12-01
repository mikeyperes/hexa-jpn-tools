<?php

declare(strict_types=1);

namespace {
    /** @var array<string,callable[]> */
    $GLOBALS['jpn_test_actions'] = [];

    function add_action(string $hook, callable $callback): void
    {
        $GLOBALS['jpn_test_actions'][$hook][] = $callback;
    }

    function get_bloginfo(string $show = ''): string
    {
        return 'JPN Test Site';
    }

    function wp_strip_all_tags(string $text): string
    {
        return trim(strip_tags($text));
    }

    function __(string $text, string $domain = ''): string
    {
        return $text;
    }

    function sanitize_key(string $value): string
    {
        return (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower($value));
    }

    function get_post_types(array $args, string $output): array
    {
        return [
            'post' => (object) ['exclude_from_search' => false],
            'page' => (object) ['exclude_from_search' => false],
            'event' => (object) ['exclude_from_search' => false],
            'service' => (object) ['exclude_from_search' => false],
            'attachment' => (object) ['exclude_from_search' => false],
            'private_note' => (object) ['exclude_from_search' => true],
        ];
    }

    function get_taxonomies(array $args, string $output): array
    {
        return [
            'category' => (object) [],
            'area' => (object) [],
            'post_format' => (object) [],
        ];
    }
}

namespace Hexa\PluginCore\SearchQuery {
    final class ElementorPublicTextIndex
    {
        public const META_KEY = '_hexa_elementor_public_text';
        public static int $registrations = 0;

        public function register(): void
        {
            self::$registrations++;
        }
    }

}

namespace Hexa\PluginCore\Search {
    final class SearchRegistry
    {
        public const REGISTER_ACTION = 'hexa_plugin_core_search_register';
        /** @var array<string,array<string,mixed>> */
        public static array $profiles = [];

        /** @param array<string,mixed> $config */
        public static function register(string $id, array $config): void
        {
            self::$profiles[$id] = $config;
        }
    }
}

namespace {
    $root = dirname(__DIR__);
    require_once $root . '/src/Autoloader.php';
    Hexa\JpnTools\Autoloader::register($root . '/src');
    require_once $root . '/lib/hexa-wordpress-plugin-core/bootstrap.php';
    hexa_plugin_core_register_package('test-jpn-site-search', $root . '/lib/hexa-wordpress-plugin-core');
    HexaPluginCorePackageRegistry::resolve();

    use Hexa\JpnTools\Search\SiteSearch;
    use Hexa\PluginCore\SearchQuery\ElementorPublicTextIndex;
    use Hexa\PluginCore\Search\SearchRegistry;

    final class SearchFixtureQuery
    {
        /** @var array<string,mixed> */
        public array $vars = [];

        public function set(string $key, mixed $value): void
        {
            $this->vars[$key] = $value;
        }
    }

    /** @param array<string|int,mixed> $node @param array<string,mixed> $meta */
    function matches_search_constraints(array $node, array $meta): bool
    {
        if (isset($node['relation'])) {
            $matches = [];
            foreach ($node as $key => $child) {
                if (is_int($key) && is_array($child)) {
                    $matches[] = matches_search_constraints($child, $meta);
                }
            }
            return strtoupper((string) $node['relation']) === 'AND'
                ? !in_array(false, $matches, true)
                : in_array(true, $matches, true);
        }

        $key = (string) ($node['key'] ?? '');
        if ($key === '' || !array_key_exists($key, $meta)) {
            return false;
        }
        $actual = ($node['type'] ?? '') === 'NUMERIC' ? (int) $meta[$key] : (string) $meta[$key];
        $expected = ($node['type'] ?? '') === 'NUMERIC' ? (int) $node['value'] : (string) $node['value'];

        return match ($node['compare'] ?? '=') {
            '>=' => $actual >= $expected,
            '=' => $actual === $expected,
            default => false,
        };
    }

    $assertions = 0;
    $failures = [];
    $expect = static function (bool $condition, string $message) use (&$assertions, &$failures): void {
        $assertions++;
        if (!$condition) {
            $failures[] = $message;
            fwrite(STDERR, "FAIL: {$message}\n");
        }
    };

    $search = new SiteSearch();
    $search->register();

    $expect(ElementorPublicTextIndex::$registrations === 1, 'the public Elementor text index is registered once');
    $actions = $GLOBALS['jpn_test_actions'];
    $expect(count($actions[SearchRegistry::REGISTER_ACTION] ?? []) === 1, 'the site search profile registers once, at first use');
    $expect(isset($actions['elementor/query/' . SiteSearch::UPCOMING_QUERY_ID], $actions['elementor/query/' . SiteSearch::ALL_QUERY_ID]), 'both documented Query IDs are wired');
    foreach ($actions[SearchRegistry::REGISTER_ACTION] ?? [] as $callback) {
        $callback();
    }
    $profile = SearchRegistry::$profiles[SiteSearch::PROFILE] ?? [];
    $expect(($profile['search'] ?? null) === [$search, 'allSettings'], 'the jpn_site profile matches with the all-content search settings');

    $all = $search->allSettings();
    $expect(array_diff(['post', 'page', 'event', 'service'], $all['post_types']) === [], 'all-content covers every public searchable JPN type');
    $expect(!in_array('attachment', $all['post_types'], true) && !in_array('private_note', $all['post_types'], true), 'attachments and excluded content stay out of all-content search');
    $expect(array_diff(['title', 'content', 'excerpt', 'slug'], $all['fields']) === [], 'public titles, body text, excerpts, and slugs are searchable');
    $expect(array_diff(['location', 'location_address', 'additional_information', ElementorPublicTextIndex::META_KEY], $all['custom_fields']) === [], 'locations, event details, and rendered Elementor text are searchable');
    $expect($all['user_reference_fields'] === ['event_host'] && $all['authors'] === true, 'event hosts and public authors are searchable');
    $expect($all['taxonomies'] === ['category', 'area'], 'public topics and areas are searchable without post-format noise');
    $expect($all['results_per_page'] === 12 && $all['orderby'] === 'relevance', 'all-content keeps bounded relevance ordering');
    $expect($all['time_window'] === [
        'start_meta_key' => 'start_date_timestamp',
        'end_meta_key' => 'end_date_timestamp',
        'precision_meta_key' => 'start_date_precision',
        'date_only_value' => 'date',
        'post_types' => ['event'],
    ], 'JPN declares only its canonical event timestamp, precision, and eligible post type fields');

    $query = new SearchFixtureQuery();
    $configured = $search->configureUpcomingQuery($query);
    $constraints = $configured['meta_constraints'];
    $now = (int) $constraints[0]['value'];
    $today = (int) $constraints[2][1]['value'];
    $beforeToday = $today - 1;
    $futureDay = $now + 86400;

    $expect($query->vars['post_type'] === ['event'], 'upcoming configuration cannot escape the event type');
    $expect($query->vars['meta_key'] === 'start_date_timestamp', 'upcoming ordering uses the canonical start timestamp');
    $expect($query->vars['orderby'] === ['meta_value_num' => 'ASC', 'ID' => 'ASC'] && $query->vars['order'] === 'ASC', 'upcoming events are stable and soonest-first');
    $expect(matches_search_constraints($constraints, ['start_date_timestamp' => $now + 60]), 'a future timed event is upcoming');
    $expect(matches_search_constraints($constraints, ['start_date_timestamp' => $now - 3600, 'end_date_timestamp' => $now + 3600]), 'an ongoing timed event remains upcoming through its end time');
    $expect(!matches_search_constraints($constraints, ['start_date_timestamp' => $now - 7200, 'end_date_timestamp' => $now - 60]), 'an ended timed event is excluded');
    $expect(matches_search_constraints($constraints, ['start_date_precision' => 'date', 'start_date_timestamp' => $today]), 'a date-only event remains upcoming throughout its local start day');
    $expect(matches_search_constraints($constraints, ['start_date_precision' => 'date', 'start_date_timestamp' => $beforeToday, 'end_date_timestamp' => $today]), 'a multi-day date-only event remains upcoming through its final local day');
    $expect(!matches_search_constraints($constraints, ['start_date_precision' => 'date', 'start_date_timestamp' => $beforeToday, 'end_date_timestamp' => $beforeToday]), 'a date-only event whose final local day passed is excluded');
    $expect(matches_search_constraints($constraints, ['start_date_precision' => 'date', 'start_date_timestamp' => $futureDay]), 'a future date-only event is upcoming');

    $plugin = (string) file_get_contents(dirname(__DIR__) . '/src/Plugin.php');
    $expect(str_contains($plugin, 'use Hexa\\JpnTools\\Search\\SiteSearch;'), 'the plugin bootstrap imports the site-search owner');
    // Summary: check the bootstrap's named search service.
    // Issue: the test expected an inline constructor after the instance was shared with EventFilters.
    // Solution: assert registration and dependency injection so the fixture checks the active wiring.
    // Test: tests/site-search.php.
    $expect(str_contains($plugin, '$siteSearch = new SiteSearch();')
        && str_contains($plugin, '$siteSearch->register();')
        && str_contains($plugin, 'new EventFilters($relations, $siteSearch)'), 'the plugin boots one search service and shares it with the filters');

    if ($failures !== []) {
        fwrite(STDERR, sprintf("%d/%d search assertions failed.\n", count($failures), $assertions));
        exit(1);
    }

    fwrite(STDOUT, sprintf("PASS: %d JPN search wiring, source, and date-boundary assertions.\n", $assertions));
}
