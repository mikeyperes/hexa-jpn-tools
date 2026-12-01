<?php
/** Defines the plugin's canonical identity and compatibility constants. */

declare(strict_types=1);

namespace Hexa\JpnTools;

final class PluginMetadata
{
    public const NAME = 'Hexa JPN Tools';
    public const SLUG = 'hexa-jpn-tools';
    public const PREFIX = 'hexa_jpn_tools';
    public const VERSION = '1.22.3';
    public const MAIN_FILE = 'hexa-jpn-tools.php';
    public const REPO = 'mikeyperes/hexa-jpn-tools';
    public const BRANCH = 'main';
    public const CAPABILITY = 'manage_options';
    public const ADMIN_PAGE = 'jpn-tools';

    /** Keep the historical constants available to plugin integrations. */
    public static function register(string $file): void
    {
        define('HEXA_JPN_TOOLS_VERSION', self::VERSION);
        define('HEXA_JPN_TOOLS_PLUGIN_FILE', $file);
        define('HEXA_JPN_TOOLS_PLUGIN_DIR', plugin_dir_path($file));
        define('HEXA_JPN_TOOLS_PLUGIN_URL', plugin_dir_url($file));
        define('HEXA_JPN_TOOLS_PLUGIN_BASENAME', plugin_basename($file));
    }

    /** Return the canonical dashboard URL, optionally with a section selected. */
    public static function adminUrl(string $tab = ''): string
    {
        $url = admin_url('options-general.php?page=' . self::ADMIN_PAGE);
        return $tab === '' ? $url : add_query_arg('tab', $tab, $url);
    }
}
