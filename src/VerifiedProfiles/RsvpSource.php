<?php
/** Discover public member references from the city’s paged RSVP lists. */

declare(strict_types=1);

namespace Hexa\JpnTools\VerifiedProfiles;

/** Walk the events feed and both RSVP answers without retaining attendance data. */
final class RsvpSource implements MemberSource
{
    private const PROGRESS = 'hexa_jpn_tools_rsvp_progress';

    /** Share the same public client with profile refresh. */
    public function __construct(private PublicApi $api, private string $city)
    {
    }

    /** Bound each pass and resume even when a single event has many pages. */
    public function discover(): array
    {
        $state = (array) get_option(self::PROGRESS, []);
        if (empty($state['events'])) {
            $page = $this->api->get('/m/events/events', [
                'city' => $this->city, 'limit' => 50, 'cursor' => $state['next'] ?? '',
            ]);
            if (!is_array($page['data'] ?? null)) {
                return [];
            }
            $state = ['events' => array_column($page['data'], 'id'), 'next' => $page['next_cursor'] ?? ''];
        }
        $refs = [];
        for ($i = 0; $i < 8 && $state['events']; $i++) {
            $event = rawurlencode((string) $state['events'][0]);
            $path = '/m/jpn-rsvp/events/' . $event;
            if (empty($state['pages'])) {
                $summary = $this->api->get($path);
                // Summary: resume an interrupted scan at the unprocessed event.
                // Issue: advancing on a timeout or rate limit could skip an attendee.
                // Solution: retain the current cursor until a response arrives or the event disappears.
                if ($summary === null) {
                    break;
                }
                foreach (['going', 'maybe'] as $answer) {
                    $group = $summary[$answer] ?? [];
                    $people = (array) ($group['people'] ?? []);
                    $refs = array_merge($refs, array_column($people, 'ref'));
                    if (($group['count'] ?? 0) > count($people)) {
                        $state['pages'][$answer] = '';
                    }
                }
            } else {
                $answer = array_key_first($state['pages']);
                $page = $this->api->get($path . '/people', [
                    'status' => $answer, 'cursor' => $state['pages'][$answer],
                ]);
                if ($page === null) {
                    break;
                }
                $refs = array_merge($refs, array_column((array) ($page['data'] ?? []), 'ref'));
                if (!empty($page['next_cursor'])) {
                    $state['pages'][$answer] = $page['next_cursor'];
                } else {
                    unset($state['pages'][$answer]);
                }
            }
            // Only move beyond an event once its overflow pages are consumed.
            if (empty($state['pages'])) {
                array_shift($state['events']);
            }
        }
        update_option(self::PROGRESS, $state, false);
        return array_values(array_unique(array_filter($refs, 'is_string')));
    }
}
