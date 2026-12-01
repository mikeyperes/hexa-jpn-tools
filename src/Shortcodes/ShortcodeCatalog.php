<?php
/** Pairs each registered shortcode callback with its searchable Core catalog entry. */

declare(strict_types=1);

namespace Hexa\JpnTools\Shortcodes;

use Hexa\PluginCore\ShortcodeRegistry\ShortcodeDefinition;
use Hexa\PluginCore\ShortcodeRegistry\ShortcodeRegistry;

final class ShortcodeCatalog
{
    private static ?ShortcodeRegistry $registry = null;

    /** Use one catalog for all JPN modules and the administrator's Shortcodes tab. */
    public static function registry(): ShortcodeRegistry
    {
        return self::$registry ??= new ShortcodeRegistry();
    }

    /**
     * Summary: provide the Core display renderer's supported array entries.
     * Issue: the renderer reads source from each entry, while its object normalization omits it.
     * Solution: project the registry once with complete metadata for the admin tab.
     * Test: tests/wp-phase2.php.
     */
    public static function displayRows(): array
    {
        return array_map(static fn (ShortcodeDefinition $definition): array => [
            'id' => $definition->id,
            'label' => $definition->label,
            'shortcode' => $definition->shortcode(),
            'description' => $definition->description,
            'test_method' => $definition->test_method,
            'source' => 'Hexa JPN Tools',
            'evaluate' => false,
        ], self::registry()->all());
    }

    /** Register the original WordPress callback and its Core documentation together. */
    public static function add(string $tag, callable $render, string $label, string $description, string $attributes = ''): void
    {
        add_shortcode($tag, $render);
        self::registry()->add(new ShortcodeDefinition(
            $tag,
            $label,
            '[' . $tag . ($attributes === '' ? '' : ' ' . $attributes) . ']',
            $description,
            'Render in the documented event, host, or page context.',
        ));
    }

    /** Document a JPN profile rendered by a shared Core shortcode. */
    public static function profile(string $id, string $tag, string $profile, string $label, string $description): void
    {
        self::registry()->add(new ShortcodeDefinition(
            $id,
            $label,
            '[' . $tag . ' id="' . $profile . '"]',
            $description,
            'Render the corresponding page and exercise its controls.',
        ));
    }
}
