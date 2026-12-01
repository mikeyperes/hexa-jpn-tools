<?php
/** Coordinates persistent submissions, decisions, and separate mail retries. */

declare(strict_types=1);

namespace Hexa\JpnTools\Submissions;

use Hexa\JpnTools\Hosts\ClaimApproval;
use Hexa\JpnTools\PluginMetadata;
use Hexa\PluginCore\FrontendForms\ModeratedSubmissions;
use Hexa\PluginCore\SignedActions\SignedActionPage;
use RuntimeException;
use Throwable;

final class SubmissionWorkflow
{
    public const ACTION = PluginMetadata::PREFIX . '_submission_review';
    private const RETRY = PluginMetadata::PREFIX . '_submission_mail_retry';
    private SignedActionPage $page;

    /** Bind review links to the same decision service used by the admin dashboard. */
    public function __construct(
        private ModeratedSubmissions $store,
        private SubmissionEmails $emails,
        private SubmissionFlags $flags,
        private ClaimApproval $claims,
        private CodeDelivery $code,
        private SubmissionInput $input,
    ) {
        $this->page = new SignedActionPage(
            self::ACTION,
            ['approve' => __('Confirm approval', PluginMetadata::SLUG), 'deny' => __('Confirm denial', PluginMetadata::SLUG)],
            fn (string $record, string $action): bool => $this->decide((int) $record, $action),
            retry_url: PluginMetadata::adminUrl('submissions'),
        );
    }

    /** Wire cookie-free decisions and recoverable mail retries. */
    public function register(): void
    {
        $this->page->register();
        add_action(self::RETRY, [$this, 'sendNotice'], 10, 3);
    }

    /** Extract event facts once and save the submission before notification or automatic approval. */
    public function submit(string $type, string $requestId, array $payload): int
    {
        if ($type === 'event' && isset($payload['extraction_status'])) {
            $result = $this->store->locked('extract:' . $requestId, function () use ($type, $requestId, &$payload): array {
                $facts = $this->code->extract($requestId, $payload);
                if ($facts !== null) {
                    $payload = $this->input->withExtraction($payload, $facts);
                }
                return $this->store->add($type, $requestId, $payload);
            });
        } else {
            $result = $this->store->add($type, $requestId, $payload);
        }
        if ($result['created']) {
            $this->sendNotice($result['id'], false);
            if (true === apply_filters(PluginMetadata::PREFIX . '_submission_auto_review', false, $type, $payload)) {
                try {
                    $this->decide($result['id'], 'approve');
                } catch (RuntimeException) {
                    // The saved record remains available for review and retry.
                }
            }
        }
        return $result['id'];
    }

    /** Apply one irreversible decision, preserving pending state if its effect fails. */
    public function decide(int $id, string $action, string $reason = ''): bool
    {
        if (!in_array($action, ['approve', 'deny'], true) || $id <= 0) {
            return false;
        }
        $written = $this->store->locked('submission:' . $id, function () use ($id, $action, $reason): bool {
            $row = $this->store->find($id);
            if ($row === null) {
                return false;
            }
            $status = $action === 'approve' ? 'approved' : 'denied';
            if ($row['status'] !== 'pending') {
                return $row['status'] === $status;
            }

            if ($action === 'deny') {
                $result = ['reason' => mb_substr(sanitize_textarea_field($reason), 0, 4000)];
            } elseif ($row['type'] === 'claim') {
                $result = $this->claims->attach($row);
            } else {
                $result = $this->code->deliver($row);
            }
            if (!$this->store->decide($id, $status, $result)) {
                throw new RuntimeException('The decision could not be saved. Check the current status before retrying.');
            }
            return true;
        });

        if ($written) {
            $this->sendNotice($id, true);
        }
        return $written;
    }

    /** Send the appropriate notice once per record and schedule a bounded retry on failure. */
    public function sendNotice(int $id, bool $decision, int $attempt = 0): bool
    {
        try {
            $sent = $this->store->locked('notice:' . $id . ':' . (int) $decision, function () use ($id, $decision): bool {
                $row = $this->store->find($id);
                if ($row === null) {
                    return true;
                }
                if ($decision && ($row['status'] === 'pending' || empty($row['payload']['reply']))) {
                    return true;
                }
                $field = $decision ? 'decision_sent_at' : 'review_sent_at';
                if (!empty($row[$field])) {
                    return true;
                }
                if (!$decision && $row['type'] === 'event') {
                    $row['payload']['similar_events'] = $this->flags->similarEvents($row['payload'], $row['id']);
                }
                $accepted = $decision ? $this->emails->decision($row) : $this->emails->review($row, $this->page);
                return $accepted && $this->store->mark_sent($id, $decision);
            });
        } catch (Throwable) {
            $sent = false;
        }
        if (!$sent && $attempt < 4) {
            $args = [$id, $decision, $attempt + 1];
            if (!wp_next_scheduled(self::RETRY, $args)) {
                wp_schedule_single_event(time() + MINUTE_IN_SECONDS * (2 ** $attempt), self::RETRY, $args);
            }
        }
        return $sent;
    }
}
