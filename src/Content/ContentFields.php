<?php
/** Keeps historical field registration entry points for JPN integrations. */

declare(strict_types=1);

namespace Hexa\JpnTools\Content;

use Hexa\JpnTools\ContentTypes\Event\EventFields;
use Hexa\JpnTools\ContentTypes\Host\HostFields;
use Hexa\JpnTools\Events\EventDates;

final class ContentFields
{
    private EventFields $event;
    private HostFields $host;

    /** Share the event date formatter and retain the original constructor. */
    public function __construct(?EventDates $dates = null)
    {
        $this->event = new EventFields($dates);
        $this->host = new HostFields();
    }

    /** Register both sets of field hooks with their original priority. */
    public function register(): void
    {
        $this->event->register();
        $this->host->register();
    }

    /** Register both field groups directly for integrations using the legacy class. */
    public function registerFields(): void
    {
        $this->event->registerFields();
        $this->host->registerFields();
    }

    /** Keep the legacy public field formatter callable. */
    public function formatStartDate(mixed $value, mixed $postId): mixed
    {
        return $this->event->formatStartDate($value, $postId);
    }
}
