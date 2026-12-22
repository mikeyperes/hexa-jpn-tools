<?php
/** Connect the optional SMP integration to WordPress and Core. */

declare(strict_types=1);

namespace Hexa\JpnTools\VerifiedProfiles;

use Hexa\PluginCore\WpCronTasks\WpCronTask;
use SMP\VerifiedProfiles\ProfileTypes\ProfileTypes;

/** Schedule only when both SMP profile types and the city switch are available. */
final class ProfileModule
{
    public const HOOK = 'hexa_jpn_tools_sync_verified_profiles';
    private const LOCK = 'hexa_jpn_tools_profile_sync_lock';

    /** Wait for SMP to register its content types before using them. */
    public function register(): void
    {
        add_action('admin_init', [Settings::class, 'register']);
        if (Settings::read()['enabled'] && class_exists(ProfileTypes::class)) {
            add_filter('register_profile_post_type_args', [Routing::class, 'individualPages']);
        }
        add_action('init', [$this, 'boot'], 40);
        register_deactivation_hook(HEXA_JPN_TOOLS_PLUGIN_FILE, [$this, 'stop']);
    }

    /** Keep disabled installations inert, including their scheduled work. */
    public function boot(): void
    {
        if (!Settings::read()['enabled'] || !class_exists(ProfileTypes::class)
            || array_diff(['profile', 'host'], ProfileTypes::post_types())) {
            if (wp_next_scheduled(self::HOOK)) {
                $this->stop();
            }
            return;
        }
        MemberFields::register();
        MemberShortcodes::register();
        add_action('elementor/dynamic_tags/register', [$this, 'registerPhotoTag']);
        (new Routing())->register();
        (new Hosts())->register();
        add_filter('map_meta_cap', [Entries::class, 'protect'], 99, 4);
        add_filter('wp_revisions_to_keep', [Entries::class, 'revisions'], 99, 2);
        add_action(self::HOOK, [$this, 'run']);
        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('jpn profiles sync', [$this, 'command']);
        }
        WpCronTask::schedule_interval(self::HOOK, self::HOOK, 2 * MINUTE_IN_SECONDS, 'JPN public profiles', [], null, false);
    }

    /** Load the image tag only after Elementor has loaded its data tag base class. */
    public function registerPhotoTag(\Elementor\Core\DynamicTags\Manager $manager): void
    {
        $manager->register(new MemberPhotoTag());
    }

    /** Clean up the single scheduled job when the plugin stops. */
    public function stop(): void
    {
        WpCronTask::unschedule_hook(self::HOOK);
    }

    /** Report a single bounded pass for initial setup and operational checks. */
    public function command(): void
    {
        \WP_CLI::line((string) wp_json_encode($this->run()));
    }

    /** One worker at a time. The lock expires after an interrupted batch. */
    public function run(): array
    {
        if (!has_action(self::HOOK, [$this, 'run'])) {
            return ['disabled' => true];
        }
        $until = (int) get_option(self::LOCK, 0);
        if ($until && $until < time()) {
            delete_option(self::LOCK);
        }
        if (!add_option(self::LOCK, time() + 5 * MINUTE_IN_SECONDS, '', false)) {
            return ['busy' => true];
        }
        try {
            $settings = Settings::read();
            $result = ['hosts' => (new Hosts())->batch()];
            if ($settings['api'] && $settings['city']) {
                $api = new PublicApi($settings['api']);
                $source = new RsvpSource($api, $settings['city']);
                $result['members'] = (new Members($source, $api, $settings['exclude']))->batch();
            }
            return $result;
        } finally {
            delete_option(self::LOCK);
        }
    }
}
