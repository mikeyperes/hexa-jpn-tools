<?php
/** Restricts opted-in host accounts to their own portal and direct request permissions. */

declare(strict_types=1);

namespace Hexa\JpnTools\Hosts;

use Hexa\JpnTools\Admin\HostRole;
use Hexa\JpnTools\PluginMetadata;
use Hexa\PluginCore\WpAdminAjax\AjaxRequest;
use Hexa\PluginCore\WpAdminUiCleanup\CleanupPresets;
use Hexa\PluginCore\WpAdminUiCleanup\CleanupRegistry;
use WP_Admin_Bar;
use WP_User;

final class HostPortalAccess
{
    public const ENABLED = PluginMetadata::PREFIX . '_host_portal_enabled';
    public const PROFILE = 'jpn-host-profile';
    public const EVENTS = 'jpn-host-events';
    public const SUBMIT = 'jpn-host-submit-event';
    private const PAGES = [self::PROFILE, self::EVENTS, self::SUBMIT];

    /** Keep brand and permissions opt-in for each WordPress site. */
    public static function enabled(): bool
    {
        return (bool) get_option(self::ENABLED, false);
    }

    /** Apply the portal to the dedicated host role without altering staff accounts. */
    public static function isHost(?WP_User $user = null): bool
    {
        $user ??= wp_get_current_user();
        return $user->exists()
            && array_values($user->roles) === [HostRole::ROLE]
            && (!is_multisite() || !is_super_admin($user->ID));
    }

    /** Generate one of the approved admin page links. */
    public static function url(string $page = self::PROFILE): string
    {
        return admin_url('admin.php?page=' . $page);
    }

    /** Scope the access filters and Core's visual cleanup to the host session. */
    public function register(): void
    {
        add_filter('user_has_cap', [$this, 'capabilities'], 100, 4);
        add_filter('login_redirect', [$this, 'loginRedirect'], 20, 3);
        add_action('admin_init', [$this, 'guardAdmin'], 5);
        add_action('admin_menu', [$this, 'trimMenu'], PHP_INT_MAX);
        add_action('admin_bar_menu', [$this, 'trimAdminBar'], PHP_INT_MAX);
        add_filter('show_admin_bar', static fn (bool $show): bool => self::isHost() ? false : $show);

        if (self::isHost()) {
            (new CleanupRegistry([
                'option_prefix' => PluginMetadata::PREFIX . '_host_cleanup_',
                'ajax_action' => '',
                'capability' => PluginMetadata::CAPABILITY,
                'options' => [
                    'host-notices' => CleanupPresets::client_notices(['default' => true]),
                ],
            ]))->register();
        }
    }

    /** Grant hosts only the baseline account capabilities used by the custom portal. */
    public function capabilities(array $caps, array $required, array $args, WP_User $user): array
    {
        if (!self::isHost($user)) {
            return $caps;
        }
        return array_intersect_key($caps, ['read' => true, 'exist' => true, 'level_0' => true]);
    }

    /** Return every authenticated host to their own profile on sign-in. */
    public function loginRedirect(string $default, string $requested, mixed $user): string
    {
        return $user instanceof WP_User && self::isHost($user) ? self::url() : $default;
    }

    /** Prevent direct access to other WordPress admin screens even when given their URLs. */
    public function guardAdmin(): void
    {
        global $pagenow;
        if (!self::isHost() || (defined('WP_CLI') && WP_CLI)) {
            return;
        }

        $request = new AjaxRequest();
        if ($pagenow === 'admin.php' && in_array($request->key('page', '', 'get'), self::PAGES, true)) {
            return;
        }
        if ($pagenow === 'admin-post.php'
            && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
            && $request->key('action', '', 'post') === HostProfile::SAVE_ACTION) {
            return;
        }

        wp_safe_redirect(self::url());
        exit;
    }

    /** Keep only the three JPN Tools screens in the host sidebar. */
    public function trimMenu(): void
    {
        global $menu;
        if (!self::isHost()) {
            return;
        }
        foreach ($menu as $entry) {
            $slug = (string) ($entry[2] ?? '');
            if ($slug !== '' && !in_array($slug, self::PAGES, true)) {
                remove_menu_page($slug);
            }
        }
    }

    /** Limit the admin toolbar to the account menu and its logout control. */
    public function trimAdminBar(WP_Admin_Bar $bar): void
    {
        if (!self::isHost()) {
            return;
        }
        foreach ((array) $bar->get_nodes() as $node) {
            if (!in_array($node->id, ['top-secondary', 'my-account', 'user-actions', 'logout'], true)) {
                $bar->remove_node($node->id);
            }
        }
    }
}
