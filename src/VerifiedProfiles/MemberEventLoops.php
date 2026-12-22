<?php
/** Connect member attendance to native Elementor Loop Grids and their event rows. */

declare(strict_types=1);

namespace Hexa\JpnTools\VerifiedProfiles;

use Hexa\JpnTools\Shortcodes\ShortcodeCatalog;
use Hexa\PluginCore\ShortcodeRegistry\ElementorShortcodeVisibility;

/** Keep the outer profile as the answer owner while Elementor changes the current event. */
final class MemberEventLoops
{
    private array $lists = [];

    /** Give each grid a separate Query ID and optional empty-section class. */
    public function register(): void
    {
        foreach (array_keys(MemberFields::EVENTS) as $period) {
            add_action('elementor/query/jpn_member_' . $period . '_events',
                fn (\WP_Query $query) => $this->configure($query, $period));
        }
        add_filter('wp_get_attachment_image_attributes', [$this, 'imageAlt'], 10, 2);
        add_filter('elementor/frontend/container/should_render', [$this, 'visible'], 10, 2);
        add_filter('elementor/frontend/widget/should_render', [$this, 'visible'], 10, 2);
        ShortcodeCatalog::add('jpn_member_event_maybe', [$this, 'maybe'], 'Member event maybe',
            'Maybe only for a future event this member marked maybe.');
        ElementorShortcodeVisibility::omit_empty_widgets_for(['jpn_member_event_maybe']);
    }

    /** Use the original page or Elementor's local pagination URL, never a supplied member ID. */
    private function member(): int
    {
        $post = get_queried_object();
        $base = get_query_var('pagination_base_url');
        if (is_string($base) && $base !== '') {
            if (wp_parse_url($base, PHP_URL_HOST) !== wp_parse_url(home_url(), PHP_URL_HOST)) {
                return 0;
            }
            $path = (string) wp_parse_url($base, PHP_URL_PATH);
            $username = basename(untrailingslashit($path));
            $post = get_page_by_path(str_replace('.', '-dot_', $username), OBJECT, ['profile']);
            if (!$post || untrailingslashit($path) !== untrailingslashit((string) wp_parse_url(get_permalink($post), PHP_URL_PATH))) {
                return 0;
            }
        }
        return $post instanceof \WP_Post && $post->post_type === 'profile' && $post->post_status === 'publish'
            && !post_password_required($post) && get_post_meta($post->ID, Entries::SOURCE, true) ? $post->ID : 0;
    }

    /** Share one ordered, public selection across the container, grid and individual rows. */
    private function events(string $period): array
    {
        $id = $this->member();
        if (!$id) {
            return [];
        }
        return $this->lists[$id][$period] ??= MemberEvents::select(MemberEvents::available($id), $period, time());
    }

    /** Leave the widget's page, page size and offset intact for Load more and separate page counters. */
    public function configure(\WP_Query $query, string $period): void
    {
        $query->set('post_type', 'event');
        $query->set('post_status', 'publish');
        $query->set('has_password', false);
        // An empty post__in would make WordPress return every event.
        $query->set('post__in', array_keys($this->events($period)) ?: [0]);
        $query->set('orderby', 'post__in');
        $query->set('ignore_sticky_posts', true);
        $query->set('no_found_rows', false);
    }

    /** Hide an opted-in grid or its entire titled container, leaving editing controls available. */
    public function visible(bool $show, object $element): bool
    {
        if (!$show) {
            return false;
        }
        $key = $element->get_type() === 'container' ? 'css_classes' : '_css_classes';
        $classes = preg_split('/\s+/', (string) $element->get_settings($key));
        foreach (array_keys(MemberFields::EVENTS) as $period) {
            if (in_array('jpn-member-has-' . $period, $classes, true)) {
                return \Elementor\Plugin::$instance->editor->is_edit_mode()
                    || \Elementor\Plugin::$instance->preview->is_preview_mode() || (bool) $this->events($period);
            }
        }
        return true;
    }

    /** Set the native grid's local featured image alt without changing attachment metadata. */
    public function imageAlt(array $attributes, \WP_Post $attachment): array
    {
        $id = get_the_ID();
        if ($this->lists && $id && get_post_type($id) === 'event' && get_post_thumbnail_id($id) === $attachment->ID
            && (isset($this->events('upcoming')[$id]) || isset($this->events('past')[$id]))) {
            $attributes['alt'] = wp_strip_all_tags(get_post_field('post_title', $id, 'raw'));
        }
        return $attributes;
    }

    /** A missing answer, a going response and a concluded event all have no badge. */
    public function maybe(): string
    {
        $id = get_the_ID();
        return $id && get_post_type($id) === 'event' && ($this->events('upcoming')[$id]['status'] ?? '') === 'maybe'
            ? esc_html__('Maybe', 'hexa-jpn-tools') : '';
    }
}
