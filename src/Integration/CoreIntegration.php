<?php

declare(strict_types=1);

namespace Hexa\JpnTools\Integration;

use Hexa\JpnTools\Admin\Dashboard;
use Hexa\JpnTools\PluginMetadata;
use Hexa\PluginCore\Calendar\CalendarModule;
use Hexa\PluginCore\CoreBootstrap\CoreBootstrap;
use Hexa\PluginCore\CorePackageUpdates\CorePackageAjaxController;
use Hexa\PluginCore\CorePackageUpdates\CorePackageConfig;
use Hexa\PluginCore\CoreRuntime\PluginContext;
use Hexa\PluginCore\Search\SearchModule;
use Hexa\PluginCore\Map\MapModule;
use Hexa\PluginCore\PluginUpdates\GitHubPluginUpdater;
use Hexa\PluginCore\PluginUpdates\UpdaterAjaxController;
use Hexa\PluginCore\PluginUpdates\UpdaterConfig;
use Hexa\PluginCore\Sitemaps\SitemapModule;
use Hexa\PluginCore\WpAdminTabs\CoreTabConfig;
use Hexa\PluginCore\WpAdminTabs\CoreTabModule;

final class CoreIntegration
{
    private static ?CoreBootstrap $bootstrap = null;
    private static ?UpdaterConfig $updater = null;
    private static ?CorePackageConfig $corePackage = null;

    public static function boot(): void
    {
        if (self::$bootstrap instanceof CoreBootstrap) {
            return;
        }

        if (!class_exists(PluginContext::class) || !class_exists(CoreBootstrap::class)) {
            return;
        }

        $context = new PluginContext([
            'slug'        => PluginMetadata::SLUG,
            'basename'    => HEXA_JPN_TOOLS_PLUGIN_BASENAME,
            'version'     => HEXA_JPN_TOOLS_VERSION,
            'path'        => HEXA_JPN_TOOLS_PLUGIN_DIR,
            'url'         => plugin_dir_url(HEXA_JPN_TOOLS_PLUGIN_FILE),
            'github_repo' => PluginMetadata::REPO,
            'admin_page'  => PluginMetadata::adminUrl(),
            'capability'  => PluginMetadata::CAPABILITY,
        ]);

        self::$bootstrap = (new CoreBootstrap($context))
            ->add_module(new GitHubPluginUpdater(self::updaterConfig()))
            ->add_module(new UpdaterAjaxController(self::updaterConfig()))
            ->add_module(new SitemapModule())
            ->add_module(new CoreTabModule(new CoreTabConfig([
                'tabs_filter' => Dashboard::TABS_FILTER,
                'render_filter' => Dashboard::RENDER_FILTER,
                'capability' => PluginMetadata::CAPABILITY,
                'core_root' => HEXA_JPN_TOOLS_PLUGIN_DIR . 'lib/hexa-wordpress-plugin-core',
                'readme_path' => HEXA_JPN_TOOLS_PLUGIN_DIR . 'lib/hexa-wordpress-plugin-core/README.md',
                'library_path' => HEXA_JPN_TOOLS_PLUGIN_DIR . 'HEXA_PLUGIN_CORE_LIBRARY.md',
            ])));

        if (class_exists(SearchModule::class)) {
            self::$bootstrap->add_module(new SearchModule());
        }

        if (class_exists(CalendarModule::class)) {
            self::$bootstrap->add_module(new CalendarModule());
        }

        if (class_exists(MapModule::class)) {
            self::$bootstrap->add_module(new MapModule());
        }

        if (is_admin() || (function_exists('wp_doing_ajax') && wp_doing_ajax())) {
            self::$bootstrap->add_module(new CorePackageAjaxController(self::corePackageConfig()));
        }

        self::$bootstrap->boot();
    }

    public static function updaterConfig(): UpdaterConfig
    {
        if (self::$updater instanceof UpdaterConfig) {
            return self::$updater;
        }

        self::$updater = UpdaterConfig::from_plugin_file(
            HEXA_JPN_TOOLS_PLUGIN_FILE,
            PluginMetadata::REPO,
            [
                'plugin_slug' => PluginMetadata::SLUG,
                'proper_folder_name' => PluginMetadata::SLUG,
                'runtime_folder_name' => dirname(HEXA_JPN_TOOLS_PLUGIN_BASENAME),
                'plugin_basename' => HEXA_JPN_TOOLS_PLUGIN_BASENAME,
                'canonical_plugin_basename' => PluginMetadata::SLUG . '/' . PluginMetadata::MAIN_FILE,
                'plugin_starter_file' => PluginMetadata::MAIN_FILE,
                'github_branch' => PluginMetadata::BRANCH,
                'requires' => '6.0',
                'tested' => get_bloginfo('version'),
                'requires_php' => '8.1',
                'nonce_action' => 'hexa_jpn_tools_updater',
                'nonce_param' => 'nonce',
                'ajax_action_prefix' => 'hexa_jpn_tools_updater',
                'progress_key' => 'hexa_jpn_tools_update_progress',
            ]
        );

        return self::$updater;
    }

    public static function corePackageConfig(): CorePackageConfig
    {
        if (self::$corePackage instanceof CorePackageConfig) {
            return self::$corePackage;
        }

        self::$corePackage = CorePackageConfig::from_core_root(
            HEXA_JPN_TOOLS_PLUGIN_DIR . 'lib/hexa-wordpress-plugin-core',
            [
                'github_repo' => 'mikeyperes/hexa-wordpress-plugin-core',
                'github_branch' => PluginMetadata::BRANCH,
                'nonce_action' => 'hexa_jpn_tools_core',
                'nonce_param' => 'nonce',
                'ajax_action_prefix' => 'hexa_jpn_tools_core',
                'cache_key' => 'hexa_jpn_tools_core_package',
                'progress_key' => 'hexa_jpn_tools_core_update_progress',
            ]
        );

        return self::$corePackage;
    }

    public static function status(): array
    {
        if (!class_exists('Hexa\\PluginCore\\CoreRuntime\\CorePackageRuntime')) {
            return ['available' => false, 'healthy' => false, 'version' => null];
        }

        $runtime = 'Hexa\\PluginCore\\CoreRuntime\\CorePackageRuntime';

        return [
            'available' => true,
            'healthy'   => (bool) $runtime::healthy(),
            'version'   => (string) $runtime::selected_version(),
        ];
    }
}
