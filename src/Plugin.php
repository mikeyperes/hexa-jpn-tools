<?php

declare(strict_types=1);

namespace Hexa\JpnTools;

use Hexa\JpnTools\Admin\Dashboard;
use Hexa\JpnTools\Admin\EventAdmin;
use Hexa\JpnTools\Admin\EventExports;
use Hexa\JpnTools\Admin\HostRole;
use Hexa\JpnTools\Admin\NotificationDashboard;
use Hexa\JpnTools\Content\ContentFields;
use Hexa\JpnTools\Content\ContentTypes;
use Hexa\JpnTools\Content\LatestVideo;
use Hexa\JpnTools\Cli\MigrationCommand;
use Hexa\JpnTools\Events\EventCalendar;
use Hexa\JpnTools\Events\EventLightbox;
use Hexa\JpnTools\Events\EventDates;
use Hexa\JpnTools\Events\EventQueries;
use Hexa\JpnTools\Events\EventRelations;
use Hexa\JpnTools\Frontend\FrontendAssets;
use Hexa\JpnTools\Frontend\PhotoDownloads;
use Hexa\JpnTools\Frontend\Privacy;
use Hexa\JpnTools\Frontend\Shortcodes;
use Hexa\JpnTools\Frontend\WhatsAppFeed;
use Hexa\JpnTools\Hosts\HostDirectory;
use Hexa\JpnTools\Hosts\HostMap;
use Hexa\JpnTools\Hosts\HostPortal;
use Hexa\JpnTools\Integration\CoreIntegration;
use Hexa\JpnTools\Migrations\Migration;
use Hexa\JpnTools\Rest\EventBindings;
use Hexa\JpnTools\Rest\EventController;
use Hexa\JpnTools\Rest\HostController;
use Hexa\JpnTools\Rest\OperationController;
use Hexa\JpnTools\Rest\SystemController;
use Hexa\JpnTools\Search\EventFilters;
use Hexa\JpnTools\Search\SiteSearch;
use Hexa\JpnTools\Sitemaps\SitemapTypes;
use Hexa\JpnTools\Submissions\SubmissionsModule;
use Hexa\JpnTools\VerifiedProfiles\ProfileModule;

/** Boots the JPN modules after WordPress selects the shared Core package. */
final class Plugin
{
    private static bool $registered = false;
    private static bool $booted = false;

    /** Register lifecycle hooks once and defer feature boot until Core resolves. */
    public static function register(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;
        register_activation_hook(HEXA_JPN_TOOLS_PLUGIN_FILE, [Migration::class, 'activate']);
        register_deactivation_hook(HEXA_JPN_TOOLS_PLUGIN_FILE, [Migration::class, 'deactivate']);
        if (did_action('plugins_loaded')) {
            self::boot();
            return;
        }
        add_action('plugins_loaded', [self::class, 'boot'], 20);
    }

    /** Compose site features and preserve the existing REST entry points. */
    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }

        self::$booted = true;
        CoreIntegration::boot();

        $dates = new EventDates();
        $queries = new EventQueries($dates);
        $relations = new EventRelations($queries);

        (new ContentTypes())->register();
        Migration::register();
        (new ContentFields())->register();
        (new HostRole())->register();
        (new EventAdmin($dates))->register();
        $exports = new EventExports($queries);
        $exports->register();
        (new Dashboard($exports))->register();
        SitemapTypes::register();
        (new SubmissionsModule())->register();
        (new HostPortal())->register();
        (new ProfileModule())->register();
        (new NotificationDashboard($queries, $dates))->register();
        $relations->register();
        $downloads = new PhotoDownloads($queries, $dates);
        $downloads->register();
        (new Shortcodes($queries, $dates, $downloads))->register();
        (new WhatsAppFeed($queries, $dates))->register();
        $hosts = new HostDirectory($dates);
        $hosts->register();
        $lightbox = new EventLightbox();
        (new HostMap($hosts, $dates, $lightbox))->register();
        (new EventCalendar($lightbox))->register();
        $siteSearch = new SiteSearch();
        $siteSearch->register();
        (new EventFilters($relations, $siteSearch))->register();
        (new LatestVideo())->register();
        (new FrontendAssets())->register();
        (new Privacy())->register();

        $bindings = new EventBindings();
        (new EventController($bindings, $dates, $relations))->register();
        (new SystemController($bindings, $dates))->register();
        (new OperationController($bindings))->register();
        (new HostController())->register();
        MigrationCommand::register();

        do_action('hexa_jpn_tools_booted');
    }
}
