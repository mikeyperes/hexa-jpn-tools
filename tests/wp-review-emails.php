<?php
/** Checks sample previews and can send exactly two authorized Miami review fixtures. */

use Hexa\JpnTools\Events\EventDates;
use Hexa\JpnTools\Hosts\ClaimPassword;
use Hexa\JpnTools\PluginMetadata;
use Hexa\JpnTools\Submissions\SubmissionConfig;
use Hexa\JpnTools\Submissions\SubmissionEmails;
use Hexa\JpnTools\Submissions\SubmissionInput;
use Hexa\JpnTools\Submissions\SubmissionsModule;
use Hexa\PluginCore\EmailTemplates\EmailTemplateEditor;
use Hexa\PluginCore\EmailTemplates\EmailTemplates;
use Hexa\PluginCore\FrontendForms\SubmissionStore;
use Hexa\PluginCore\WpAdminAjax\AjaxRequest;

if (!defined('WP_CLI') || !WP_CLI) {
    exit;
}

$send = in_array('send', $args ?? [], true);
$recipient = 'michael@mike-ro-tech.com';
$sender = 'jpn-review-fixture@example.test';
if (SubmissionConfig::domain() !== 'jpnmiami.com' || SubmissionConfig::reviewer() !== $recipient) {
    WP_CLI::error('Review fixtures are scoped to the designated Miami test inbox.');
}

$assertions = 0;
/** Fail before any invalid fixture mail is delivered. */
$expect = static function (bool $condition, string $proof) use (&$assertions): void {
    if (!$condition) {
        throw new RuntimeException($proof);
    }
    ++$assertions;
    WP_CLI::log('PASS ' . $proof);
};

$host = get_user_by('slug', 'kspace');
$events = get_posts([
    'post_type' => 'event', 'post_status' => 'publish', 'author' => $host->ID,
    'posts_per_page' => 10, 'meta_key' => 'start_date_timestamp', 'orderby' => 'meta_value_num', 'order' => 'DESC',
]);
$event = null;
foreach ($events as $post) {
    if (get_post_thumbnail_id($post) > 0) {
        $event = $post;
        break;
    }
}
if (!$event) {
    WP_CLI::error('Choose an existing Miami host with a published event flyer.');
}

$store = (new SubmissionStore())->moderated(SubmissionConfig::COLLECTION);
$records = [];
$hashes = [];
$messages = [];
$wire = [];
$tag = 'jpn-review-fixture-' . bin2hex(random_bytes(5));

add_filter('pre_wp_mail', static function ($discard, array $mail) use (&$messages, &$hashes, $send, $recipient, $sender, $expect) {
    $expect((array) $mail['to'] === [$recipient], 'Review recipient is the authorized test inbox.');
    $expect(in_array('Reply-To: ' . $sender, $mail['headers'], true), 'Reply-To uses the fixture submitter.');
    $expect(in_array('From: JPN Miami <no-reply@jpnmiami.com>', $mail['headers'], true), 'From uses the Miami no-reply mailbox.');
    preg_match_all('/[?&](?:amp;|#038;)?token=([A-Za-z0-9_.-]+)/', $mail['message'], $links);
    foreach ($links[1] as $token) {
        $hashes[] = hash('sha256', $token);
    }
    $expect(count($links[1]) === 2, 'Two independent signed actions are included.');
    $messages[] = [
        'subject' => $mail['subject'],
        'body' => preg_replace('/[?&](?:amp;|#038;)?token=[A-Za-z0-9_.-]+/', '', $mail['message']),
    ];
    return $send ? $discard : true;
}, PHP_INT_MAX, 2);
add_action('phpmailer_init', static function ($mailer) use (&$wire, $sender, $expect): void {
    $expect(in_array($sender, array_column($mailer->getReplyToAddresses(), 0), true), 'Transport retains the submitter Reply-To.');
    $expect($mailer->From === 'no-reply@jpnmiami.com', 'Transport retains the no-reply From.');
    $expect(str_contains($mailer->AltBody, 'Open in dashboard') && str_contains($mailer->AltBody, 'https://'), 'Transport has a readable plain-text alternative with URLs.');
    $wire[] = $mailer->Subject;
}, PHP_INT_MAX);

try {
    $component = new SubmissionEmails(new ClaimPassword());
    $templates = (new ReflectionProperty($component, 'templates'))->getValue($component);
    $editor = new EmailTemplateEditor($templates, PluginMetadata::PREFIX, PluginMetadata::CAPABILITY);
    $preview = [];
    foreach (['claim_review', 'event_review'] as $template) {
        $response = $editor->handle(new AjaxRequest([
            'operation' => 'preview', 'template' => $template, 'fields' => $templates->fields($template),
        ]));
        $expect(is_array($response) && $response['message']['reply_to'] === 'sender@example.test', 'AJAX Preview renders the submitter Reply-To for ' . $template . '.');
        $expect(str_contains($response['message']['body'], '<img') && str_contains($response['message']['body'], 'Open in dashboard'), 'AJAX Preview renders the sample sections and action links.');
        $preview[$template] = $response['message']['body'];
    }

    $input = new SubmissionInput(new EventDates());
    $base = ['name' => 'JPN Review Fixture', 'email' => $sender, 'phone' => '305-555-0100'];
    $claim = $input->validate('claim', $base + [
        'host_id' => (string) $host->ID, 'organization' => $host->display_name,
        'instagram' => '@fixture_organization', 'message' => 'TEST FIXTURE. I coordinate community events.',
    ], reply: false);
    $ts = (int) get_post_meta($event->ID, 'start_date_timestamp', true);
    $submission = $input->withExtraction($input->validate('event', $base + [
        'description' => 'TEST FIXTURE. Existing event data is included to verify duplicate links.',
    ], reply: false), [
        'title' => get_the_title($event), 'host_name' => $host->display_name,
        'start_date' => wp_date('Y-m-d', $ts),
        'end_date' => wp_date('Y-m-d 00:00:00', $ts),
        'location_name' => 'Fixture location', 'price' => '$20',
    ]);
    $submission['flyer_id'] = get_post_thumbnail_id($event);
    $unknown = $claim;
    $unknown['host_id'] = 0;
    $unknown['organization'] = 'Example Independent Organization';
    $sections = (new Hexa\JpnTools\Submissions\SubmissionReviewEmail())->values(['id' => 0, 'type' => 'claim', 'payload' => $unknown]);
    $expect($sections['claim_subject_prefix'] === 'New organization claim' && $sections['review_host_name'] === $unknown['organization'], 'Unlisted organizations get the typed name and distinct subject.');

    $workflow = SubmissionsModule::workflow();
    foreach (['claim' => $claim, 'event' => $submission] as $type => $payload) {
        $records[] = $id = $store->add($type, $tag . '-' . $type, $payload)['id'];
        $expect($workflow->sendNotice($id, false), 'The ' . $type . ' fixture review was accepted for delivery.');
        $expect($store->find($id)['status'] === 'pending', 'Fixture review leaves the host and event unchanged.');
    }
    $claimMail = $messages[0];
    $eventMail = $messages[1];
    $expect($claimMail['subject'] === 'Profile claim: ' . $host->display_name . ' by ' . $base['name'], 'Claim subject names the actual host and claimant.');
    $expect(str_contains($claimMail['body'], get_author_posts_url($host->ID)) && str_contains($claimMail['body'], 'Recent events')
        && str_contains($claimMail['body'], 'TEST FIXTURE') && str_contains($claimMail['body'], 'EST'), 'Claim body includes public profile, events, claimant message, and EST time.');
    $expect(str_contains($claimMail['body'], 'https://www.instagram.com/fixture_organization/'), 'The claim review links to the proposed Instagram profile.');
    $expect(str_contains($eventMail['body'], 'Date</strong> · ' . wp_date('M j, Y', $ts) . '</p>')
        && str_contains($eventMail['body'], 'Starts</strong> · Not found'), 'A date-only submission shows the date and marks the start time missing.');
    $expect(str_contains($eventMail['body'], 'Price</strong> · $20') && str_contains($eventMail['body'], 'RSVP or ticket link</strong> · Not found'), 'The email shows found prices and labels missing links.');
    $expect(str_contains($eventMail['body'], 'Ends</strong> · ' . wp_date('M j, Y', $ts) . ', 12:00 AM '), 'An explicitly timed midnight retains its time.');
    $expect($eventMail['subject'] === 'Event submission: ' . get_the_title($event) . ' (' . $host->display_name . ') ' . wp_date('M j, Y', $ts), 'Event subject names the event, matched host, and date.');
    $expect(str_contains($eventMail['body'], 'Submitted flyer') && str_contains($eventMail['body'], 'Likely duplicates')
        && str_contains($eventMail['body'], (string) get_permalink($event)) && str_contains($eventMail['body'], get_author_posts_url($host->ID)), 'Event body includes flyer, matched host profile, and live duplicate link.');
    $expect(!$send || count($wire) === 2, 'Exactly two review messages reached the transport in send mode.');

    foreach (['claim-review' => $claimMail, 'event-review' => $eventMail] as $name => $mail) {
        WP_CLI::log('SUBJECT ' . $mail['subject']);
        if ($send) {
            $label = '<h2 style="font:18px Arial;max-width:620px;margin:18px auto 0;padding:0 16px;">'
                . esc_html($mail['subject']) . '</h2>';
            WP_CLI::log('ARTIFACT ' . $name . ' ' . base64_encode('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
                . '<title>' . esc_html($mail['subject']) . '</title>' . $label . $mail['body']));
        }
    }
} finally {
    foreach ($records as $id) {
        $store->delete($id);
        wp_clear_scheduled_hook(PluginMetadata::PREFIX . '_submission_mail_retry', [$id, false, 1]);
    }
    foreach (array_unique($hashes) as $hash) {
        delete_option('hexa_signed_action_' . $hash);
    }
}
WP_CLI::success($assertions . ' review email assertions. Submission fixtures and signed actions removed.');
