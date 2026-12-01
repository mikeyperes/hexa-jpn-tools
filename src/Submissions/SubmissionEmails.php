<?php
/** Defines editable review and sender emails using Hexa WP Core templates. */

declare(strict_types=1);

namespace Hexa\JpnTools\Submissions;

use Hexa\JpnTools\Hosts\ClaimPassword;
use Hexa\JpnTools\PluginMetadata;
use Hexa\PluginCore\EmailTemplates\EmailTemplate;
use Hexa\PluginCore\EmailTemplates\EmailTemplateEditor;
use Hexa\PluginCore\EmailTemplates\EmailTemplates;
use Hexa\PluginCore\SignedActions\SignedActionPage;

final class SubmissionEmails
{
    private EmailTemplates $templates;
    private EmailTemplateEditor $editor;

    /** Share template definitions between delivery and the admin editor. */
    public function __construct(private ClaimPassword $resets, private SubmissionReviewEmail $review = new SubmissionReviewEmail())
    {
        $this->templates = new EmailTemplates(PluginMetadata::PREFIX);
        $this->defineTemplates();
        $this->editor = new EmailTemplateEditor(
            $this->templates,
            PluginMetadata::PREFIX,
            PluginMetadata::CAPABILITY,
            [SubmissionConfig::class, 'reviewer'](...),
        );
    }

    /** Register the Core-protected AJAX editor operations. */
    public function register(): void
    {
        $this->editor->register();
    }

    /** Render the email editor only on its JPN Tools tab. */
    public function render(): void
    {
        echo $this->editor->render();
    }

    /** Issue one pair of signed review links and send the formatted submission. */
    public function review(array $row, SignedActionPage $page): bool
    {
        $data = $this->values($row) + $this->review->values($row);
        $data['approve_link'] = $page->url((string) $row['id'], 'approve');
        $data['deny_link'] = $page->url((string) $row['id'], 'deny');
        return $this->templates->send($row['type'] === 'claim' ? 'claim_review' : 'event_review', $data);
    }

    /** Select the sender response and use WordPress's reset key for an approved host. */
    public function decision(array $row): bool
    {
        $payload = $row['payload'];
        $data = $this->values($row);
        $result = $row['result'];
        $data['deny_reason'] = $result['reason'] ?? '';
        if ($row['status'] === 'denied') {
            return $this->templates->send('denied', $data);
        }
        if ($row['type'] === 'event') {
            return $this->templates->send('event_approved', $data);
        }
        $host = isset($result['host_id']) ? get_userdata($result['host_id']) : null;
        if (!$host) {
            return $this->templates->send('organization_approved', $data);
        }
        if (strtolower($host->user_email) !== $payload['email']) {
            return false;
        }

        $data['username'] = $host->user_login;
        $data['reset_link'] = $this->resets->url($host);
        return $this->templates->send('claim_approved', $data);
    }

    /** Format a compact staff summary from the validated payload. */
    public function summary(array $row): string
    {
        $payload = $row['payload'];
        $fields = $payload['fields'] ?? [];
        $summary = [
            'Name' => $payload['name'],
            'Email' => $payload['email'],
            'Phone' => $payload['phone'],
            'Source' => $payload['source'],
            'Organization' => $payload['organization'] ?? ($fields['host_name'] ?? ''),
            'Role' => $payload['role'] ?? '',
            'Message' => $payload['message'] ?? '',
            'Website' => $payload['website'] ?? '',
            'Event' => $fields['title'] ?? '',
            'Starts' => $fields['start_date'] ?? '',
            'Ends' => $fields['end_date'] ?? '',
            'Venue' => $fields['location_name'] ?? '',
            'Address' => $fields['location_address'] ?? '',
            'RSVP' => $fields['external_url'] ?? '',
            'Description' => $fields['description'] ?? '',
            'Flags' => implode(' ', $payload['flags'] ?? []),
        ];
        $lines = [];
        foreach ($summary as $label => $value) {
            if ($value !== '') {
                $lines[] = $label . ': ' . $value;
            }
        }
        return implode("\n", $lines);
    }

    /** Describe only the data needed by the reviewer and sender templates. */
    private function values(array $row): array
    {
        $payload = $row['payload'];
        $fields = $payload['fields'] ?? [];
        return [
            'site_name' => wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES),
            'site_email' => 'no-reply@' . SubmissionConfig::domain(),
            'reviewer_email' => SubmissionConfig::reviewer(),
            'sender_name' => $payload['name'],
            'sender_email' => $payload['email'],
            'submission_type' => $row['type'] === 'claim' ? 'profile claim' : 'event submission',
            'title' => $fields['title'] ?? $payload['organization'] ?? '',
            'summary' => $this->summary($row),
            'dashboard_link' => add_query_arg('submission', $row['id'], PluginMetadata::adminUrl('submissions')),
            'login_link' => SubmissionConfig::login(),
        ];
    }

    /** Register default templates, all with inert examples for Preview and Send me a test. */
    private function defineTemplates(): void
    {
        $sample = [
            'site_name' => 'Example JPN',
            'site_email' => 'no-reply@' . SubmissionConfig::domain(),
            'reviewer_email' => SubmissionConfig::reviewer(),
            'sender_name' => 'Sam Example',
            'sender_email' => 'sender@example.test',
            'submission_type' => 'event submission',
            'title' => 'Example community event',
            'summary' => "Name: Sam Example\nEvent: Example community event",
            'approve_link' => 'https://example.test/approve',
            'deny_link' => 'https://example.test/deny',
            'dashboard_link' => 'https://example.test/submissions',
            'login_link' => 'https://example.test/sign-in',
            'username' => 'example-host',
            'reset_link' => 'https://example.test/set-password',
            'deny_reason' => 'The date is outside the publication window.',
        ];
        $defaults = [
            'from' => '[site_name] <[site_email]>',
            'to' => '[sender_email]',
            'reply_to' => '[reviewer_email]',
            'signature' => '<p>[site_name]</p>',
        ];
        $definitions = [
            'event_approved' => ['Event approved', [
                'subject' => 'Your event was approved: [title]',
                'body' => '<p>Hi [sender_name],</p><p>We approved [title]. It will appear in the next roundup.</p>',
            ]],
            'claim_approved' => ['Host claim approved', [
                'subject' => 'Your host profile claim was approved',
                'body' => '<p>Hi [sender_name],</p><p>You can now manage [title]. Your username is <strong>[username]</strong>.</p>'
                    . '<p><a href="[reset_link]">Set your password</a> within 48 hours, then <a href="[login_link]">sign in</a>.</p>',
            ]],
            'organization_approved' => ['New organization approved', [
                'subject' => 'Your organization request was approved',
                'body' => '<p>Hi [sender_name],</p><p>We approved your request for [title] and created a draft profile for staff review.</p>',
            ]],
            'denied' => ['Submission denied', [
                'subject' => 'An update about your [submission_type]',
                'body' => '<p>Hi [sender_name],</p><p>We could not approve [title].</p><p>[deny_reason]</p>',
            ]],
        ];

        $reviewDefaults = [
            'to' => '[reviewer_email]',
            'reply_to' => '[sender_email]',
        ] + $defaults;
        foreach (SubmissionReviewEmail::definitions() as $id => [$label, $fields]) {
            $reviewSample = SubmissionReviewEmail::sample() + $sample;
            $this->templates->add(new EmailTemplate($id, $label, $fields + $reviewDefaults, $reviewSample, SubmissionReviewEmail::SECTIONS));
        }

        foreach ($definitions as $id => [$label, $fields]) {
            $this->templates->add(new EmailTemplate($id, $label, $fields + $defaults, $sample));
        }
    }
}
