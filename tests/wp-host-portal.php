<?php
/** Exercises host account isolation, native forms and flyer validation against WordPress. */

use Hexa\JpnTools\Admin\HostRole;
use Hexa\JpnTools\Hosts\HostPortal;
use Hexa\JpnTools\Hosts\HostPortalAccess;
use Hexa\JpnTools\Hosts\HostProfile;
use Hexa\JpnTools\Rest\HostController;
use Hexa\JpnTools\Submissions\SubmissionConfig;
use Hexa\JpnTools\Submissions\SubmissionFlyer;

if (!defined('WP_CLI') || !WP_CLI) {
    exit;
}

$assertions = 0;
/** Stop at the failing behavior and still remove the isolated WordPress fixtures. */
$expect = static function (bool $ok, string $description) use (&$assertions): void {
    if (!$ok) {
        throw new RuntimeException($description);
    }
    ++$assertions;
    WP_CLI::log('PASS ' . $description);
};

$fixture = 'jpn-host-test-' . wp_generate_password(10, false);
$hostId = wp_insert_user([
    'user_login' => $fixture, 'user_email' => $fixture . '@example.test',
    'user_pass' => wp_generate_password(32), 'role' => HostRole::ROLE,
]);
if (is_wp_error($hostId)) {
    WP_CLI::error('The acceptance host could not be created.');
}
$host = get_userdata($hostId);
$previous = get_current_user_id();
$_SERVER['HTTP_HOST'] ??= (string) wp_parse_url(home_url(), PHP_URL_HOST);
$posts = [];
$file = wp_tempnam('jpn-test-flyer.png');
try {
    file_put_contents($file, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jY1sAAAAASUVORK5CYII=', true));
    $expect(SubmissionFlyer::inspect($file) === 'image/png', 'Image MIME is read from PNG bytes.');
    file_put_contents($file, str_repeat("\0", SubmissionFlyer::MAX_BYTES - filesize($file)), FILE_APPEND);
    clearstatcache(true, $file);
    $expect(SubmissionFlyer::inspect($file) === 'image/png', 'The 10 MB flyer boundary is accepted.');
    file_put_contents($file, '<svg xmlns="http://www.w3.org/2000/svg"/>');
    try {
        SubmissionFlyer::inspect($file);
        $expect(false, 'An SVG cannot enter the attachments.');
    } catch (InvalidArgumentException) {
        $expect(true, 'An SVG cannot enter the attachments.');
    }
    file_put_contents($file, str_repeat('x', SubmissionFlyer::MAX_BYTES + 1));
    try {
        SubmissionFlyer::inspect($file);
        $expect(false, 'An oversized flyer is rejected.');
    } catch (InvalidArgumentException) {
        $expect(true, 'An oversized flyer is rejected.');
    }

    $access = new HostPortalAccess();
    $portal = new HostPortal();
    $expect(!HostPortalAccess::isHost(get_user_by('id', 1)), 'Staff does not use host-only permissions.');
    $expect(SubmissionConfig::login() === wp_login_url() && !shortcode_exists('jpn_host_sign_in'),
        'The portal uses the site login and the retired shortcode is gone.');

    wp_set_current_user($hostId);
    $expect(HostPortalAccess::isHost(), 'The existing host role uses the portal.');
    $expect($access->capabilities(['read' => true, 'upload_files' => true, 'edit_users' => true], [], [], $host) === ['read' => true], 'Host capabilities exclude editor and media access.');
    $expect($access->loginRedirect('/wp-admin/', '/wp-admin/', $host) === HostPortalAccess::url(), 'Native host login returns to My Profile.');

    $posts[] = $own = wp_insert_post(['post_type' => 'event', 'post_status' => 'draft', 'post_title' => 'JPN portal own fixture', 'post_author' => $hostId]);
    $posts[] = $other = wp_insert_post(['post_type' => 'event', 'post_status' => 'draft', 'post_title' => 'JPN portal private comparison', 'post_author' => 1]);
    $ids = wp_list_pluck($portal->records()->posts, 'ID');
    $expect($own > 0 && $other > 0 && in_array($own, $ids, true) && !in_array($other, $ids, true), 'My Events includes only the signed-in host’s events.');

    $profile = new HostProfile();
    $profile->save($host, ['display_name' => 'JPN acceptance host', 'instagram' => 'jpn.acceptance.host', 'linkedin_url' => 'https://www.linkedin.com/company/test', 'role' => 'administrator', 'jpn_auto_approve' => '1']);
    $expect(HostController::summary(get_userdata($hostId))['instagram_handle'] === 'jpn.acceptance.host', 'Profile writes use the public Instagram metadata.');
    $expect(get_user_meta($hostId, 'linkedin_url', true) === 'https://www.linkedin.com/company/test', 'Profile writes a supported public social field.');
    $expect(HostPortalAccess::isHost(get_userdata($hostId)) && get_userdata($hostId)->user_email === $host->user_email, 'Profile editing preserves account role and sign-in email.');

    $payload = $portal->hostSubmission(['email' => 'spoof@example.test', 'fields' => []], 'event');
    $expect($payload['email'] === strtolower($host->user_email) && $payload['host_user_id'] === $hostId, 'A host event gets its identity from the session.');
    $expect(!$portal->autoReview(false, 'event', $payload), 'Hosts cannot set their own trust flag.');
    update_user_meta($hostId, 'jpn_auto_approve', '1');
    $expect($portal->autoReview(false, 'event', $payload), 'Staff-marked hosts can skip local review.');
    $expect(!$portal->autoReview(false, 'event', ['host_user_id' => 1]), 'Trust does not extend to another host identity.');
    wp_set_current_user(0);
    try {
        $profile->save($host, ['display_name' => 'Unauthorized']);
        $expect(false, 'A signed-out visitor cannot edit a host.');
    } catch (RuntimeException $error) {
        $expect($error->getMessage() === 'A host may edit only their own profile.', 'A signed-out visitor cannot edit a host.');
    }
} finally {
    wp_set_current_user($previous);
    foreach (array_filter($posts) as $post) {
        wp_delete_post($post, true);
    }
    require_once ABSPATH . 'wp-admin/includes/user.php';
    wp_delete_user($hostId);
    unlink($file);
}

WP_CLI::success($assertions . ' host and flyer assertions.');
