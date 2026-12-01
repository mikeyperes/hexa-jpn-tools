<?php
/** Sends a reviewed event to the configured Code city using a stable receipt identity. */

declare(strict_types=1);

namespace Hexa\JpnTools\Submissions;

use Hexa\JpnTools\PluginMetadata;
use Hexa\PluginCore\ApiKeys\SignedJsonClient;
use Hexa\PluginCore\CredentialVault\CredentialStore;
use RuntimeException;
use Throwable;

/** Uses one Code connection for extraction and subsequent review approval. */
final class CodeDelivery
{
    /** Extract from the flyer and description only and treat transport errors as failed extraction. */
    public function extract(string $requestId, array $payload): ?array
    {
        try {
            $request = [
                'operation' => 'extract',
                'request_id' => hash('sha256', $requestId),
                'description' => $payload['fields']['description'],
            ];
            if (!empty($payload['flyer_id'])) {
                $request['flyer'] = (new SubmissionFlyer())->forCode((int) $payload['flyer_id']);
            }
            $response = $this->post($request, 32);
            if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
                return null;
            }
            $result = json_decode(wp_remote_retrieve_body($response), true);
            return !empty($result['success']) && is_array($result['fields'] ?? null) ? $result['fields'] : null;
        } catch (Throwable) {
            // Review still receives the original flyer and description if Code cannot extract them.
            return null;
        }
    }


    /** Return the confirmed Code receipt and leave an unavailable dispatch retryable. */
    public function deliver(array $row): array
    {
        $payload = $row['payload'];
        $fields = $payload['fields'];
        if (!empty($fields['price'])) {
            $fields['additional_information'] = 'Price: ' . $fields['price'];
        }
        unset($fields['price']);
        $request = ['submission_id' => $row['id'], 'source' => $payload['source'], 'fields' => $fields];
        if (isset($payload['extraction_status'])) {
            $request['extraction_status'] = $payload['extraction_status'];
        }
        if (!empty($payload['flyer_id'])) {
            $request['flyer'] = (new SubmissionFlyer())->forCode((int) $payload['flyer_id']);
        }
        $response = $this->post($request, 12);
        if (is_wp_error($response) || !in_array(wp_remote_retrieve_response_code($response), [200, 201], true)) {
            throw new RuntimeException('Code has not accepted the event. Retry from Submissions.');
        }
        $receipt = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($receipt) || empty($receipt['success']) || (int) ($receipt['submission_id'] ?? 0) <= 0) {
            throw new RuntimeException('Code did not return an event receipt.');
        }

        return ['code_id' => (int) $receipt['submission_id']];
    }

    /** Send through the established city-signed Core connection. */
    private function post(array $request, int $timeout): array|\WP_Error
    {
        $url = (string) get_option(SubmissionConfig::CODE_URL, '');
        $key = (string) ((new CredentialStore())->get(PluginMetadata::SLUG, SubmissionConfig::CODE_CREDENTIAL) ?? '');
        if ($url === '' || $key === '') {
            throw new RuntimeException('This site has no Code event connection.');
        }

        return (new SignedJsonClient('X-JPN-Site-'))->post($url, $request, $key, SubmissionConfig::domain(), $timeout);
    }
}
