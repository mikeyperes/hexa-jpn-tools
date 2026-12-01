<?php
/** Presents the three screens available to a host and redirects the retired sign-in URL. */

declare(strict_types=1);

namespace Hexa\JpnTools\Hosts;

use Hexa\JpnTools\PluginMetadata;
use Hexa\JpnTools\Submissions\SubmissionConfig;
use Hexa\JpnTools\Submissions\SubmissionForms;
use Hexa\PluginCore\WpAdminAjax\AjaxRequest;
use WP_Post;
use WP_Query;

final class HostPortal
{
    private const LEGACY_SIGN_IN = 'host-sign-in';

    /** Keep host access and profile storage separate from the page presentation. */
    public function __construct(private HostProfile $profile = new HostProfile())
    {
    }

    /** Wire login, the own-events views, and automatic review for explicitly trusted hosts. */
    public function register(): void
    {
        if (!HostPortalAccess::enabled()) {
            return;
        }

        (new HostPortalAccess())->register();
        $this->profile->register();
        add_action('admin_menu', [$this, 'menus'], 20);
        add_action('admin_enqueue_scripts', [$this, 'adminStyle']);
        add_filter(PluginMetadata::PREFIX . '_submission_origin', [$this, 'hostSubmission'], 10, 2);
        add_filter(PluginMetadata::PREFIX . '_submission_auto_review', [$this, 'autoReview'], 10, 3);
        add_filter(PluginMetadata::PREFIX . '_submission_return_url', [$this, 'submissionReturn'], 10, 2);
        add_action('template_redirect', [$this, 'redirectLegacySignIn'], 0);
    }

    /** Register only the custom host menu items in host sessions. */
    public function menus(): void
    {
        if (!HostPortalAccess::isHost()) {
            return;
        }

        $tabs = [
            [HostPortalAccess::PROFILE, __('My Profile', PluginMetadata::SLUG), [$this->profile, 'render'], 'dashicons-id'],
            [HostPortalAccess::EVENTS, __('My Events', PluginMetadata::SLUG), [$this, 'events'], 'dashicons-calendar-alt'],
            [HostPortalAccess::SUBMIT, __('Submit an Event', PluginMetadata::SLUG), [$this, 'submit'], 'dashicons-plus-alt2'],
        ];
        foreach ($tabs as [$id, $title, $render, $icon]) {
            add_menu_page($title, $title, 'read', $id, $render, $icon);
        }
    }

    /** Load portal styles on its own three admin views only. */
    public function adminStyle(string $hook): void
    {
        $p = (new AjaxRequest())->key('page', '', 'get');
        if (HostPortalAccess::isHost() && in_array($p, [HostPortalAccess::PROFILE, HostPortalAccess::EVENTS, HostPortalAccess::SUBMIT], true)) {
            $this->style();
        }
    }

    /** Forward old host sign-in bookmarks even after the WordPress page is removed. */
    public function redirectLegacySignIn(): void
    {
        global $wp;
        if (trim((string) ($wp->request ?? ''), '/') === self::LEGACY_SIGN_IN) {
            wp_safe_redirect(SubmissionConfig::login(), 301, 'Hexa JPN Tools');
            exit;
        }
    }

    /** Return records authored by the current host, with a bounded page size. */
    public function records(int $page = 1): WP_Query
    {
        $base = [
            'post_type' => 'event',
            'post_status' => ['publish', 'draft', 'pending', 'future', 'private'],
            'posts_per_page' => 20,
            'paged' => max(1, $page),
        ];
        if (!HostPortalAccess::isHost()) {
            return new WP_Query($base + ['post__in' => [0]]);
        }

        return new WP_Query($base + ['author' => get_current_user_id()]);
    }

    /** Display only the current host's event names, statuses, and public event links. */
    public function events(): void
    {
        if (!HostPortalAccess::isHost()) {
            return;
        }
        $p = max(1, (new AjaxRequest())->int('pagenum', 1, 'get'));
        $results = $this->records($p);
        echo '<div class="wrap jpn-host-portal"><h1>' . esc_html__('My Events', PluginMetadata::SLUG) . '</h1>';
        if ($results->posts === []) {
            echo '<p>' . esc_html__('No events are assigned to your profile.', PluginMetadata::SLUG) . '</p>';
        } else {
            echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__('Event', PluginMetadata::SLUG)
                . '</th><th scope="col">' . esc_html__('Status', PluginMetadata::SLUG) . '</th></tr></thead><tbody>';
            foreach ($results->posts as $event) {
                if ($event instanceof WP_Post && (int) $event->post_author === get_current_user_id()) {
                    $this->eventRow($event);
                }
            }
            echo '</tbody></table>';
        }

        if ($p < $results->max_num_pages) {
            $next = add_query_arg('pagenum', $p + 1, HostPortalAccess::url(HostPortalAccess::EVENTS));
            echo '<p><a class="button" href="' . esc_url($next) . '">' . esc_html__('Older events', PluginMetadata::SLUG) . '</a></p>';
        }
        echo '</div>';
    }

    /** Show the same guarded event intake without exposing the WordPress editor. */
    public function submit(): void
    {
        if (!HostPortalAccess::isHost()) {
            return;
        }

        echo '<div class="wrap jpn-host-portal"><h1>' . esc_html__('Submit an Event', PluginMetadata::SLUG) . '</h1>';
        echo do_shortcode('[' . SubmissionForms::EVENT_SHORTCODE . ']');
        echo '</div>';
    }

    /** Bind host submission identity to the signed-in account instead of user-entered data. */
    public function hostSubmission(array $payload, string $type): array
    {
        if ($type !== 'event' || !HostPortalAccess::isHost()) {
            return $payload;
        }
        $user = wp_get_current_user();
        $payload['host_user_id'] = $user->ID;
        $payload['source'] = 'host_form';
        $payload['name'] = $user->display_name;
        $payload['email'] = strtolower($user->user_email);
        $payload['fields']['host_name'] = $user->display_name;
        return $payload;
    }

    /** Skip local moderation only when staff explicitly saved the existing trust flag. */
    public function autoReview(bool $trusted, string $type, array $payload): bool
    {
        if ($type !== 'event' || !HostPortalAccess::isHost() || (int) ($payload['host_user_id'] ?? 0) !== get_current_user_id()) {
            return $trusted;
        }
        return (string) get_user_meta(get_current_user_id(), 'jpn_auto_approve', true) === '1';
    }

    /** Keep a host in their portal after submitting an event. */
    public function submissionReturn(string $url, string $type): string
    {
        return $type === 'event' && HostPortalAccess::isHost() ? HostPortalAccess::url(HostPortalAccess::SUBMIT) : $url;
    }

    /** Link to public events only and keep host drafts within their own list. */
    private function eventRow(WP_Post $event): void
    {
        $title = esc_html(get_the_title($event));
        if ($event->post_status === 'publish') {
            $title = '<a href="' . esc_url((string) get_permalink($event)) . '">' . $title . '</a>';
        }
        $status = get_post_status_object($event->post_status);
        echo '<tr><td>' . $title . '</td><td>' . esc_html((string) ($status->label ?? $event->post_status)) . '</td></tr>';
    }

    /** Enqueue styles for the host-only admin screens. */
    private function style(): void
    {
        wp_enqueue_style('hexa-jpn-host-portal', HEXA_JPN_TOOLS_PLUGIN_URL . 'assets/host-portal.css', [], PluginMetadata::VERSION);
    }
}
