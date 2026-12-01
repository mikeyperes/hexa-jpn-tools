<?php
/** Renders and handles the two site-local submission forms. */

declare(strict_types=1);

namespace Hexa\JpnTools\Submissions;

use Hexa\JpnTools\Admin\HostRole;
use Hexa\JpnTools\PluginMetadata;
use Hexa\JpnTools\Shortcodes\ShortcodeCatalog;
use Hexa\PluginCore\WpAdminAjax\AjaxRequest;
use InvalidArgumentException;
use Throwable;
use WP_User;

final class SubmissionForms
{
    public const EVENT_SHORTCODE = 'jpn_submit_event';
    public const CLAIM_SHORTCODE = 'jpn_claim_profile_form';
    public const ACTION = PluginMetadata::PREFIX . '_submit';
    private const PATH = 'jpn-submission-request';
    private bool $claimLinkPrinted = false;

    /** Share field validation, protection and storage across both forms. */
    public function __construct(
        private SubmissionInput $input,
        private SubmissionProtection $protection,
        private SubmissionWorkflow $workflow,
    ) {
    }

    /** Register public forms and endpoints only when enabled on this site. */
    public function register(): void
    {
        ShortcodeCatalog::add(self::EVENT_SHORTCODE, [$this, 'event'], 'Submit an event', 'Renders the protected event intake form.');
        ShortcodeCatalog::add(self::CLAIM_SHORTCODE, [$this, 'claim'], 'Claim a profile form', 'Renders the protected host claim form.');
        add_action('parse_request', [$this, 'dispatchPublic'], 1);
        add_action('admin_post_' . self::ACTION, [$this, 'handle']);
        add_action('admin_post_nopriv_' . self::ACTION, [$this, 'handle']);
        add_action('elementor/theme/after_do_archive', [$this, 'claimLink']);
        add_action('wp_footer', [$this, 'claimLink'], 5);
        add_action('template_redirect', [$this, 'noCacheForms']);
    }

    /** Keep page-specific host selections and WordPress nonces out of shared page caches. */
    public function noCacheForms(): void
    {
        if (is_page(['submit-event', 'claim-a-profile'])) {
            nocache_headers();
            do_action('litespeed_control_set_nocache', 'JPN submission form and nonce');
        }
    }

    /** Show an event form on the city's published Submit an Event page. */
    public function event(array|string $attributes = []): string
    {
        return $this->render('event', (array) $attributes);
    }

    /** Show the claim form with the selected host from the listing or profile link. */
    public function claim(array|string $attributes = []): string
    {
        return $this->render('claim', (array) $attributes);
    }

    /**
     * Summary: route public form POSTs through WordPress's front controller.
     * Issue: Miami denies logged-out requests under wp-admin, including admin-post.php.
     * Solution: accept only the configured action on the dedicated public path with the same form guards.
     * Test: tests/wp-submissions.php and signed-out form acceptance.
     */
    public function dispatchPublic(\WP $wp): void
    {
        if (trim((string) $wp->request, '/') !== self::PATH) {
            return;
        }
        do_action('litespeed_control_set_nocache', 'JPN submission POST');
        nocache_headers();
        $action = (new AjaxRequest())->key('action', '', 'post');
        if ($action === self::ACTION) {
            $this->handle();
        }
        status_header(405);
        exit;
    }

    /** Accept an authorized POST and send the user back to the matching site page. */
    public function handle(): void
    {
        $request = new AjaxRequest();
        $type = $request->key('submission_type', '', 'post');
        $page = match ($type) {
            'event' => 'submit_event',
            'claim' => 'claim_profile',
            default => '',
        };
        if ($page === '' || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            status_header(405);
            return;
        }

        $result = 'failed';
        $flyer = 0;
        $nonce = $request->text('jpn_form_nonce', '', 'post');
        if (wp_verify_nonce($nonce, self::ACTION . '_' . $type)) {
            try {
                $form = $request->all('post');
                $payload = $this->input->validate($type, $form);
                $payload = (array) apply_filters(PluginMetadata::PREFIX . '_submission_origin', $payload, $type);
                $token = $request->raw('cf-turnstile-response', '', 'post');
                if (is_string($token) && $this->protection->allows($token, $payload['email'], $_SERVER)) {
                    if ($type === 'event') {
                        $flyer = (new SubmissionFlyer())->upload();
                        if ($flyer > 0) {
                            $payload['flyer_id'] = $flyer;
                        }
                    }
                    $this->workflow->submit($type, 'form:' . hash('sha256', $token), $payload);
                    $result = 'received';
                } else {
                    $result = 'protection';
                }
            } catch (InvalidArgumentException) {
                $result = 'invalid';
            } catch (Throwable) {
                $result = 'failed';
            }
        }

        if ($result !== 'received') {
            (new SubmissionFlyer())->discard($flyer);
        }
        $target = (string) apply_filters(PluginMetadata::PREFIX . '_submission_return_url', SubmissionConfig::page($page), $type);
        $host = $request->int('host_id', 0, 'post');
        if ($type === 'claim' && $host > 0) {
            $target = add_query_arg('claim_host', $host, $target);
        }
        wp_safe_redirect(add_query_arg('jpn_form', $result, $target) . '#jpn-submission-form', 303);
        exit;
    }

    /** Place a claim link on the current host's actual author profile. */
    public function claimLink(): void
    {
        if ($this->claimLinkPrinted || !is_author()) {
            return;
        }
        $host = get_queried_object();
        if (!$host instanceof WP_User || !in_array(HostRole::ROLE, $host->roles, true)) {
            return;
        }
        $this->claimLinkPrinted = true;
        $this->style();
        echo '<div class="jpn-profile-claim"><a class="jpn-submission-button" href="'
            . esc_url(add_query_arg('claim_host', $host->ID, SubmissionConfig::page('claim_profile'))) . '#jpn-submission-form">'
            . esc_html__('Claim this profile', PluginMetadata::SLUG) . '</a></div>';
    }

    /** Render plain HTML fields and an accessible status message without retaining personal data in URLs. */
    private function render(string $type, array $attributes): string
    {
        if (($attributes['style'] ?? '') !== 'none') {
            $this->style();
        }

        $message = match ((new AjaxRequest())->key('jpn_form', '', 'get')) {
            'received' => __('Thank you. We received your submission.', PluginMetadata::SLUG),
            'protection' => __('The security check could not be completed. Wait a few minutes and try again.', PluginMetadata::SLUG),
            'invalid' => __('Check the required fields, dates, and any flyer image, then try again.', PluginMetadata::SLUG),
            'failed' => __('We could not verify the submission. Reload the page and try again.', PluginMetadata::SLUG),
            default => '',
        };
        $html = '<section id="jpn-submission-form" class="jpn-submission jpn-submission--' . esc_attr($type) . '">';
        if ($message !== '') {
            $html .= '<p class="jpn-submission-status" role="status">' . esc_html($message) . '</p>';
        }

        $widget = $this->protection->widget();
        if ($widget === '') {
            return $html . '<p role="status">' . esc_html__('This form is temporarily unavailable.', PluginMetadata::SLUG) . '</p></section>';
        }

        if ($type === 'event') {
            $html .= '<p class="jpn-submission-note">' . esc_html__('If you post your events on Instagram, please skip this form. We pick up those events automatically.', PluginMetadata::SLUG) . '</p>';
        }

        $html .= '<form method="post" enctype="multipart/form-data" data-jpn-submission="' . esc_attr($type) . '" action="' . esc_url(home_url('/' . self::PATH . '/')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . '<input type="hidden" name="submission_type" value="' . esc_attr($type) . '">'
            . wp_nonce_field(self::ACTION . '_' . $type, 'jpn_form_nonce', false, false)
            . $this->field('name', __('Your name', PluginMetadata::SLUG), 'text', true, 200)
            . $this->field('email', __('Your email', PluginMetadata::SLUG), 'email', true, 254)
            . $this->field('phone', __('Phone', PluginMetadata::SLUG), 'tel', $type === 'claim', 60)
            . ($type === 'event' ? $this->eventFields() : $this->claimFields())
            . $widget . '<button class="jpn-submission-button" type="submit">'
            . esc_html($type === 'event' ? __('Submit event', PluginMetadata::SLUG) : __('Send claim', PluginMetadata::SLUG))
            . '</button></form></section>';
        return $html;
    }

    /** Keep the article and email fields explicit on the event form. */
    private function eventFields(): string
    {
        return $this->field('title', __('Event title', PluginMetadata::SLUG), 'text', true, 200)
            . $this->field('host_name', __('Host or organization', PluginMetadata::SLUG), 'text', false, 200)
            . '<p class="jpn-submission-note">' . esc_html(sprintf(__('Use local event times (%s).', PluginMetadata::SLUG), wp_timezone_string())) . '</p>'
            . $this->field('start_date', __('Start date and time', PluginMetadata::SLUG), 'datetime-local', true, 40)
            . $this->field('end_date', __('End date and time', PluginMetadata::SLUG), 'datetime-local', false, 40)
            . $this->field('location_name', __('Venue', PluginMetadata::SLUG), 'text', false, 200)
            . $this->field('location_address', __('Venue address', PluginMetadata::SLUG), 'text', false, 300)
            . $this->field('external_url', __('RSVP or event website', PluginMetadata::SLUG), 'url', false, 2048)
            . '<label>' . esc_html__('Flyer image (optional, up to 3 MB)', PluginMetadata::SLUG)
            . '<input type="file" name="flyer" accept="image/jpeg,image/png,image/webp"></label>'
            . '<label>' . esc_html__('Description', PluginMetadata::SLUG) . '<textarea name="description" maxlength="8000" rows="5"></textarea></label>';
    }

    /** Preselect only an existing host and provide a manual organization field for new requests. */
    private function claimFields(): string
    {
        $id = (new AjaxRequest())->int('claim_host', 0, 'get');
        $host = $id > 0 ? get_userdata($id) : null;
        $host = $host && in_array(HostRole::ROLE, $host->roles, true) ? $host : null;
        return '<input type="hidden" name="host_id" value="' . esc_attr((string) ($host->ID ?? 0)) . '">'
            . $this->field('organization', __('Organization', PluginMetadata::SLUG), 'text', true, 200, $host->display_name ?? '')
            . $this->field('role', __('Your role at the organization', PluginMetadata::SLUG), 'text', true, 120)
            . $this->field('website', __('Organization website', PluginMetadata::SLUG), 'url', false, 2048)
            . '<label>' . esc_html__('Message (optional)', PluginMetadata::SLUG) . '<textarea name="message" maxlength="4000" rows="4"></textarea></label>';
    }

    /** Render one semantically labeled form control. */
    private function field(string $name, string $label, string $type, bool $required, int $length, string $value = ''): string
    {
        return '<label>' . esc_html($label) . '<input type="' . esc_attr($type) . '" name="'
            . esc_attr($name) . '" value="' . esc_attr($value) . '"' . ($required ? ' required' : '')
            . ' maxlength="' . $length . '"></label>';
    }

    /** Load the submission layout only when a form or host CTA is visible. */
    private function style(): void
    {
        wp_enqueue_style('hexa-jpn-submissions', HEXA_JPN_TOOLS_PLUGIN_URL . 'assets/submissions.css', [], PluginMetadata::VERSION);
    }
}
