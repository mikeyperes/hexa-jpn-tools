<?php
/** Registers the event and service sitemap recommendations with Core. */

declare(strict_types=1);

namespace Hexa\JpnTools\Sitemaps;

use Hexa\JpnTools\PluginMetadata;
use Hexa\PluginCore\Sitemaps\SitemapProviders;

final class SitemapTypes
{
    public const SLUG = PluginMetadata::SLUG;

    /** Record the recommended state without applying it to Rank Math. */
    public static function definitions(): array
    {
        return [
            ['id' => 'post_type_event', 'recommended' => true, 'why' => 'Published events have individual public pages.'],
            ['id' => 'post_type_service', 'recommended' => true, 'why' => 'Published services have individual public pages.'],
            ['id' => 'taxonomy_area', 'recommended' => false, 'why' => 'Visitors find local events through the main event filters.'],
        ];
    }

    /** Connect the plugin's definitions and administrator tab to the shared registry. */
    public static function register(): void
    {
        SitemapProviders::register(self::SLUG, PluginMetadata::NAME, PluginMetadata::adminUrl('sitemaps'), self::definitions());
    }
}
