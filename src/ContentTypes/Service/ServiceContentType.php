<?php
/** Registers the existing service content type without changing its identifiers. */

declare(strict_types=1);

namespace Hexa\JpnTools\ContentTypes\Service;

use Hexa\JpnTools\ContentTypes\LegacyPostTypeSettings;

final class ServiceContentType
{
    /** Keep WordPress registration identical for stored content and REST clients. */
    public function register(): void
    {
        register_post_type('service', LegacyPostTypeSettings::arguments('Services', 'Service', false));
    }
}
