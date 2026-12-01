<?php
/** Declares existing JPN profile fields for the WordPress host role. */

declare(strict_types=1);

namespace Hexa\JpnTools\ContentTypes\Host;

use Hexa\PluginCore\Fields\Hooks;

final class HostFields
{
    /** Register the role-specific group through Core Fields. */
    public function register(): void
    {
        Hooks::on('init', [$this, 'registerFields'], 5);
    }

    /** Keep profile data and moderation fields reachable under their legacy keys. */
    public function registerFields(): void
    {
        \Hexa\PluginCore\Fields\FieldGroups::add([
            'key' => 'group_jpn_host_meta',
            'title' => 'Host - JPN Meta',
            'fields' => [
                ['key' => 'field_jpn_host_code', 'label' => 'JPN Host Code', 'name' => 'jpn_host_code', 'type' => 'text', 'instructions' => 'Managed by Code.Hexa.', 'readonly' => 1, 'wrapper' => ['width' => '50']],
                ['key' => 'field_jpn_auto_approve', 'label' => 'Auto Approve Submissions', 'name' => 'jpn_auto_approve', 'type' => 'true_false', 'default_value' => 1, 'ui' => 1, 'wrapper' => ['width' => '50']],
                ['key' => 'field_jpn_host_website', 'label' => 'Website', 'name' => 'website', 'type' => 'url'],
                ['key' => 'field_jpn_host_phone', 'label' => 'Phone', 'name' => 'phone', 'type' => 'text', 'wrapper' => ['width' => '50']],
                ['key' => 'field_jpn_host_preferred_contact', 'label' => 'Preferred Contact Method', 'name' => 'preferred_contact', 'type' => 'select', 'choices' => \Hexa\JpnTools\Hosts\HostContact::CHOICES, 'allow_null' => 1, 'return_format' => 'value', 'instructions' => 'Shown as the host\'s contact button on event pages and in the host directory. Uses the matching field (Website, Email, Phone, WhatsApp, Instagram or Facebook).', 'wrapper' => ['width' => '50']],
            ],
            'location' => [[['param' => 'user_role', 'operator' => '==', 'value' => 'host']]],
            'menu_order' => 5,
            'position' => 'normal',
            'style' => 'default',
            'label_placement' => 'top',
            'active' => true,
            'show_in_rest' => 0,
        ]);
    }
}
