<?php
/** Stores event images and builds the signed Code attachment payload. */

declare(strict_types=1);

namespace Hexa\JpnTools\Submissions;

use Hexa\JpnTools\PluginMetadata;
use InvalidArgumentException;
use RuntimeException;

final class SubmissionFlyer
{
    public const MAX_BYTES = 10 * 1024 * 1024;
    private const EMAIL_MAX_BYTES = 3 * 1024 * 1024;
    private const MAX_PIXELS = 32_000_000;
    private const MIMES = ['jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    private const MARKER = '_' . PluginMetadata::PREFIX . '_submitted_flyer';
    private const DELIVERY = '_' . PluginMetadata::PREFIX . '_email_flyer_delivery';

    /** Accept only an actual WordPress media upload with a verified image type and size. */
    public function upload(): int
    {
        $file = $_FILES['flyer'] ?? null;
        if (!is_array($file) || ($file['error'] ?? null) !== UPLOAD_ERR_OK
            || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
            throw new InvalidArgumentException('Upload one valid image.');
        }
        self::inspect($file['tmp_name']);

        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        $id = media_handle_upload('flyer', 0, [], ['test_form' => false, 'mimes' => self::MIMES]);
        if (is_wp_error($id) || $id <= 0) {
            throw new InvalidArgumentException('The flyer could not be attached.');
        }
        if (!add_post_meta($id, self::MARKER, '1', true)) {
            wp_delete_attachment($id, true);
            throw new RuntimeException('WordPress did not record the submission attachment.');
        }
        return $id;
    }

    /** Sideload one verified email attachment and reuse it when the signed delivery is replayed. */
    public function acceptInbound(string $delivery, array $flyer): int
    {
        $existing = get_posts([
            'post_type' => 'attachment', 'post_status' => 'inherit', 'fields' => 'ids',
            'meta_key' => self::DELIVERY, 'meta_value' => $delivery, 'posts_per_page' => 1,
        ]);
        if ($existing !== []) {
            return (int) $existing[0];
        }

        $content = $flyer['content'] ?? null;
        $mime = $flyer['mime'] ?? null;
        $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        if (!is_string($content) || strlen($content) > self::EMAIL_MAX_BYTES * 4 / 3
            || !is_string($mime) || !isset($extensions[$mime])) {
            throw new InvalidArgumentException('Invalid email flyer attachment.');
        }
        $bytes = base64_decode($content, true);
        if ($bytes === false || $bytes === '' || strlen($bytes) > self::EMAIL_MAX_BYTES) {
            throw new InvalidArgumentException('Invalid email flyer attachment.');
        }
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        $name = 'submitted-flyer-' . substr($delivery, 0, 12) . '.' . $extensions[$mime];
        $path = wp_tempnam($name);
        if (!$path) {
            throw new RuntimeException('The received flyer could not be staged.');
        }
        try {
            if (file_put_contents($path, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('The received flyer could not be staged.');
            }
            if (self::inspect($path) !== $mime) {
                throw new InvalidArgumentException('The received flyer MIME type does not match the image.');
            }
            $id = media_handle_sideload(['name' => $name, 'tmp_name' => $path, 'type' => $mime, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes)], 0);
            if (is_wp_error($id) || $id <= 0) {
                throw new RuntimeException('WordPress could not save the received flyer.');
            }
            if (!add_post_meta($id, self::MARKER, '1', true) || !add_post_meta($id, self::DELIVERY, $delivery, true)) {
                wp_delete_attachment($id, true);
                throw new RuntimeException('WordPress could not bind the received flyer to the delivery.');
            }
            return $id;
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    /** Load only a submission-owned validated attachment into the signed JSON request. */
    public function forCode(int $id): array
    {
        if ((string) get_post_meta($id, self::MARKER, true) !== '1') {
            throw new RuntimeException('This is not a submitted flyer.');
        }
        // WordPress may create a scaled display attachment while keeping the validated upload.
        $file = wp_get_original_image_path($id) ?: (string) get_attached_file($id);
        $mime = self::inspect($file);
        $bytes = file_get_contents($file);
        if ($bytes === false) {
            throw new RuntimeException('The submitted flyer could not be read.');
        }
        return ['mime' => $mime, 'content' => base64_encode($bytes)];
    }

    /** Remove a submission-owned upload only after its intake failed before storing a record. */
    public function discard(int $id): void
    {
        if ($id > 0 && (string) get_post_meta($id, self::MARKER, true) === '1') {
            wp_delete_attachment($id, true);
        }
    }

    /** Inspect actual bytes and dimensions rather than trusting the filename or browser MIME. */
    public static function inspect(string $path): string
    {
        $size = is_file($path) ? filesize($path) : false;
        if ($size === false || $size <= 0 || $size > self::MAX_BYTES) {
            throw new InvalidArgumentException('Flyers must be JPG, PNG, or WebP images up to 10 MB.');
        }
        $image = @getimagesize($path);
        if ($image === false || !in_array($image['mime'], self::MIMES, true) || $image[0] * $image[1] > self::MAX_PIXELS) {
            throw new InvalidArgumentException('Select a valid JPG, PNG, or WebP flyer.');
        }
        return $image['mime'];
    }
}
