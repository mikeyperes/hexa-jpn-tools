<?php
/** Exercises the WordPress submission workflows with exact fixtures and a local mail capture. */

use Hexa\JpnTools\Admin\HostRole;
use Hexa\JpnTools\Events\EventDates;
use Hexa\JpnTools\Submissions\SubmissionConfig;
use Hexa\JpnTools\Submissions\SubmissionFlags;
use Hexa\JpnTools\Submissions\SubmissionFlyer;
use Hexa\JpnTools\Submissions\SubmissionForms;
use Hexa\JpnTools\Submissions\SubmissionInput;
use Hexa\JpnTools\Submissions\SubmissionProtection;
use Hexa\JpnTools\Submissions\SubmissionWorkflow;
use Hexa\JpnTools\Submissions\SubmissionsModule;
use Hexa\PluginCore\FrontendForms\SubmissionStore;

if (!defined('WP_CLI') || !WP_CLI) {
    exit;
}

$expect = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $GLOBALS['jpn_submission_fixture_assertions']++;
};
$GLOBALS['jpn_submission_fixture_assertions'] = 0;
$previousUser = get_current_user_id();
$administrator = (int) (get_users(['role' => 'administrator', 'fields' => 'ID', 'number' => 1])[0] ?? 0);
try {
    wp_set_current_user($administrator);
    $expect(did_action('init') > 0 && post_type_exists(\Hexa\JpnTools\Hosts\ClaimApproval::DRAFT_TYPE), 'Private claim drafts have been registered.');
    $expect($administrator > 0 && current_user_can('manage_options'), 'Administrators retain access to manage_options screens after draft registration.');
    $expect(map_meta_cap('manage_options', $administrator) === ['manage_options'], 'WordPress maps manage_options directly without post context.');
} finally {
    wp_set_current_user($previousUser);
}
$workflow = SubmissionsModule::workflow();
$expect($workflow instanceof SubmissionWorkflow, 'The installed public workflow is enabled.');
$base = new SubmissionStore();
$store = $base->moderated(SubmissionConfig::COLLECTION);
$forms = new SubmissionForms(new SubmissionInput(new EventDates()), new SubmissionProtection($base), $workflow);
$expect(str_contains($forms->event(), 'cf-turnstile') && str_contains($forms->event(), '/jpn-submission-request/'), 'Event shortcode renders a real Turnstile challenge.');
$eventHtml = $forms->event();
preg_match_all('/<(?:input(?![^>]*type="hidden")|textarea)\b[^>]+name="([^"]+)"/', $eventHtml, $controls);
$expect($controls[1] === ['name', 'email', 'whatsapp_number', 'flyer', 'description'], 'The event form exposes the optional WhatsApp number.');
$expect(str_contains($eventHtml, 'name="flyer" accept="image/jpeg,image/png,image/webp" required')
    && str_contains($eventHtml, 'up to 10 MB') && str_contains($eventHtml, 'RSVP or ticket link, and price'),
    'The required flyer has the new limit and the description explains what to include.');
$expect(!preg_match('/name="whatsapp_number"[^>]*\brequired\b/', $eventHtml)
    && str_contains($eventHtml, SubmissionConfig::whatsAppContact()), 'The phone is optional and the site link uses the configured WhatsApp number.');
$expect(str_contains($forms->claim(), 'name="instagram"') && !str_contains($forms->claim(), 'name="role"'), 'The claim form asks for Instagram without a role field.');
$priorFiles = $_FILES;
try {
    unset($_FILES['flyer']);
    (new SubmissionFlyer())->upload();
    throw new LogicException('Expected a missing browser upload to be rejected.');
} catch (InvalidArgumentException) {
    $expect(true, 'A missing flyer is rejected by the server.');
} finally {
    $_FILES = $priorFiles;
}
$expect(isset($GLOBALS['wp_filter']['admin_post_nopriv_' . SubmissionForms::ACTION]), 'Signed-out submission uses the installed WordPress handler.');
$expect(isset($GLOBALS['wp_filter']['admin_post_nopriv_' . SubmissionWorkflow::ACTION]), 'Signed-out review uses the Core confirmation route.');
$expect(!(new SubmissionProtection($base))->allows('', '', []), 'Missing Turnstile and address fail closed.');

$tag = 'jpn-sub-fixture-' . bin2hex(random_bytes(5));
$email = $tag . '@example.test';
$records = [];
$hashes = [];
$host = null;
$draft = null;
$capture = [];
$httpRequests = [];
$upstreamHealthy = false;
$address = SubmissionConfig::reviewer();
add_filter('pre_wp_mail', static function ($discard, array $mail) use (&$capture, &$hashes, $address, $email): bool {
    foreach ((array) $mail['to'] as $item) {
        if (!in_array($item, [$address, $email], true)) {
            throw new RuntimeException('An unexpected mailbox reached the fixture.');
        }
    }
    $capture[] = $mail;
    preg_match_all('/[?&](?:amp;)?token=([A-Za-z0-9_.-]+)/', $mail['message'], $links);
    foreach ($links[1] as $token) {
        $hashes[] = hash('sha256', $token);
    }
    return true;
}, PHP_INT_MAX, 2);
add_filter('pre_http_request', static function ($result, array $args, string $url) use (&$httpRequests, &$upstreamHealthy) {
    if ($url !== get_option(SubmissionConfig::CODE_URL)) {
        return $result;
    }
    $request = json_decode($args['body'], true);
    $httpRequests[] = $request;
    if (($request['operation'] ?? '') === 'extract') {
        return [
            'response' => ['code' => 200],
            'body' => wp_json_encode(['success' => true, 'fields' => [
                'title' => 'Fixture event', 'start_date' => '2030-11-15 18:00:00', 'location_name' => 'Fixture venue',
                'link' => 'https://example.test/rsvp', 'price' => '$20',
            ]]),
        ];
    }
    return [
        'response' => ['code' => $upstreamHealthy ? 201 : 503],
        'body' => $upstreamHealthy ? '{"success":true,"submission_id":19,"status":"pending"}' : '{"success":false}',
    ];
}, 10, 3);

try {
    $input = new SubmissionInput(new EventDates());
    $event = $input->validate('event', [
        'name' => 'JPN fixture', 'email' => $email, 'title' => 'Ignore posted title',
        'description' => 'Fixture details', 'whatsapp_number' => '+1 (202) 555-0147',
    ]);
    $expect($event['fields'] === ['description' => 'Fixture details'], 'Posted event details cannot override extraction.');
    $blank = $input->validate('event', ['name' => 'JPN fixture', 'email' => $email]);
    $expect($blank['fields']['description'] === '' && $blank['whatsapp_number'] === '', 'The description and WhatsApp number are optional.');
    try {
        $input->validate('event', ['name' => 'JPN fixture', 'email' => $email, 'whatsapp_number' => 'https://example.test']);
        throw new LogicException('Expected a non-phone WhatsApp value to be rejected.');
    } catch (InvalidArgumentException) {
        $expect(true, 'A URL cannot be saved as a WhatsApp number.');
    }
    $partial = $input->withExtraction($event, ['start_date' => '2030-11-15', 'end_date' => 'last Monday', 'link' => 'javascript:alert(1)']);
    $expect($partial['date_precision']['start'] === 'date' && $partial['fields']['end_date'] === ''
        && $partial['fields']['external_url'] === '', 'The mapping preserves date precision and ignores invalid dates and URLs.');
    $records[] = $first = $workflow->submit('event', $tag . '-event', $event);
    $saved = $store->find($first);
    $expect($saved['status'] === 'pending' && $saved['payload']['fields']['start_date'] === '2030-11-15 18:00:00', 'The event saves Code’s extracted local date and starts pending.');
    $expect($saved['payload']['fields']['price'] === '$20' && $saved['payload']['fields']['description'] === 'Fixture details', 'Price and original details are both retained.');
    $expect(array_keys($httpRequests[0]) === ['operation', 'request_id', 'description'], 'The extraction request excludes the caller identity.');
    $expect($workflow->submit('event', $tag . '-event', $event) === $first, 'Exact submission retry keeps one record.');
    $expect(count($capture) === 1 && count($hashes) === 2, 'One formatted review notice has two independent links.');
    $expect($saved['payload']['whatsapp_number'] === '12025550147'
        && str_contains($capture[0]['message'], 'href="https://wa.me/12025550147"'),
        'The submission and review email keep a clickable WhatsApp contact.');
    $duplicate = new SubmissionFlags($store);
    $expect($duplicate->for('event', $saved['payload']) !== [], 'Same pending event is flagged for review.');

    try {
        $workflow->decide($first, 'approve');
        throw new LogicException('Expected the unavailable upstream to reject approval.');
    } catch (RuntimeException $failure) {
        $expect($store->find($first)['status'] === 'pending', 'Code failure leaves the event pending.');
    }
    $upstreamHealthy = true;
    $expect($workflow->decide($first, 'approve') && $store->find($first)['result']['code_id'] === 19, 'Retry stores the Code receipt.');
    $approvals = array_values(array_filter($httpRequests, static fn (array $request): bool => isset($request['submission_id'])));
    $expect($workflow->decide($first, 'approve') && count($approvals) === 2 && $approvals[0] === $approvals[1]
        && $approvals[0]['fields']['additional_information'] === 'Price: $20', 'Approval retries reuse one dispatch identity and carry the price to Code.');
    $expect(!$workflow->decide($first, 'deny') && $store->find($first)['status'] === 'approved', 'An opposite decision cannot overwrite approval.');
    $expect(count($capture) === 2, 'Event approval mail is sent once.');

    $records[] = $second = $workflow->submit('event', $tag . '-deny', $event);
    $expect($second !== $first && $workflow->decide($second, 'deny', 'Fixture denial reason'), 'The same address can send another event and receive a denial.');
    $expect(str_contains(end($capture)['message'], 'Fixture denial reason'), 'Denial reason reaches the editable template.');

    $host = wp_insert_user(['user_login' => $tag, 'user_pass' => wp_generate_password(32), 'role' => HostRole::ROLE, 'display_name' => $tag]);
    $expect(!is_wp_error($host), 'Fixture creates one separate host account.');
    update_user_meta($host, 'website', 'https://example.test/');
    $claim = $input->validate('claim', [
        'name' => 'JPN fixture', 'email' => $email, 'phone' => '555-0100', 'organization' => 'Fixture', 'host_id' => (string) $host,
        'instagram' => 'https://www.instagram.com/Fixture_Organizer/?igsh=example',
    ]);
    $expect($duplicate->for('claim', $claim) !== [], 'Claim flags a matching organization domain.');
    $expect($claim['instagram'] === 'fixture_organizer' && !isset($claim['role']), 'Instagram URLs normalize to a bare handle.');
    try {
        $input->validate('claim', array_replace($claim, ['instagram' => 'https://www.instagram.com/p/not-a-profile/']));
        throw new LogicException('Expected an Instagram post link to be rejected.');
    } catch (InvalidArgumentException) {
        $expect(true, 'Instagram post URLs are rejected for claims.');
    }
    $records[] = $third = $workflow->submit('claim', $tag . '-claim', $claim);
    $expect($workflow->decide($third, 'approve'), 'Existing host claim can be approved.');
    $expect(get_userdata($host)->user_email === $email && get_user_meta($host, 'instagram_handle', true) === 'fixture_organizer', 'Claim attaches Instagram to the existing host account.');
    $expect(!get_user_meta($host, 'jpn_claimant_role', true), 'Claim approval no longer writes a role.');
    $mail = end($capture)['message'];
    $expect(str_contains($mail, $tag) && str_contains($mail, 'Set your password') && str_contains($mail, '48 hours'), 'Approved claim email contains the username and reset instructions.');
    preg_match('/href="([^"]+)"[^>]*>Set your password/', $mail, $link);
    $url = html_entity_decode($link[1] ?? '', ENT_QUOTES);
    parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $parameters);
    $expect(!empty($parameters['key']) && ($parameters['action'] ?? '') === 'rp', 'Claim email has a native WordPress reset URL.');
    $_GET = ['key' => $parameters['key'], 'login' => $tag];
    do_action('login_form_rp');
    $expect(apply_filters('password_reset_expiration', DAY_IN_SECONDS) === 48 * HOUR_IN_SECONDS, 'Only the issued claim key receives the longer reset expiry.');
    $expect(!is_wp_error(check_password_reset_key($parameters['key'], $tag)), 'WordPress recognizes the issued reset key.');

    $unknown = $claim;
    $unknown['host_id'] = 0;
    $unknown['organization'] = 'Fixture pending organization ' . $tag;
    $records[] = $fourth = $workflow->submit('claim', $tag . '-draft', $unknown);
    $expect($workflow->decide($fourth, 'approve'), 'Unknown organization claim is approved as a draft.');
    $draft = (int) $store->find($fourth)['result']['draft_id'];
    $expect($draft > 0 && get_post_status($draft) === 'draft' && get_post_meta($draft, 'instagram_handle', true) === 'fixture_organizer', 'Unknown organization creates a private draft with its Instagram handle.');
    $expect((int) email_exists($email) === (int) $host, 'Draft approval creates no new WordPress user.');
    $expect(count($capture) === 8, 'Each fixture review and decision produced exactly one message.');
} finally {
    global $wpdb;
    foreach ($records as $id) {
        $store->delete($id);
    }
    foreach (array_unique($hashes) as $hash) {
        $wpdb->delete($wpdb->options, ['option_name' => 'hexa_signed_action_' . $hash]);
    }
    if ($draft) {
        wp_delete_post($draft, true);
    }
    if (is_numeric($host)) {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user((int) $host);
    }
}
WP_CLI::success('Submissions passed ' . $GLOBALS['jpn_submission_fixture_assertions'] . ' WordPress assertions. Test email captured locally, records removed.');
