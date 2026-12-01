<?php
/** Registers the JPN content type catalog during boot and migration. */

declare(strict_types=1);

namespace Hexa\JpnTools\Content;

use Hexa\JpnTools\ContentTypes\Event\EventContentType;
use Hexa\JpnTools\ContentTypes\Service\ServiceContentType;

final class ContentTypes
{
    /** Defer normal registration until WordPress initializes its types. */
    public function register(): void
    {
        add_action('init', [$this, 'registerTypes'], 20);
    }

    /** Preserve the activation and migration entry point for both types. */
    public function registerTypes(): void
    {
        (new EventContentType())->register();
        (new ServiceContentType())->register();
    }
}
