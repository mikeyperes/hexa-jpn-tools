<?php
/** Resolves public host imagery for the directory and claim form. */

declare(strict_types=1);

namespace Hexa\JpnTools\Hosts;

/** Reuses the site's uploaded host logo and supplies initials when it is missing. */
final class HostAvatar
{
    /** Uploaded One User Avatar image, or '' so the card shows a monogram instead of a gray silhouette. */
    public static function url(int $userId, string $size = 'thumbnail'): string
    {
        global $wpdb;
        $attachmentId = (int) get_user_meta($userId, $wpdb->get_blog_prefix() . 'user_avatar', true);
        if ($attachmentId <= 0) {
            return '';
        }
        $url = (string) wp_get_attachment_image_url($attachmentId, $size);
        if ($url === '' || preg_match('/no-photo|placeholder|default-avatar/i', $url)) {
            return '';
        }

        return $url;
    }

    /** Provide the same monogram wherever a host has no uploaded logo. */
    public static function initials(string $name): string
    {
        $words = preg_split('/[\s&+\-–]+/u', trim((string) preg_replace('/[^\p{L}\p{N}\s&+\-–]/u', '', $name))) ?: [];
        $letters = '';
        foreach ($words as $word) {
            if ($word !== '' && !in_array(mb_strtolower($word), ['the', 'of', 'at', 'and', 'for'], true)) {
                $letters .= mb_strtoupper(mb_substr($word, 0, 1));
            }
            if (mb_strlen($letters) >= 2) {
                break;
            }
        }

        return $letters !== '' ? $letters : '•';
    }
}
