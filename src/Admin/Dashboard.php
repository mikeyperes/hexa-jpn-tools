<?php
/** Presents the single JPN Tools admin page and its registered sections. */

declare(strict_types=1);

namespace Hexa\JpnTools\Admin;

use Hexa\JpnTools\Content\LatestVideo;
use Hexa\JpnTools\Integration\CoreIntegration;
use Hexa\JpnTools\PluginMetadata;
use Hexa\JpnTools\Shortcodes\ShortcodeCatalog;
use Hexa\JpnTools\Sitemaps\SitemapTypes;
use Hexa\JpnTools\VerifiedProfiles\Settings as ProfileSettings;
use Hexa\PluginCore\CorePackageUpdates\CorePackagePanelRenderer;
use Hexa\PluginCore\Fields\FieldGroups;
use Hexa\PluginCore\Fields\Form;
use Hexa\PluginCore\PluginUpdates\UpdaterPanelRenderer;
use Hexa\PluginCore\ShortcodeRegistry\ShortcodeDisplayRenderer;
use Hexa\PluginCore\Sitemaps\SitemapsPanel;
use Hexa\PluginCore\WpAdminAjax\AjaxRequest;
use Hexa\PluginCore\WpAdminTabs\HostTabsRenderer;
use Hexa\PluginCore\WpAdminTabs\TabDefinition;
use Hexa\PluginCore\WpAdminTabs\TabRegistry;

final class Dashboard
{
    public const TABS_FILTER = 'hexa_jpn_tools_dashboard_tabs';
    public const RENDER_FILTER = 'hexa_jpn_tools_render_dashboard_tab';

    /** Accept the existing exports service so links and AJAX use the same period logic. */
    public function __construct(private EventExports $exports)
    {
    }

    /** Register admin navigation and process field forms before headers are sent. */
    public function register(): void
    {
        add_action('admin_menu', [$this, 'redirectLegacyDashboard']);
        add_action('admin_menu', [$this, 'menu']);
    }

    /** Add one menu entry, with field assets only on sections that render them. */
    public function menu(): void
    {
        $screen = add_options_page(
            __('JPN Tools', PluginMetadata::SLUG),
            __('JPN Tools', PluginMetadata::SLUG),
            PluginMetadata::CAPABILITY,
            PluginMetadata::ADMIN_PAGE,
            [$this, 'render']
        );
        if ($screen && in_array($this->activeTab(), ['notifications', 'latest-video'], true)) {
            add_action('load-' . $screen, static function (): void {
                Form::head();
                add_action('admin_enqueue_scripts', [Form::class, 'enqueue']);
            });
        }
    }

    /** Keep old dashboard bookmarks usable after consolidating the menu. */
    public function redirectLegacyDashboard(): void
    {
        if (!current_user_can(PluginMetadata::CAPABILITY)) {
            return;
        }

        global $pagenow;

        $old = (new AjaxRequest())->key('page', '', 'get');

        // Summary: preserve bookmarks and email links to the former top-level dashboard.
        // Issue: WordPress can reject the old admin.php URL once the dashboard moves under Settings.
        // Solution: redirect before WordPress checks the menu page, carrying the original query to the canonical URL.
        if ($pagenow === 'admin.php' && $old === PluginMetadata::ADMIN_PAGE) {
            $query = wp_unslash($_GET);
            unset($query['page']);
            $queryString = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
            $destination = PluginMetadata::adminUrl();
            wp_safe_redirect($queryString === '' ? $destination : $destination . '&' . $queryString);
            exit;
        }

        $tabs = ['notifications-dashboard' => 'notifications', LatestVideo::PAGE => 'latest-video'];
        if (isset($tabs[$old])) {
            wp_safe_redirect(PluginMetadata::adminUrl($tabs[$old]));
            exit;
        }
    }

    /** Read a section key from the dashboard URL without accepting array input. */
    public function activeTab(): string
    {
        return (new AjaxRequest())->key('tab', 'notifications', 'get');
    }

    /** Render Core's tab navigation and invoke only the selected section. */
    public function render(): void
    {
        if (!current_user_can(PluginMetadata::CAPABILITY)) {
            return;
        }

        $registry = $this->registry();
        $tabs = [];
        foreach ($registry->all() as $id => $definition) {
            $tabs[$id] = $definition->label;
        }
        $tabs = apply_filters(self::TABS_FILTER, $tabs);
        $groups = [
            ['label' => __('Events', PluginMetadata::SLUG), 'tabs' => ['notifications', 'latest-video']],
            ['label' => __('Website', PluginMetadata::SLUG), 'tabs' => ['shortcodes', 'verified-profiles', 'sitemaps']],
            ['label' => __('Maintenance', PluginMetadata::SLUG), 'tabs' => ['update-center', 'hexa-core']],
        ];

        echo '<div class="wrap"><h1>' . esc_html__('JPN Tools', PluginMetadata::SLUG) . '</h1>';
        (new HostTabsRenderer())->render([
            'tabs' => $tabs,
            'active' => $this->activeTab(),
            'page_url' => PluginMetadata::adminUrl(),
            'root_id' => 'hexa-jpn-tools-tabs',
            'panel_id' => 'hexa-jpn-tools-tab',
            'label' => __('JPN Tools sections', PluginMetadata::SLUG),
            'layout' => 'sidebar',
            'groups' => apply_filters('hexa_jpn_tools_dashboard_tab_groups', $groups),
            'render_callback' => static function (string $tab) use ($registry): void {
                if (!apply_filters(self::RENDER_FILTER, false, $tab)) {
                    $definition = $registry->get($tab);
                    if ($definition !== null) {
                        ($definition->renderer)();
                    }
                }
            },
        ]);
        echo '</div>';
    }

    /** Keep tab definitions and rendering callbacks together. */
    private function registry(): TabRegistry
    {
        return (new TabRegistry())
            ->add(new TabDefinition('notifications', __('Notifications', PluginMetadata::SLUG), function (): void {
                $this->optionFields('notifications-dashboard', 'notifications');
                $this->exports->render();
            }))
            ->add(new TabDefinition('latest-video', __('Latest Video', PluginMetadata::SLUG), function (): void {
                $this->optionFields(LatestVideo::PAGE, 'latest-video');
            }))
            ->add(new TabDefinition('shortcodes', __('Shortcodes', PluginMetadata::SLUG), static function (): void {
                echo (new ShortcodeDisplayRenderer())->render(ShortcodeCatalog::displayRows());
            }))
            ->add(new TabDefinition('verified-profiles', __('Verified Profiles', PluginMetadata::SLUG), [ProfileSettings::class, 'render']))
            ->add(new TabDefinition('sitemaps', __('Sitemaps', PluginMetadata::SLUG), static function (): void {
                SitemapsPanel::render(SitemapTypes::SLUG);
            }))
            ->add(new TabDefinition('update-center', __('Update Center', PluginMetadata::SLUG), static function (): void {
                (new UpdaterPanelRenderer(CoreIntegration::updaterConfig()))->render();
                (new CorePackagePanelRenderer(CoreIntegration::corePackageConfig()))->render();
            }));
    }

    /** Reuse existing Core field groups and option storage under their historical identifiers. */
    private function optionFields(string $legacyPage, string $tab): void
    {
        $groups = FieldGroups::for_screen(['options_page' => $legacyPage]);
        if ($groups === []) {
            return;
        }

        Form::render([
            'post_id' => 'options',
            'field_groups' => array_column($groups, 'key'),
            'submit_value' => __('Save settings', PluginMetadata::SLUG),
            'updated_message' => __('Settings saved.', PluginMetadata::SLUG),
            'return' => add_query_arg('updated', 'true', PluginMetadata::adminUrl($tab)),
        ]);
    }
}
