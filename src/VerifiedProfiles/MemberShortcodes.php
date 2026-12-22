<?php
/** Expose the current member's public fields to Elementor without presentation markup. */

declare(strict_types=1);

namespace Hexa\JpnTools\VerifiedProfiles;

use Hexa\JpnTools\Shortcodes\ShortcodeCatalog;
use Hexa\PluginCore\Fields\Field;
use Hexa\PluginCore\ShortcodeRegistry\ElementorShortcodeVisibility;

/** Resolve only named public fields of a published, managed member. */
final class MemberShortcodes
{
    /** Share registration, documentation and empty widget handling with Core. */
    public static function register(): void
    {
        ShortcodeCatalog::add('jpn_member_field', [self::class, 'field'], 'Member field',
            'Public text or a URL on the current member. Use format="link" for a plain link.', 'key="role"');
        ShortcodeCatalog::add('jpn_member_answer', [self::class, 'answer'], 'Member answer',
            'Select a public answer by key. Use part="question" for its label.', 'key="shomer_shabbat"');
        ShortcodeCatalog::add('jpn_member_answers', [self::class, 'answers'], 'Member answers',
            'All public questions and answers in app order.');
        ShortcodeCatalog::add('jpn_member_events', [self::class, 'events'], 'Member events',
            'Published local events. Use period="past" for past going answers.', 'period="upcoming"');
        ElementorShortcodeVisibility::omit_empty_widgets_for([
            'jpn_member_field', 'jpn_member_answer', 'jpn_member_answers', 'jpn_member_events',
        ]);
    }

    /** Refuse other post types, private entries and user-supplied post selectors. */
    private static function current(): int
    {
        $post = get_post();
        return $post && $post->post_type === 'profile' && $post->post_status === 'publish'
            && !post_password_required($post) && get_post_meta($post->ID, Entries::SOURCE, true)
            ? $post->ID : 0;
    }

    /** Share the current member's allowed, unescaped URLs with Elementor. */
    public static function url(string $key): string
    {
        $id = self::current();
        if (!$id) {
            return '';
        }
        if ($key === 'photo') {
            $photo = get_post_meta($id, 'photo_gallery', true)[0]['url'] ?? '';
            $base = Settings::read()['api'];
            return $base && is_string($photo) ? (new PublicApi($base))->photo($photo) : '';
        }
        return in_array($key, MemberFields::LINKS, true)
            ? esc_url_raw((string) get_post_meta($id, 'url_' . $key, true), ['https']) : '';
    }

    /** Use the public allowlist instead of treating shortcode input as a meta key. */
    public static function field(array|string $attributes = []): string
    {
        $args = shortcode_atts(['key' => '', 'format' => 'text'], $attributes, 'jpn_member_field');
        $key = $args['key'];
        if ($key === 'website_label') {
            return esc_html(rtrim(preg_replace('~^https?://~i', '', self::url('website')), '/'));
        }
        if ($key === 'photo' || in_array($key, MemberFields::LINKS, true)) {
            $url = self::url($key);
            $href = esc_url((string) $url, ['https']);
            if ($href === '') {
                return '';
            }
            $text = esc_html($url);
            return $args['format'] === 'link' ? '<a href="' . $href . '">' . $text . '</a>' : $text;
        }
        $id = self::current();
        if (!$id) {
            return '';
        }
        return esc_html((string) match ($key) {
            'name' => get_post_field('post_title', $id, 'raw'),
            'username' => get_post_meta($id, Entries::USERNAME, true),
            'role', 'title' => Field::get(MemberFields::ROLE, $id),
            'bio' => Field::get(MemberFields::BIO, $id),
            'member_since' => get_post_meta($id, '_jpn_member_since', true),
            'verified' => get_post_meta($id, '_jpn_member_verified', true),
            default => '',
        });
    }

    /** Return plain semantic lists, or one public value for a separate Elementor widget. */
    public static function events(array|string $attributes = []): string
    {
        $args = shortcode_atts(['period' => 'upcoming', 'part' => '', 'index' => '1'], $attributes, 'jpn_member_events');
        $id = self::current();
        $period = $args['period'];
        if (!$id || !isset(MemberFields::EVENTS[$period])) {
            return '';
        }
        $rows = MemberEvents::rows($id, $period);
        if (!$rows) {
            return '';
        }
        if ($args['part'] === 'count') {
            return (string) count($rows);
        }
        if ($args['part'] !== '') {
            $row = $rows[(int) $args['index'] - 1] ?? [];
            if (!$row) {
                return '';
            }
            return match ($args['part']) {
                'title', 'date', 'venue', 'host', 'status' => esc_html($row[$args['part']]),
                'url' => esc_url($row['url']),
                'image' => esc_url((string) wp_get_attachment_image_url($row['image'], 'medium')),
                default => '',
            };
        }
        $html = '<ul class="jpn-member-events jpn-member-events--' . esc_attr($period) . '">';
        foreach ($rows as $row) {
            $html .= self::eventItem($row);
        }
        return $html . '</ul>';
    }

    /** Use the site's medium featured image and omit absent details without placeholders. */
    private static function eventItem(array $row): string
    {
        $html = '<li class="jpn-member-event"><a class="jpn-member-event__link" href="' . esc_url($row['url']) . '">';
        if ($row['image']) {
            $html .= wp_get_attachment_image($row['image'], 'medium', false,
                ['class' => 'jpn-member-event__image', 'alt' => $row['title']]);
        }
        $html .= '<span class="jpn-member-event__title">' . esc_html($row['title']) . '</span></a>';
        $html .= '<time class="jpn-member-event__date" datetime="' . esc_attr($row['starts_at']) . '">'
            . esc_html($row['date']) . '</time>';
        foreach (['venue', 'host', 'status'] as $part) {
            if ($row[$part] !== '') {
                $html .= '<span class="jpn-member-event__' . $part . '">' . esc_html($row[$part]) . '</span>';
            }
        }
        return $html . '</li>';
    }

    /** Core reconstructs the ordered rows from their individual stored subfields. */
    private static function rows(): array
    {
        $id = self::current();
        return $id ? (Field::get(MemberFields::ANSWERS, $id) ?: []) : [];
    }

    /** Pick a question or its answer by stable public key, independent of row order. */
    public static function answer(array|string $attributes = []): string
    {
        $args = shortcode_atts(['key' => '', 'part' => 'answer'], $attributes, 'jpn_member_answer');
        if ($args['key'] === '' || !in_array($args['part'], ['question', 'answer'], true)) {
            return '';
        }
        foreach (self::rows() as $row) {
            if ($row['answer_key'] === $args['key']) {
                return esc_html($row[$args['part']]);
            }
        }
        return '';
    }

    /** Repeat as plain text, leaving all layout decisions to the template. */
    public static function answers(): string
    {
        $lines = [];
        foreach (self::rows() as $row) {
            $lines[] = $row['question'] . ': ' . $row['answer'];
        }
        return esc_html(implode("\n", $lines));
    }
}
