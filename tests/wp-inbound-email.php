<?php
/** Checks exact signed inbound receipts, attachment replay and safe sender notification. */

use Hexa\JpnTools\Events\EventDates;
use Hexa\JpnTools\PluginMetadata;
use Hexa\JpnTools\Submissions\InboundEmail;
use Hexa\JpnTools\Submissions\SubmissionConfig;
use Hexa\JpnTools\Submissions\SubmissionFlyer;
use Hexa\JpnTools\Submissions\SubmissionInput;
use Hexa\JpnTools\Submissions\SubmissionsModule;
use Hexa\PluginCore\ApiKeys\HmacSignature;
use Hexa\PluginCore\CredentialVault\CredentialStore;
use Hexa\PluginCore\FrontendForms\SubmissionStore;

if (!defined('WP_CLI') || !WP_CLI) {
    exit;
}

$workflow = SubmissionsModule::workflow();
$store = (new SubmissionStore())->moderated(SubmissionConfig::COLLECTION);
$inbound = new InboundEmail(new SubmissionInput(new EventDates()), $store, $workflow);
$key = (new CredentialStore())->get(PluginMetadata::SLUG, SubmissionConfig::CODE_CREDENTIAL);
$recipient = 'submissions@' . SubmissionConfig::domain();
$sender = 'jpn-inbound-fixture@example.test';
$records = [];
$hashes = [];
$images = [];
$mails = [];
$checks = 0;

/** Check a single behavioral invariant while allowing deterministic fixture cleanup. */
$expect = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
    ++$checks;
    WP_CLI::log('PASS ' . $message);
};
/** Form the exact JSON WordPress would receive, with a verifiable request signature. */
$make = static function (array $value, string $domain, ?string $signatureBody = null, int $age = 0) use ($key): WP_REST_Request {
    $route = '/' . InboundEmail::NAMESPACE . InboundEmail::ROUTE;
    $path = (string) wp_parse_url(rest_url(ltrim($route, '/')), PHP_URL_PATH);
    $req = new WP_REST_Request('POST', $route);
    $body = wp_json_encode($value);
    $timestamp = (string) (time() - $age);
    $nonce = bin2hex(random_bytes(32));
    $req->set_header('Content-Type', 'application/json');
    $req->set_header('X-JPN-Inbound-Domain', $domain);
    $req->set_header('X-JPN-Inbound-Timestamp', $timestamp);
    $req->set_header('X-JPN-Inbound-Nonce', $nonce);
    $req->set_header('X-JPN-Inbound-Signature', HmacSignature::sign('POST', $path, $timestamp, $nonce, $domain, $signatureBody ?? $body, $key));
    $req->set_body($body);
    return $req;
};

add_filter('pre_wp_mail', static function ($unused, array $mail) use (&$mails, &$hashes): bool {
    $mails[] = $mail;
    preg_match_all('/[?&](?:amp;|#038;)?token=([A-Za-z0-9_.-]+)/', $mail['message'], $found);
    foreach ($found[1] as $token) {
        $hashes[] = hash('sha256', $token);
    }
    return true;
}, PHP_INT_MAX, 2);

/** Isolate the signed route without sending a model request from the fixture. */
add_filter('pre_http_request', static function ($response, array $args, string $url) {
    if ($url !== get_option(SubmissionConfig::CODE_URL)) {
        return $response;
    }
    $request = json_decode($args['body'], true);
    if (($request['operation'] ?? '') !== 'extract' || isset($request['email']) || isset($request['phone'])) {
        throw new RuntimeException('Email extraction contained unexpected data.');
    }
    return [
        'response' => ['code' => 200],
        'body' => isset($request['flyer'])
            ? '{"success":true,"fields":{"title":"JPN inbound event fixture","start_date":"2030-12-15","location_name":"Example"}}'
            : '{"success":false}',
    ];
}, 10, 3);

try {
    $data = [
        'delivery' => bin2hex(random_bytes(32)),
        'recipient' => $recipient,
        'authentication' => ['spf' => true, 'dkim' => true, 'dmarc' => true],
        'fields' => [
            'name' => 'JPN Email Fixture', 'email' => $sender, 'title' => 'JPN inbound event fixture',
            'start_date' => '2030-12-15', 'host_name' => 'Fixture center', 'description' => "Email body\nVenue: Example",
        ],
        'flyer' => [
            'mime' => 'image/png', 'content' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jY1sAAAAASUVORK5CYII=',
        ],
    ];
    $req = $make($data, SubmissionConfig::domain());
    $expect($inbound->authorized($req), 'Valid Code signature is accepted.');
    $expect(!$inbound->authorized(new WP_REST_Request('POST', $req->get_route())), 'Anonymous intake is rejected.');
    $expect(!$inbound->authorized($make($data, 'other.example')), 'Another city signature is rejected.');
    $expect(!$inbound->authorized($make($data, SubmissionConfig::domain(), 'changed')), 'Changing the signed body is rejected.');
    $expect(!$inbound->authorized($make($data, SubmissionConfig::domain(), age: 301)), 'An expired signature is rejected.');
    $response = $inbound->receive($req);
    $expect($response instanceof WP_REST_Response, 'Authenticated email creates a WordPress receipt.');
    $records[] = $id = $response->get_data()['submission_id'];
    $row = $store->find($id);
    $images[] = $image = $row['payload']['flyer_id'];
    $expect($row['status'] === 'pending' && $row['payload']['source'] === 'email' && $row['payload']['reply'] === true, 'Authenticated mail enters the shared queue and enables sender replies.');
    $expect($image > 0 && (new SubmissionFlyer())->forCode($image) === $data['flyer'], 'The image is verified and remains available to Code.');
    $expect($row['payload']['extraction_status'] === 'complete' && $row['payload']['fields']['location_name'] === 'Example', 'Email uses the shared extraction mapping.');
    $expect($inbound->receive($req)->get_data()['submission_id'] === $id && count($mails) === 1, 'Replayed delivery returns the same receipt and sends one review.');
    $expect(in_array('Reply-To: ' . $sender, $mails[0]['headers'], true) && str_contains($mails[0]['message'], 'SPF, DKIM and DMARC passed'), 'Inbound review uses sender Reply-To and shows authentication status.');
    $expect($workflow->decide($id, 'deny') && (array) $mails[1]['to'] === [$sender], 'A verified sender gets the decision from the shared template.');

    $data['delivery'] = bin2hex(random_bytes(32));
    $data['authentication']['dkim'] = false;
    $data['fields']['start_date'] = '';
    $data['flyer'] = null;
    $records[] = $unverified = $inbound->receive($make($data, SubmissionConfig::domain()))->get_data()['submission_id'];
    $payload = $store->find($unverified)['payload'];
    $expect($payload['reply'] === false && $payload['extraction_status'] === 'failed' && $payload['fields']['description'] === $data['fields']['description'], 'Unverified email and failed extraction still enter moderation with the original description.');
    $expect($workflow->decide($unverified, 'deny') && count($mails) === 3, 'An unverified sender receives no automated decision email.');
    $expect(in_array('Reply-To: ' . $sender, $mails[2]['headers'], true), 'Unverified messages still have the requested reviewer Reply-To.');

    $data['recipient'] = 'submissions@another.example';
    $rejected = $inbound->receive($make($data, SubmissionConfig::domain()));
    $expect(is_wp_error($rejected) && $rejected->get_error_data()['status'] === 422, 'Signed email with a mismatched destination is rejected.');
} finally {
    foreach ($records as $id) {
        $store->delete($id);
    }
    foreach ($images as $image) {
        (new SubmissionFlyer())->discard($image);
    }
    foreach (array_unique($hashes) as $hash) {
        delete_option('hexa_signed_action_' . $hash);
    }
}
WP_CLI::success($checks . ' WordPress inbound-email assertions. All fixture mail was captured locally.');
