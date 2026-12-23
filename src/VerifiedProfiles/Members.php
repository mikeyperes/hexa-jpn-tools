<?php
/** Refresh public profiles and attendance together, independent of RSVP discovery. */

declare(strict_types=1);

namespace Hexa\JpnTools\VerifiedProfiles;

/** Only a verified response from the public profile call can change a member post. */
final class Members
{
    private const OFFSET = 'hexa_jpn_tools_member_offset';
    private const PENDING = 'hexa_jpn_tools_member_pending';
    private const BATCH = 8;

    /** Isolate the discovery implementation so a scoped directory can replace RSVP later. */
    public function __construct(private MemberSource $source, private PublicApi $api, private array $exclude)
    {
    }

    /** Reserve work for known profiles even when there are many new attendees. */
    public function batch(): array
    {
        $offset = (int) get_option(self::OFFSET, 0);
        $ids = get_posts(['post_type' => 'profile', 'post_status' => ['publish', 'draft'], 'fields' => 'ids',
            'meta_key' => Entries::SOURCE, 'orderby' => 'ID', 'order' => 'ASC', 'offset' => $offset,
            'numberposts' => self::BATCH]);
        $known = [];
        foreach ($ids as $id) {
            $known[] = (string) get_post_meta($id, Entries::SOURCE, true);
        }
        $pending = (array) get_option(self::PENDING, []);
        if (count($pending) < self::BATCH) {
            $pending = array_unique(array_merge($pending, $this->source->discover()));
        }
        $refs = array_unique(array_merge($known, array_splice($pending, 0, self::BATCH)));
        $results = [];
        $retry = [];
        foreach ($refs as $ref) {
            $result = $this->refresh($ref);
            $results[] = $result;
            // Summary: retain newly discovered references when the public API is busy.
            // Issue: dropping a failed first lookup could lose a member who withdraws an RSVP.
            // Solution: retry only new references. Existing posts already have their own refresh cycle.
            if (in_array($result[0], ['unavailable', 'failed', 'busy'], true) && !in_array($ref, $known, true)) {
                $retry[] = $ref;
            }
        }
        update_option(self::PENDING, array_merge(array_values(array_diff($pending, $refs)), $retry), false);
        update_option(self::OFFSET, count($ids) < self::BATCH ? 0 : $offset + count($ids), false);
        return $results;
    }

    /** Find a public member by username, then copy them like any other. */
    public function add(string $username): array
    {
        $profile = $this->api->get('/m/user-profile/usernames/' . rawurlencode($username));
        if ($profile === []) {
            return ['unknown_member' => true];
        }
        return is_string($profile['ref'] ?? null) ? $this->refresh($profile['ref']) : ['unavailable'];
    }

    /** Replace omitted values, including newly hidden answers, on every valid snapshot. */
    public function refresh(string $ref): array
    {
        if ($ref === '') {
            return ['invalid reference'];
        }
        $profile = $this->api->get('/m/user-profile/people/' . rawurlencode($ref));
        if ($profile === []) {
            Entries::remove(Entries::find('profile', $ref));
            return ['removed'];
        }
        if (!$this->valid($profile, $ref)) {
            return ['unavailable'];
        }
        $username = $profile['username'];
        if (in_array($username, $this->exclude, true)) {
            $id = Entries::find('profile', $ref);
            if ($id && get_post_status($id) === 'publish') {
                wp_update_post(['ID' => $id, 'post_status' => 'draft']);
                do_action('litespeed_purge_post', $id);
            }
            return ['excluded', $username];
        }
        $biography = [];
        $bio = '';
        $role = '';
        $answers = [];
        foreach ($profile['answers'] ?? [] as $answer) {
            $label = sanitize_text_field($answer['label']);
            $value = sanitize_textarea_field($answer['value'] === true ? 'Yes' : (string) $answer['value']);
            $key = sanitize_key($answer['key']);
            if ($key === '' || $value === '' || preg_match('/email|phone|whatsapp|(?:^|_)id(?:_|$)|internal/i', $key)
                || self::contact($answer['key']) || self::contact($label) || self::contact($value)) {
                continue;
            }
            // Summary: keep the public title, bio and question list separate.
            // Issue: the old mapping put long bios on the role line and repeated the new title in answers.
            // Solution: route each reserved key once, preserving SMP's combined biography in app order.
            // Test: tests/wp-member-fields.php checks both standalone fields and the answer list.
            if ($key === 'title') {
                $role = $value;
                $biography[] = $role;
            } elseif ($key === 'bio') {
                $bio = $value;
                $biography[] = $bio;
            } else {
                $answers[] = ['answer_key' => $key, 'question' => $label, 'answer' => $value];
                $biography[] = $label . ': ' . $value;
            }
        }
        $photo = $this->api->photo($profile['photo'] ?? '');
        $fields = [
            'profile_type' => 'person', 'biography' => implode("\n\n", $biography),
            MemberFields::ROLE => $role,
            MemberFields::BIO => $bio,
            MemberFields::ANSWERS => $answers,
            'photo_gallery' => $photo ? [['url' => $photo]] : [],
            '_jpn_member_since' => sanitize_text_field($profile['member_since']),
            '_jpn_member_verified' => !empty($profile['verified']) ? '1' : '',
        ];
        $fields += MemberEvents::snapshot($this->api->get('/m/jpn-rsvp/people/' . rawurlencode($ref)));
        foreach (MemberFields::LINKS as $key) {
            $fields['url_' . $key] = $this->url($profile['links'][$key] ?? '');
        }
        $name = sanitize_text_field($profile['name'] ?? '');
        $name = $name === '' || self::contact($name) ? $username : $name;
        return [Entries::save('profile', $ref, $username, $name, 0, $fields), $username];
    }

    /** Ignore incomplete or malformed replies instead of erasing a good copy. */
    private function valid(?array $data, string $ref): bool
    {
        if (($data['ref'] ?? '') !== $ref || !is_string($data['username'] ?? null)
            || !preg_match('/\A(?=.*[a-z])[a-z0-9][a-z0-9._]{2,29}\z/D', $data['username'])
            || !is_string($data['member_since'] ?? null) || !is_array($data['links'] ?? null)
            || !is_string($data['name'] ?? '') || !is_string($data['photo'] ?? '')
            || !is_array($data['answers'] ?? []) || !array_is_list($data['answers'] ?? [])) {
            return false;
        }
        foreach (['answers', 'name', 'photo'] as $key) {
            if (array_key_exists($key, $data) && $data[$key] === null) {
                return false;
            }
        }
        if (!empty($data['photo']) && !$this->api->photo($data['photo'])) {
            return false;
        }
        foreach ($data['links'] as $value) {
            if (!is_string($value)) {
                return false;
            }
        }
        foreach ($data['answers'] ?? [] as $answer) {
            if (!is_string($answer['key'] ?? null) || !is_string($answer['label'] ?? null)
                || (!is_string($answer['value'] ?? null) && ($answer['value'] ?? null) !== true)) {
                return false;
            }
        }
        return true;
    }

    /** Drop contact details even if pasted into free text by a member. */
    private static function contact(string $text): bool
    {
        return (bool) preg_match('/[^\s@]+@[^\s@]+\.[^\s@]+|(?<!\w)(?:\+?\d[\s().-]*){7,15}(?!\w)/u', $text);
    }

    /** Only public web links are stored. Never keep a credential-bearing URL. */
    private function url(string $value): string
    {
        $parts = wp_parse_url($value);
        if (($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user'])
            || preg_match('~(^|\.)(wa\.me|whatsapp\.com)$~i', $parts['host']) || self::contact(rawurldecode($value))) {
            return '';
        }
        return esc_url_raw($value, ['https']);
    }
}
