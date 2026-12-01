<?php
/** Verifies the JPN Tools refactor against actual WordPress registration and rendering. */

declare(strict_types=1);

use Hexa\JpnTools\Admin\Dashboard;
use Hexa\JpnTools\Admin\EventExports;
use Hexa\JpnTools\Events\EventDates;
use Hexa\JpnTools\Events\EventQueries;
use Hexa\JpnTools\Frontend\FrontendAssets;
use Hexa\JpnTools\Pages\PageTypes;
use Hexa\JpnTools\PluginMetadata;
use Hexa\JpnTools\Shortcodes\ShortcodeCatalog;
use Hexa\JpnTools\Sitemaps\SitemapTypes;
use Hexa\PluginCore\Fields\FieldGroups;
use Hexa\PluginCore\Sitemaps\SitemapProviders;

if (!defined('WP_CLI') || !WP_CLI) {
    exit;
}

$checks = 0;
$expect = static function (bool $result, string $description) use (&$checks): void {
    if (!$result) {
        WP_CLI::error($description);
    }
    ++$checks;
};

$header = get_file_data(dirname(__DIR__) . '/hexa-jpn-tools.php', ['Version' => 'Version'], 'plugin');
$expect($header['Version'] === PluginMetadata::VERSION, 'Plugin metadata disagrees with the packaged header.');
$expect(get_post_type_object('event')->rewrite['slug'] === 'event', 'Event permalink moved.');
$expect(get_post_type_object('service')->rewrite['slug'] === 'service', 'Service permalink moved.');
$expect(get_taxonomy('area')->object_type === ['event'], 'Area taxonomy registration changed.');
$expect(is_array(FieldGroups::get_group('group_6768f6933c3ea')), 'Missing original event field group.');
$expect(is_array(FieldGroups::get_group('group_jpn_host_meta')), 'Missing original host field group.');
$expect(PageTypes::manager()->owns('submit_event') && PageTypes::definitions()['submit_event']['enabled_by_default'] === false, 'Submit page default is enabled before approval.');
$expect(!PageTypes::manager()->owns('event'), 'A repeated event layout entered the ordinary page catalog.');
$expect(SitemapProviders::has(SitemapTypes::SLUG), 'The sitemap registry lost the JPN provider.');
$expect(ShortcodeCatalog::registry()->get('jpn_event_flyer') !== null && shortcode_exists('jpn_event_flyer'), 'The shortcode entry and WordPress handler are both required.');

$styles = new FrontendAssets();
$expect('<p>Text</p>' === $styles->load('<p>Text</p>', 'unrelated_shortcode', []), 'Unrelated output was changed.');
$expect(!wp_style_is('hexa-jpn-frontend', 'enqueued'), 'An unrelated shortcode queued JPN styles.');
$styles->load('<div class="jpn-facts"></div>', 'jpn_event_facts', ['style' => 'none']);
$expect(!wp_style_is('hexa-jpn-frontend', 'enqueued'), 'The unstyled variation queued the stylesheet.');
$styles->load('<div class="jpn-facts"></div>', 'jpn_event_facts', []);
$expect(wp_style_is('hexa-jpn-frontend', 'enqueued'), 'The visible feature did not queue its stylesheet.');
wp_dequeue_style('hexa-jpn-frontend');
$styles->load('<div class="jpn-claim-directory"></div>', 'hexa_search', ['id' => 'jpn_hosts_claim']);
$expect(!wp_script_is('hexa-jpn-recently-added', 'enqueued'), 'The claim directory loaded an unused badge script.');
$styles->load('<div class="jpn-calendar"></div>', 'hexa_calendar', ['id' => 'jpn_events']);
$expect(wp_script_is('hexa-jpn-recently-added', 'enqueued'), 'The calendar cannot load new badges after a month changes.');
$expect(has_action('wp_ajax_hexa_jpn_export_events') !== false && has_action('wp_ajax_export_todays_events') === false, 'The canonical export and legacy cleanup did not register as expected.');


require_once ABSPATH . 'wp-admin/includes/admin.php';
$admin = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
$expect(isset($admin[0]), 'No administrator is available for the render-only check.');
wp_set_current_user((int) $admin[0]);
$dashboard = new Dashboard(new EventExports(new EventQueries(new EventDates())));
$_GET = ['page' => PluginMetadata::ADMIN_PAGE, 'tab' => 'notifications'];
ob_start();
$dashboard->render();
$notifications = (string) ob_get_clean();

foreach (['notifications', 'latest-video', 'sitemaps', 'shortcodes', 'update-center', 'hexa-core'] as $tab) {
    $expect(str_contains($notifications, 'data-hpc-host-tab="' . $tab . '"'), 'Missing admin tab ' . $tab);
}
$expect(str_contains($notifications, 'Export photos') && str_contains($notifications, 'hexa_fields_form'), 'Notifications lost the export or fields.');
$_GET['tab'] = 'shortcodes';
ob_start();
$dashboard->render();
$shortcodes = (string) ob_get_clean();
$expect(str_contains($shortcodes, 'jpn_event_flyer'), 'The Shortcodes tab did not load its catalog.');
$expect(!str_contains($shortcodes, 'Export photos') && !str_contains($shortcodes, 'hexa_fields_form'), 'Inactive tab controls rendered in the Shortcodes tab.');
WP_CLI::success('JPN Tools refactor passed ' . $checks . ' WordPress assertions.');
