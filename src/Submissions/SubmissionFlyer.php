<?php
/** Stores optional event images and builds the signed Code attachment payload. */

declare(strict_types=1);

namespace Hexa\JpnTools\Submissions;

use Hexa\JpnTools\PluginMetadata;
use InvalidArgumentException;
use RuntimeException;

final class SubmissionFlyer
{
    public const MAX_BYTES = 3 * 1024 * 1024;
    private const MAX_PIXELS = 32_000_000;
    private const MIMES = ['jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    private const MARKER = '_' . PluginMetadata::PREFIX . '_submitted_flyer';

    /** Accept only an actual WordPress media upload with a verified image type and size. */
    public function upload(): int
    {
        $file = $_FILES['flyer'] ?? null;
        if ($file === null || ($file['error'] ?? null) === UPLOAD_ERR_NO_FILE) {
            return 0;
        }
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

    /** Load only a submission-owned validated attachment into the signed JSON request. */
    public function forCode(int $id): array
    {
        if ((string) get_post_meta($id, self::MARKER, true) !== '1') {
            throw new RuntimeException('This is not a submitted flyer.');
        }
        $file = (string) get_attached_file($id);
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
            throw new InvalidArgumentException('Flyers must be JPG, PNG, or WebP images under 3 MB.');
        }
        $image = @getimagesize($path);
        if ($image === false || !in_array($image['mime'], self::MIMES, true) || $image[0] * $image[1] > self::MAX_PIXELS) {
            throw new InvalidArgumentException('Select a valid JPG, PNG, or WebP flyer.');
        }
        return $image['mime'];
    }
}
