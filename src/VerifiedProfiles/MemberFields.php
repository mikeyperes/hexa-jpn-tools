<?php
/** Define the public member fields added to the existing SMP snapshot. */

declare(strict_types=1);

namespace Hexa\JpnTools\VerifiedProfiles;

use Hexa\PluginCore\Fields\FieldGroups;

/** Keep imported fields addressable by Core without adding editor controls. */
final class MemberFields
{
    public const ROLE = 'field_jpn_profile_role';
    public const BIO = 'field_jpn_profile_bio';
    public const EVENTS = ['upcoming' => 'field_jpn_profile_upcoming', 'past' => 'field_jpn_profile_past'];
    public const ANSWERS = 'field_jpn_profile_answers';
    public const LINKS = ['instagram', 'website', 'facebook', 'linkedin', 'x'];

    /** Register by key with no editor location, since the app owns these values. */
    public static function register(): void
    {
        FieldGroups::add([
            'key' => 'group_jpn_profile',
            'title' => 'Public member profile',
            'location' => [],
            'fields' => [
                ['key' => self::ROLE, 'name' => 'jpn_member_role', 'type' => 'textarea', 'label' => 'Role'],
                ['key' => self::BIO, 'name' => 'jpn_member_bio', 'type' => 'textarea', 'label' => 'Bio'],
                self::events('upcoming'),
                self::events('past'),
                [
                    'key' => self::ANSWERS, 'name' => 'jpn_member_answers', 'type' => 'repeater',
                    'label' => 'Public answers',
                    'sub_fields' => [
                        ['key' => 'field_jpn_profile_answer_key', 'name' => 'answer_key', 'type' => 'text', 'label' => 'Question key'],
                        ['key' => 'field_jpn_profile_question', 'name' => 'question', 'type' => 'text', 'label' => 'Question'],
                        ['key' => 'field_jpn_profile_answer', 'name' => 'answer', 'type' => 'textarea', 'label' => 'Answer'],
                    ],
                ],
            ],
        ]);
    }

    /** Give each event list distinct Core keys while keeping its row names identical. */
    private static function events(string $period): array
    {
        $key = self::EVENTS[$period];
        $fields = [];
        foreach (['event_id', 'title', 'starts_at', 'venue', 'host', 'status'] as $name) {
            $fields[] = ['key' => $key . '_' . $name, 'name' => $name, 'type' => 'text',
                'label' => ucfirst(str_replace('_', ' ', $name))];
        }
        return ['key' => $key, 'name' => 'jpn_member_' . $period, 'type' => 'repeater',
            'label' => ucfirst($period) . ' events', 'sub_fields' => $fields];
    }
}
