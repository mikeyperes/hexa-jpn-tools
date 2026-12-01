<?php
/** Lists pending, approved, and denied records and handles staff decisions. */

declare(strict_types=1);

namespace Hexa\JpnTools\Submissions;

use Hexa\JpnTools\PluginMetadata;
use Hexa\PluginCore\FrontendForms\ModeratedSubmissions;
use Hexa\PluginCore\WpAdminAjax\AjaxRequest;
use Hexa\PluginCore\WpAdminComponents\CoreUi;
use Throwable;

final class SubmissionAdmin
{
    private const ACTION = PluginMetadata::PREFIX . '_submission_admin';

    /** Share the mail summary and decision service so staff see the same information. */
    public function __construct(
        private ModeratedSubmissions $store,
        private SubmissionWorkflow $workflow,
        private SubmissionEmails $emails,
        private SubmissionFlags $flags,
    ) {
    }

    /** Register an administrator-only form receiver. */
    public function register(): void
    {
        add_action('admin_post_' . self::ACTION, [$this, 'handle']);
    }

    /** Enforce WordPress capability and record-specific nonce before any write. */
    public function handle(): void
    {
        if (!current_user_can(PluginMetadata::CAPABILITY) || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die(esc_html__('You cannot manage these submissions.', PluginMetadata::SLUG), '', ['response' => 403]);
        }
        $request = new AjaxRequest();
        $id = $request->int('id', 0, 'post');
        check_admin_referer(self::ACTION . '_' . $id);
        $action = $request->key('decision', '', 'post');
        $result = 'failed';
        try {
            $reason = $request->raw('reason', '', 'post');
            $done = match ($action) {
                'review_email' => $this->workflow->sendNotice($id, false),
                'decision_email' => $this->workflow->sendNotice($id, true),
                default => $this->workflow->decide($id, $action, is_string($reason) ? $reason : ''),
            };
            if ($done) {
                $result = 'saved';
            }
        } catch (Throwable) {
            $result = 'failed';
        }
        wp_safe_redirect(add_query_arg('submission_result', $result, PluginMetadata::adminUrl('submissions')) . '#submission-' . $id, 303);
        exit;
    }

    /** Render one paginated status view with current decision and delivery information. */
    public function render(): void
    {
        if (!current_user_can(PluginMetadata::CAPABILITY)) {
            return;
        }
        $request = new AjaxRequest();
        $statuses = ['pending' => __('Pending', PluginMetadata::SLUG), 'approved' => __('Approved', PluginMetadata::SLUG), 'denied' => __('Denied', PluginMetadata::SLUG)];
        $status = $request->key('status', 'pending', 'get');
        $status = isset($statuses[$status]) ? $status : 'pending';
        $base = PluginMetadata::adminUrl('submissions');
        echo '<h2>' . esc_html__('Submissions', PluginMetadata::SLUG) . '</h2><nav aria-label="' . esc_attr__('Submission status', PluginMetadata::SLUG) . '">';
        foreach ($statuses as $key => $label) {
            echo '<a class="button" href="' . esc_url(add_query_arg('status', $key, $base)) . '"'
                . ($key === $status ? ' aria-current="page"' : '') . '>' . esc_html($label) . '</a> ';
        }
        echo '</nav>';
        $result = $request->key('submission_result', '', 'get');
        if ($result !== '') {
            echo '<p role="status">' . esc_html($result === 'saved'
                ? __('Saved.', PluginMetadata::SLUG)
                : __('The action did not complete. Check the current status before retrying.', PluginMetadata::SLUG)) . '</p>';
        }

        $selected = $request->int('submission', 0, 'get');
        if ($selected > 0) {
            $row = $this->store->find($selected);
            if ($row !== null) {
                $this->renderRow($row);
            } else {
                echo '<p>' . esc_html__('This submission is no longer available.', PluginMetadata::SLUG) . '</p>';
            }
            return;
        }

        $rows = $this->store->list($status, $request->int('before', PHP_INT_MAX, 'get'), 26);
        if ($rows === []) {
            echo '<p>' . esc_html__('No submissions in this view.', PluginMetadata::SLUG) . '</p>';
            return;
        }
        $visible = array_slice($rows, 0, 25);
        foreach ($visible as $row) {
            $this->renderRow($row);
        }
        if (count($rows) > 25) {
            $next = add_query_arg(['status' => $status, 'before' => end($visible)['id']], $base);
            echo '<p><a href="' . esc_url($next) . '">' . esc_html__('Older submissions', PluginMetadata::SLUG) . '</a></p>';
        }
    }

    /** Keep the displayed title, flags and status associated with the exact submission. */
    private function renderRow(array $row): void
    {
        $payload = $row['payload'];
        $title = ($payload['fields']['title'] ?? '') ?: ($payload['organization'] ?? __('Submitted event', PluginMetadata::SLUG));
        $payload['flags'] = $this->flags->for($row['type'], $payload, $row['id']);
        $row['payload'] = $payload;
        $body = '<p id="submission-' . $row['id'] . '">'
            . esc_html(ucfirst($row['type']) . ' #' . $row['id'] . ' · ' . $row['created_at'] . ' UTC') . '</p>'
            . '<p>' . nl2br(esc_html($this->emails->summary($row))) . '</p>';
        if ($row['type'] === 'claim' && !empty($payload['instagram'])) {
            $url = SubmissionReviewEmail::instagramUrl($payload['instagram']);
            $body .= '<p>' . esc_html__('Instagram profile', PluginMetadata::SLUG) . ' · <a href="'
                . esc_url($url) . '">' . esc_html('@' . $payload['instagram']) . '</a></p>';
        }
        $whatsApp = SubmissionWhatsApp::link((string) ($payload['whatsapp_number'] ?? ''));
        if ($whatsApp !== '') {
            $body .= '<p>' . esc_html__('WhatsApp number', PluginMetadata::SLUG) . ' · ' . $whatsApp . '</p>';
        }
        if (!empty($payload['flyer_id'])) {
            $flyerId = (int) $payload['flyer_id'];
            $image = wp_get_attachment_image($flyerId, 'medium');
            $url = wp_get_attachment_url($flyerId);
            if ($image && $url) {
                $body .= '<p><a href="' . esc_url($url) . '">' . $image . '</a></p>';
            }
        }
        if ($row['status'] === 'pending') {
            $body .= $this->decisionForm($row['id'], ['approve' => __('Approve', PluginMetadata::SLUG), 'deny' => __('Deny', PluginMetadata::SLUG)], true);
            if (empty($row['review_sent_at'])) {
                $body .= $this->decisionForm($row['id'], ['review_email' => __('Retry review email', PluginMetadata::SLUG)]);
            }
        } else {
            $body .= '<p>' . esc_html('Status: ' . $row['status']) . '</p>';
            if (!empty($row['result']['reason'])) {
                $body .= '<p>' . esc_html($row['result']['reason']) . '</p>';
            }
            if (!empty($row['result']['code_id'])) {
                $body .= '<p>' . esc_html('Code submission #' . $row['result']['code_id']) . '</p>';
            }
            if (!empty($row['result']['draft_id'])) {
                $url = get_edit_post_link((int) $row['result']['draft_id'], '');
                $body .= '<p><a href="' . esc_url((string) $url) . '">' . esc_html__('Open pending host draft', PluginMetadata::SLUG) . '</a></p>';
            }
            if (!empty($payload['reply']) && empty($row['decision_sent_at'])) {
                $body .= $this->decisionForm($row['id'], ['decision_email' => __('Retry sender email', PluginMetadata::SLUG)]);
            }
        }
        echo CoreUi::card(['title' => $title, 'body_html' => $body]);
    }

    /** Use one form for the visible record and optionally collect a denial reason. */
    private function decisionForm(int $id, array $buttons, bool $withReason = false): string
    {
        $html = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . '<input type="hidden" name="id" value="' . $id . '">'
            . wp_nonce_field(self::ACTION . '_' . $id, '_wpnonce', false, false);
        if ($withReason) {
            $html .= '<p><label>' . esc_html__('Optional denial reason', PluginMetadata::SLUG)
                . '<br><textarea name="reason" rows="2" maxlength="4000"></textarea></label></p>';
        }
        foreach ($buttons as $name => $label) {
            $html .= '<button type="submit" name="decision" value="' . esc_attr($name) . '" class="button">'
                . esc_html($label) . '</button> ';
        }
        return $html . '</form>';
    }
}
