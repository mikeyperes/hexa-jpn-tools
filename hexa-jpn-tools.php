<?php
/**
 * Plugin Name: Hexa JPN Tools
 * Plugin URI: https://github.com/mikeyperes/hexa-jpn-tools
 * Description: JPN event management, host tools, and the authenticated Code.Hexa integration contract.
 * Version: 1.17.16
 * Requires at least: 6.0
 * Requires PHP: 8.1
 * Author: Michael Peres
 * Author URI: https://michaelperes.com
 * License: GPL-2.0-or-later
 * Text Domain: hexa-jpn-tools
 * GitHub Plugin URI: https://github.com/mikeyperes/hexa-jpn-tools
 * GitHub Branch: main
 */

declare(strict_types=1);

if (!defined('ABSPATH') || defined('HEXA_JPN_TOOLS_PLUGIN_FILE')) {
    return;
}

require_once __DIR__ . '/src/Autoloader.php';
\Hexa\JpnTools\Autoloader::register(__DIR__ . '/src');
\Hexa\JpnTools\PluginMetadata::register(__FILE__);

$hexaJpnCoreRoot = __DIR__ . '/lib/hexa-wordpress-plugin-core';
require_once $hexaJpnCoreRoot . '/bootstrap.php';
hexa_plugin_core_register_package(\Hexa\JpnTools\PluginMetadata::SLUG, $hexaJpnCoreRoot);

\Hexa\JpnTools\Plugin::register();
