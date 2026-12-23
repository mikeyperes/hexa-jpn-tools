<?php
/** Connect the optional SMP integration to WordPress and Core. */

declare(strict_types=1);

namespace Hexa\JpnTools\VerifiedProfiles;

use Hexa\JpnTools\Rest\ProfileController;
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
        (new MemberEventLoops())->register();
        add_action('template_redirect', [MemberEvents::class, 'cachePage']);
        add_action('elementor/dynamic_tags/register', [$this, 'registerPhotoTag']);
        (new Routing())->register();
        (new MemberVisits($this))->register();
        (new ProfileController($this))->register();
        (new Hosts())->register();
        add_filter('map_meta_cap', [Entries::class, 'protect'], 99, 4);
        add_filter('wp_revisions_to_keep', [Entries::class, 'revisions'], 99, 2);
        add_action(self::HOOK, [$this, 'run'], 10, 0);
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

    /**
     * Refresh a bounded batch or one managed member without moving the discovery cursor.
     *
     * ## OPTIONS
     *
     * [--member=<username>]
     * : Refresh only this existing managed profile.
     */
    public function command(array $args, array $options): void
    {
        $username = $options['member'] ?? null;
        if ($username === '') {
            \WP_CLI::error('Supply a managed member username.');
        }
        \WP_CLI::line((string) wp_json_encode($this->run($username)));
    }

    /** Refresh or remove the one member behind a public reference. */
    public function refreshMember(string $ref): array
    {
        return $this->locked(fn (): array => ($members = $this->members()) ? $members->refresh($ref) : []);
    }

    /** Copy a member known by username only. A private or missing one answers `unknown_member`. */
    public function addMember(string $username): array
    {
        return $this->locked(fn (): array => ($members = $this->members()) ? $members->add($username) : []);
    }

    /** One city's members, or null until its API is set. */
    private function members(): ?Members
    {
        $settings = Settings::read();
        if (!$settings['api'] || !$settings['city']) {
            return null;
        }
        $api = new PublicApi($settings['api']);

        return new Members(new RsvpSource($api, $settings['city']), $api, $settings['exclude']);
    }

    /** Refresh hosts and members in turn, or one managed member. */
    public function run(?string $username = null): array
    {
        return $this->locked(function () use ($username): array {
            $result = $username === null ? ['hosts' => (new Hosts())->batch()] : [];
            $members = $this->members();
            if ($members === null) {
                return $result;
            }
            if ($username === null) {
                return $result + ['members' => $members->batch()];
            }
            $post = get_page_by_path(str_replace('.', '-dot_', $username), OBJECT, ['profile']);
            if (!$post || get_post_meta($post->ID, Entries::USERNAME, true) !== $username) {
                return ['unknown_member' => true];
            }

            return ['members' => [$members->refresh((string) get_post_meta($post->ID, Entries::SOURCE, true))]];
        });
    }

    /**
     * One worker at a time. The lock expires after an interrupted batch.
     *
     * It also keeps a profile that just went private from coming back: without it a batch that read the profile a
     * moment earlier could save it again after its removal.
     */
    private function locked(callable $work): array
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
            return $work();
        } finally {
            delete_option(self::LOCK);
        }
    }
}
