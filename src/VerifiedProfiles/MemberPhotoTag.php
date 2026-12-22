<?php
/** Supply the app's remote photo to Elementor image controls. */

declare(strict_types=1);

namespace Hexa\JpnTools\VerifiedProfiles;

use Elementor\Core\DynamicTags\Data_Tag;
use Elementor\Modules\DynamicTags\Module;

/** Resolve the current member at render time so loop items keep their own photos. */
final class MemberPhotoTag extends Data_Tag
{
    /** Keep the identifier stable in saved Elementor widgets. */
    public function get_name(): string
    {
        return 'jpn-member-photo';
    }

    /** Identify this image source in the dynamic tag picker. */
    public function get_title(): string
    {
        return __('JPN Member Photo', 'hexa-jpn-tools');
    }

    /** List the photo with other current-post data. */
    public function get_group(): string
    {
        return 'post';
    }

    /** Offer the tag to Elementor's image and media controls. */
    public function get_categories(): array
    {
        return [Module::IMAGE_CATEGORY, Module::MEDIA_CATEGORY];
    }

    /** An empty URL suppresses the image and an empty ID avoids attachment lookups. */
    public function get_value(array $options = []): array
    {
        return ['id' => '', 'url' => MemberShortcodes::url('photo')];
    }
}
