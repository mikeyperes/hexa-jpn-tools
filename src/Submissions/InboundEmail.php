<?php
/** Admits a city-bound, signed Code email into the same WordPress review workflow. */

declare(strict_types=1);

namespace Hexa\JpnTools\Submissions;

use Hexa\JpnTools\PluginMetadata;
use Hexa\PluginCore\ApiKeys\HmacSignature;
use Hexa\PluginCore\CredentialVault\CredentialStore;
use Hexa\PluginCore\FrontendForms\ModeratedSubmissions;
use InvalidArgumentException;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class InboundEmail
{
    public const ENABLED = PluginMetadata::PREFIX . '_inbound_email_enabled';
    public const NAMESPACE = 'hexa-jpn-inbound/v1';
    public const ROUTE = '/email';
    private const CLOCK_WINDOW = 300;
    private const MAX_BODY_BYTES = 4_300_000;

    /** Reuse the form input, moderated store and human review service. */
    public function __construct(
        private SubmissionInput $input,
        private ModeratedSubmissions $store,
        private SubmissionWorkflow $workflow,
    ) {
    }

    /** Register the intake on the exact sites opted into inbound mail. */
    public function register(): void
    {
        if (!get_option(self::ENABLED, false)) {
            return;
        }
        add_action('rest_api_init', function (): void {
            register_rest_route(self::NAMESPACE, self::ROUTE, [
                'methods' => 'POST',
                'permission_callback' => [$this, 'authorized'],
                'callback' => [$this, 'receive'],
            ]);
        });
    }

    /** Authenticate the unmodified body, intended site and public route in constant time. */
    public function authorized(WP_REST_Request $request): bool
    {
        $domain = SubmissionConfig::domain();
        $timestamp = (string) $request->get_header('X-JPN-Inbound-Timestamp');
        $nonce = (string) $request->get_header('X-JPN-Inbound-Nonce');
        $signature = (string) $request->get_header('X-JPN-Inbound-Signature');
        $body = $request->get_body();
        if ($request->get_method() !== 'POST' || !is_string($body) || $body === '' || strlen($body) > self::MAX_BODY_BYTES || $request->get_header('X-JPN-Inbound-Domain') !== $domain
            || !preg_match('/\A[0-9]{10}\z/D', $timestamp) || abs(time() - (int) $timestamp) > self::CLOCK_WINDOW
            || !preg_match('/\A[a-f0-9]{64}\z/D', $nonce) || !preg_match('/\A[a-f0-9]{64}\z/D', $signature)) {
            return false;
        }
        $key = (new CredentialStore())->get(PluginMetadata::SLUG, SubmissionConfig::CODE_CREDENTIAL);
        if (!is_string($key) || $key === '') {
            return false;
        }

        $path = (string) wp_parse_url(rest_url(ltrim($request->get_route(), '/')), PHP_URL_PATH);
        return hash_equals(HmacSignature::sign('POST', $path, $timestamp, $nonce, $domain, $body, $key), $signature);
    }

    /** Store one delivery receipt and let only authenticated senders receive automated replies. */
    public function receive(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $data = $request->get_json_params();
        $delivery = $data['delivery'] ?? '';
        $authentication = $data['authentication'] ?? null;
        if (!is_array($data) || !is_string($delivery) || !preg_match('/\A[a-f0-9]{64}\z/D', $delivery)
            || ($data['recipient'] ?? '') !== 'submissions@' . SubmissionConfig::domain()
            || !is_array($data['fields'] ?? null) || !is_array($authentication)) {
            return new WP_Error('jpn_email_payload', 'Invalid email delivery data.', ['status' => 422]);
        }
        $trusted = ($authentication['spf'] ?? null) === true
            && ($authentication['dkim'] ?? null) === true
            && ($authentication['dmarc'] ?? null) === true;

        try {
            $payload = $this->input->validate('event', $data['fields'], 'email', $trusted);
            $id = $this->store->locked('inbound:' . $delivery, function () use ($delivery, $data, $payload): int {
                if (is_array($data['flyer'] ?? null)) {
                    $payload['flyer_id'] = (new SubmissionFlyer())->acceptInbound($delivery, $data['flyer']);
                }
                return $this->workflow->submit('event', 'email:' . $delivery, $payload);
            });
        } catch (InvalidArgumentException) {
            return new WP_Error('jpn_email_invalid', 'The email data did not validate.', ['status' => 422]);
        } catch (Throwable) {
            return new WP_Error('jpn_email_store', 'The email could not be recorded.', ['status' => 503]);
        }

        return new WP_REST_Response(['success' => true, 'submission_id' => $id], 200);
    }
}
