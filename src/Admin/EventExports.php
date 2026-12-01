<?php

declare(strict_types=1);

namespace Hexa\JpnTools\Admin;

use Hexa\JpnTools\Events\EventQueries;
use Hexa\JpnTools\PluginMetadata;
use Hexa\PluginCore\WpAdminAjax\AjaxGuard;
use Hexa\PluginCore\WpAdminAjax\AjaxRequest;
use Hexa\PluginCore\WpAdminComponents\CoreUi;
use RuntimeException;
use Throwable;
use ZipArchive;

final class EventExports
{
    private const ACTION = 'hexa_jpn_export_events';
    private const NONCE_ACTION = 'hexa_jpn_export_nonce';

    public function __construct(private EventQueries $queries)
    {
    }

    public function register(): void
    {
        add_action('wp_ajax_' . self::ACTION, [$this, 'stream']);
        add_action('wp_ajax_export_todays_events', fn () => $this->legacyResponse('today'));
        add_action('wp_ajax_export_tomorrows_events', fn () => $this->legacyResponse('tomorrow'));
        add_action('wp_ajax_export_weeks_events', fn () => $this->legacyResponse('week'));
    }

    /** Render export links only on the Notifications tab. */
    public function render(): void
    {
        $html = '';
        foreach (['today' => __('Today', PluginMetadata::SLUG), 'tomorrow' => __('Tomorrow', PluginMetadata::SLUG), 'week' => __('Next 7 days', PluginMetadata::SLUG)] as $period => $label) {
            $count = count($this->queries->forPeriod($period));
            $html .= '<p>' . esc_html($label . ' (' . $count . ')') . ' <a class="button" href="'
                . esc_url($this->url($period)) . '">' . esc_html__('Export photos', PluginMetadata::SLUG) . '</a></p>';
        }
        echo CoreUi::card(['title' => __('Events', PluginMetadata::SLUG), 'body_html' => $html]);
    }

    public function stream(): void
    {
        $this->authorize();
        $period = (new AjaxRequest())->key('period', '', 'get');
        if (!in_array($period, ['today', 'tomorrow', 'week'], true)) {
            wp_die(esc_html__('Invalid export period.', 'hexa-jpn-tools'), '', ['response' => 400]);
        }

        $zipPath = null;
        try {
            $zipPath = $this->createZip($this->queries->forPeriod($period));
            nocache_headers();
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="jpn-events-' . $period . '-' . gmdate('Ymd-His') . '.zip"');
            header('Content-Length: ' . (string) filesize($zipPath));
            readfile($zipPath);
        } catch (Throwable $exception) {
            wp_die(esc_html($exception->getMessage()), '', ['response' => 500]);
        } finally {
            if (is_string($zipPath) && is_file($zipPath)) {
                unlink($zipPath);
            }
        }
        exit;
    }

    public function legacyResponse(string $period): void
    {
        $this->authorize();
        wp_send_json_success(['zip_url' => $this->url($period)]);
    }

    /** Generate the same nonce-bound download URL for both admin entry points. */
    private function url(string $period): string
    {
        return add_query_arg([
            'action' => self::ACTION,
            'period' => $period,
            'nonce' => wp_create_nonce(self::NONCE_ACTION),
        ], admin_url('admin-ajax.php'));
    }

    /** Use the Core guard while keeping the historical WordPress nonce fields. */
    private function authorize(): void
    {
        AjaxGuard::require_access(
            PluginMetadata::CAPABILITY,
            self::NONCE_ACTION,
            'nonce',
            [__('You do not have permission to export events.', PluginMetadata::SLUG), 403],
        );
    }

    private function createZip(array $events): string
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException(__('ZIP support is unavailable.', 'hexa-jpn-tools'));
        }

        $temporary = wp_tempnam('hexa-jpn-events.zip');
        if (!$temporary) {
            throw new RuntimeException(__('Could not create the temporary export.', 'hexa-jpn-tools'));
        }

        $zip = new ZipArchive();
        if ($zip->open($temporary, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            unlink($temporary);
            throw new RuntimeException(__('Could not open the temporary export.', 'hexa-jpn-tools'));
        }

        foreach (array_slice($events, 0, EventQueries::MAX_EVENTS) as $event) {
            $attachmentId = (int) get_post_thumbnail_id($event->ID);
            $path = $attachmentId > 0 ? get_attached_file($attachmentId) : false;
            if (!is_string($path) || !is_file($path) || !is_readable($path)) {
                continue;
            }
            $zip->addFile($path, $event->ID . '-' . sanitize_file_name(basename($path)));
        }
        if (!$zip->close()) {
            unlink($temporary);
            throw new RuntimeException(__('Could not finalize the temporary export.', 'hexa-jpn-tools'));
        }

        return $temporary;
    }
}
