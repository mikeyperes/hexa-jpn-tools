<?php
/** Store public RSVPs with their member and resolve local events when displayed. */

declare(strict_types=1);

namespace Hexa\JpnTools\VerifiedProfiles;

use Hexa\JpnTools\Events\EventDates;
use Hexa\PluginCore\Fields\Field;

/** Keep time-sensitive attendance separate from the app's event discovery window. */
final class MemberEvents
{
    /** Omit both field keys on failure so Entries leaves the last good rows intact. */
    public static function snapshot(?array $data): array
    {
        $lists = array_fill_keys(array_values(MemberFields::EVENTS), []);
        $now = time();
        foreach (array_keys(MemberFields::EVENTS) as $period) {
            if (!is_array($data[$period] ?? null) || !array_is_list($data[$period])) {
                return [];
            }
            foreach ($data[$period] as $item) {
                $event = $item['event'] ?? null;
                $status = $item['status'] ?? null;
                if (!in_array($status, ['going', 'maybe'], true) || !is_array($event)
                    || !is_string($event['title'] ?? null) || trim($event['title']) === ''
                    || !is_string($event['starts_at'] ?? null) || !is_string($event['web_url'] ?? null)
                    || !is_string($event['venue'] ?? '') || !is_string($event['area'] ?? '')
                    || !is_string($event['host'] ?? '')) {
                    return [];
                }
                $start = strtotime($event['starts_at']);
                if (!$start || gmdate('Y-m-d\TH:i:s\Z', $start) !== $event['starts_at']) {
                    return [];
                }
                // The app's numeric event ID is unrelated to this WordPress site's post ID.
                $url = $event['web_url'];
                if (!wp_parse_url($url, PHP_URL_HOST)) {
                    return [];
                }
                if (wp_parse_url($url, PHP_URL_HOST) !== wp_parse_url(home_url(), PHP_URL_HOST)) {
                    continue;
                }
                $id = url_to_postid($url);
                if (!$id || get_post_type($id) !== 'event' || get_post_status($id) !== 'publish') {
                    continue;
                }
                // The app may still call a started event upcoming during its grace period.
                $bucket = $start > $now ? 'upcoming' : 'past';
                if ($bucket === 'past' && $status !== 'going') {
                    continue;
                }
                $lists[MemberFields::EVENTS[$bucket]][] = [
                    'event_id' => (string) $id, 'title' => sanitize_text_field($event['title']),
                    'starts_at' => $event['starts_at'], 'status' => $status,
                    'venue' => sanitize_text_field(trim($event['venue'] ?? '') ?: ($event['area'] ?? '')),
                    'host' => sanitize_text_field($event['host'] ?? ''),
                ];
            }
        }
        return $lists;
    }

    /** Reclassify both saved lists at the start instant, including a maybe that must disappear. */
    public static function select(array $rows, string $period, int $now): array
    {
        $selected = [];
        foreach ($rows as $row) {
            $start = strtotime($row['starts_at']);
            if (!$start || ($start > $now ? 'upcoming' : 'past') !== $period
                || ($row['status'] !== 'going' && !($period === 'upcoming' && $row['status'] === 'maybe'))) {
                continue;
            }
            $selected[(int) $row['event_id']] = $row;
        }
        $order = $period === 'upcoming' ? 1 : -1;
        uasort($selected, static fn ($a, $b) => $order * ($a['starts_at'] <=> $b['starts_at']));
        return $selected;
    }

    /** Prime posts without a nested WP_Query during Elementor's pre_get_posts action. */
    public static function available(int $member): array
    {
        $all = [];
        foreach (MemberFields::EVENTS as $key) {
            $all = array_merge($all, Field::get($key, $member) ?: []);
        }
        if (!$all) {
            return [];
        }
        _prime_post_caches(array_map('intval', array_column($all, 'event_id')), false, true);
        $visible = [];
        foreach ($all as $row) {
            $post = get_post((int) $row['event_id']);
            if (!$post || $post->post_type !== 'event' || $post->post_status !== 'publish' || $post->post_password !== '') {
                continue;
            }
            $url = get_permalink($post);
            if (!$url || wp_parse_url($url, PHP_URL_HOST) !== wp_parse_url(home_url(), PHP_URL_HOST)) {
                continue;
            }
            // A local reschedule is visible before the app feed catches up.
            $start = (int) get_post_meta($post->ID, 'start_date_timestamp', true);
            if ($start > 0) {
                $row['starts_at'] = gmdate('Y-m-d\TH:i:s\Z', $start);
            }
            $row['title'] = get_post_field('post_title', $post, 'raw');
            $row['url'] = $url;
            $visible[$post->ID] = $row;
        }
        return $visible;
    }

    /** Resolve the same published rows as the grid plus current site media and dates. */
    public static function rows(int $member, string $period): array
    {
        $dates = new EventDates();
        $rows = self::select(self::available($member), $period, time());
        foreach ($rows as $id => $row) {
            $rows[$id]['image'] = get_post_thumbnail_id($id);
            $rows[$id]['date'] = $dates->memberLabel(strtotime($row['starts_at']),
                get_post_meta($id, 'start_date_precision', true) === 'date');
        }
        return array_values($rows);
    }

    /** LiteSpeed purges post tags on edits, status transitions, trash and deletion. */
    public static function cachePage(): void
    {
        if (!is_singular('profile')) {
            return;
        }
        $member = get_queried_object_id();
        if (!get_post_meta($member, Entries::SOURCE, true)) {
            return;
        }
        $rows = self::available($member);
        foreach (array_keys($rows) as $id) {
            do_action('litespeed_tag_add_post', $id);
        }
        $now = time();
        $upcoming = self::select($rows, 'upcoming', $now);
        if ($upcoming) {
            $seconds = strtotime(reset($upcoming)['starts_at']) - $now;
            $ttl = (int) apply_filters('litespeed_control_ttl', 0);
            do_action('litespeed_control_set_ttl', $ttl > 0 ? min($ttl, $seconds) : $seconds, 'Next member event');
        }
    }
}
