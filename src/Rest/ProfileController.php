<?php
/** Let the app's server announce a changed member. */

declare(strict_types=1);

namespace Hexa\JpnTools\Rest;

use Hexa\JpnTools\Security\IntegrationAccess;
use Hexa\JpnTools\VerifiedProfiles\ProfileModule;
use WP_REST_Request;
use WP_REST_Response;

/** The call carries a public reference only; the site reads the public profile itself. */
final class ProfileController
{
    public function __construct(private ProfileModule $module)
    {
    }

    /** Add the route while Verified Profiles is on. */
    public function register(): void
    {
        add_action('rest_api_init', [$this, 'registerRoutes']);
    }

    /** One write, open to the same integration user as the event calls. */
    public function registerRoutes(): void
    {
        register_rest_route(EventController::NAMESPACE, '/profiles/refresh', [
            'methods' => 'POST',
            'callback' => [$this, 'refresh'],
            'permission_callback' => static fn (): bool => IntegrationAccess::canManage(),
            'args' => ['ref' => [
                'required' => true,
                'validate_callback' => static fn (mixed $ref): bool => is_string($ref) && preg_match('/\A[A-Za-z0-9_-]{8,64}\z/D', $ref) === 1,
            ]],
        ]);
    }

    /** Update or remove one member's page now. Anything unfinished answers 503, so the caller tries again. */
    public function refresh(WP_REST_Request $request): WP_REST_Response
    {
        $result = $this->module->refreshMember((string) $request->get_param('ref'));
        $state = (string) ($result[0] ?? 'busy');
        $done = in_array($state, ['created', 'updated', 'unchanged', 'removed', 'excluded'], true);

        return new WP_REST_Response(['schema_version' => 1, 'success' => $done, 'result' => $state], $done ? 200 : 503);
    }
}
