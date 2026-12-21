<?php
/** Connect JPN links and search visibility to the configured SMP post types. */

declare(strict_types=1);

namespace Hexa\JpnTools\VerifiedProfiles;

/** Apply public address rules only after the site enables the integration. */
final class Routing
{
    private array $links = [];

    /** Keep the public member endpoint limited to individual profile pages. */
    public static function individualPages(array $args): array
    {
        // Summary: publish a member by username without exposing a downloadable directory.
        // Issue: the default REST collection and archive list every synced member.
        // Solution: turn off collection discovery at registration and retain single-page routing.
        $args['show_in_rest'] = false;
        $args['exclude_from_search'] = true;
        $args['has_archive'] = false;
        $args['rewrite']['feeds'] = false;
        return $args;
    }

    /** Share one link resolver across the map, lists, event cards and WordPress authors. */
    public function register(): void
    {
        add_action('hexa_jpn_tools_prepare_host_links', [$this, 'prime']);
        add_filter('author_link', [$this, 'author'], 20, 2);
        add_action('template_redirect', [$this, 'redirect'], 0);
        add_filter('rest_prepare_user', [$this, 'publicUser'], 100, 3);
        add_filter('post_type_link', [$this, 'memberLink'], 10, 2);
        add_filter('request', [$this, 'memberRequest']);
        add_action('pre_get_posts', [$this, 'preventListing']);
        add_filter('do_redirect_guess_404_permalink', [$this, 'allowGuess']);
        add_filter('rank_math/frontend/robots', [$this, 'robots'], 99);
        add_filter('wp_robots', [$this, 'coreRobots'], 99);
        add_filter('wp_sitemaps_post_types', [$this, 'sitemaps']);
        add_filter('rank_math/sitemap/exclude_post_type', [$this, 'exclude'], 99, 2);
    }

    /** Load published entries for a whole card group instead of one query per result. */
    public function prime(array $ids): void
    {
        $missing = array_diff($ids, array_keys($this->links));
        if (!$missing) {
            return;
        }
        $this->links += array_fill_keys($missing, '');
        $posts = get_posts(['post_type' => 'host', 'post_status' => 'publish', 'author__in' => $missing,
            'meta_key' => Entries::SOURCE, 'numberposts' => count($missing), 'update_post_term_cache' => false]);
        foreach ($posts as $post) {
            $id = (int) $post->post_author;
            if ($id === (int) get_post_meta($post->ID, Entries::SOURCE, true) && Hosts::eligible($id)) {
                $this->links[$id] = get_permalink($post);
            }
        }
    }

    /** Leave authors without a published host entry on their existing URL. */
    public function author(string $url, int $id): string
    {
        if ($id <= 0 || !Hosts::eligible($id)) {
            return $url;
        }
        $this->prime([$id]);
        return $this->links[$id] ?: $url;
    }

    /** Redirect the old host archive only, preserving other authors and feeds. */
    public function redirect(): void
    {
        if (!is_author() || is_feed() || is_paged()) {
            return;
        }
        $id = get_queried_object_id();
        $url = $this->author('', $id);
        if ($url && wp_safe_redirect($url, 301, 'Hexa JPN Tools')) {
            exit;
        }
    }

    /** Keep public host user responses free of login email and derived Gravatar addresses. */
    public function publicUser(\WP_REST_Response $response, \WP_User $user, \WP_REST_Request $request): \WP_REST_Response
    {
        if ($request->get_param('context') !== 'edit' && Hosts::eligible($user->ID)) {
            $data = $response->get_data();
            unset($data['email'], $data['user_email'], $data['avatar_urls']);
            $response->set_data($data);
        }
        return $response;
    }

    /** Keep the public username intact, including dots WordPress would replace. */
    public function memberLink(string $url, \WP_Post $post): string
    {
        if ($post->post_type !== 'profile' || !str_contains($post->post_name, '-dot_')) {
            return $url;
        }
        $username = get_post_meta($post->ID, Entries::USERNAME, true);
        return $username ? str_replace('/' . $post->post_name, '/' . $username, $url) : $url;
    }

    /** Resolve dotted member URLs to the corresponding unique WordPress slug. */
    public function memberRequest(array $vars): array
    {
        if (isset($vars['profile']) && is_string($vars['profile']) && str_contains($vars['profile'], '.')) {
            $vars['profile'] = $vars['name'] = str_replace('.', '-dot_', $vars['profile']);
        }
        return $vars;
    }

    /** Block explicit public collection queries, including stale archive routes. */
    public function preventListing(\WP_Query $query): void
    {
        if (!is_admin() && $query->is_main_query() && !$query->is_singular()
            && in_array('profile', (array) $query->get('post_type'), true)) {
            $query->set('post__in', [0]);
            $query->set_404();
        }
    }

    /** A missing member must not redirect to a similar username. */
    public function allowGuess(bool $allow): bool
    {
        return get_query_var('profile') || get_query_var('post_type') === 'profile' ? false : $allow;
    }

    /** Decide visibility only for the profile kinds owned by this integration. */
    private function indexable(): ?bool
    {
        if (is_singular('profile') || is_post_type_archive('profile')) {
            return false;
        }
        return is_singular('host') && get_option('blog_public') ? true : null;
    }

    /** Supply the directive through Rank Math's own output. */
    public function robots(array $robots): array
    {
        $index = $this->indexable();
        if ($index !== null) {
            $robots['index'] = $index ? 'index' : 'noindex';
        }
        return $robots;
    }

    /** Keep native WordPress output consistent on cities without Rank Math. */
    public function coreRobots(array $robots): array
    {
        $index = $this->indexable();
        if ($index !== null) {
            unset($robots['noindex'], $robots['index']);
            $robots[$index ? 'index' : 'noindex'] = true;
        }
        return $robots;
    }

    /** Exclude members from native XML sitemaps. */
    public function sitemaps(array $types): array
    {
        unset($types['profile']);
        return $types;
    }

    /** Prevent accidental inclusion in a Rank Math member sitemap. */
    public function exclude(bool $excluded, string $type): bool
    {
        return $type === 'profile' || $excluded;
    }
}
