<?php
/** Open a public member's page the first time somebody asks for it. */

declare(strict_types=1);

namespace Hexa\JpnTools\VerifiedProfiles;

/** Every public member has an address, also one who never answered an event. */
final class MemberVisits
{
    /** What the app accepts as a username. */
    private const USERNAME = '/\A(?=.*[a-z])[a-z0-9][a-z0-9._]{2,29}\z/D';

    /** The module holds the one lock and the settings every member write goes through. */
    public function __construct(private ProfileModule $module)
    {
    }

    /** Ask before the dotted name is turned into a WordPress slug. */
    public function register(): void
    {
        add_filter('request', [$this, 'open'], 5);
        add_action('template_redirect', [$this, 'keepMissingFresh'], 0);
    }

    /**
     * Copy a public member who has no page yet, then let WordPress show it as usual.
     *
     * Only an unknown username costs a call to the app. The answer "nobody" is remembered for a minute, and the
     * API's own pause after too many calls stops all of them.
     */
    public function open(array $vars): array
    {
        $username = $vars['profile'] ?? '';
        if (is_admin() || !is_string($username) || !preg_match(self::USERNAME, $username)
            || get_page_by_path(str_replace('.', '-dot_', $username), OBJECT, 'profile')) {
            return $vars;
        }
        $memory = 'hexa_jpn_tools_no_member_' . md5($username);
        if (!get_transient($memory) && $this->module->addMember($username) === ['unknown_member' => true]) {
            set_transient($memory, 1, MINUTE_IN_SECONDS);
        }
        return $vars;
    }

    /** Never let the page cache keep "not found" for an address that may open a moment later. */
    public function keepMissingFresh(): void
    {
        if (is_404() && get_query_var('profile')) {
            do_action('litespeed_control_set_nocache', 'member page may open later');
        }
    }
}
