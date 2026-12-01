<?php
/** Sends a reviewed event to the configured Code city using a stable receipt identity. */

declare(strict_types=1);

namespace Hexa\JpnTools\Submissions;

use Hexa\JpnTools\PluginMetadata;
use Hexa\PluginCore\ApiKeys\SignedJsonClient;
use Hexa\PluginCore\CredentialVault\CredentialStore;
use RuntimeException;

final class CodeDelivery
{
    /** Return the confirmed Code receipt and leave an unavailable dispatch retryable. */
    public function deliver(array $row): array
    {
        $url = (string) get_option(SubmissionConfig::CODE_URL, '');
        $key = (string) ((new CredentialStore())->get(PluginMetadata::SLUG, SubmissionConfig::CODE_CREDENTIAL) ?? '');
        if ($url === '' || $key === '') {
            throw new RuntimeException('This site has no Code event connection.');
        }

        $payload = $row['payload'];
        $request = ['submission_id' => $row['id'], 'source' => $payload['source'], 'fields' => $payload['fields']];
        if (!empty($payload['flyer_id'])) {
            $request['flyer'] = (new SubmissionFlyer())->forCode((int) $payload['flyer_id']);
        }
        $response = (new SignedJsonClient('X-JPN-Site-'))->post(
            $url,
            $request,
            $key,
            SubmissionConfig::domain(),
            12,
        );
        if (is_wp_error($response) || !in_array(wp_remote_retrieve_response_code($response), [200, 201], true)) {
            throw new RuntimeException('Code has not accepted the event. Retry from Submissions.');
        }
        $receipt = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($receipt) || empty($receipt['success']) || (int) ($receipt['submission_id'] ?? 0) <= 0) {
            throw new RuntimeException('Code did not return an event receipt.');
        }

        return ['code_id' => (int) $receipt['submission_id']];
    }
}
