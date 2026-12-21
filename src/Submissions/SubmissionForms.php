<?php
/** Renders and handles the two site-local submission forms. */

declare(strict_types=1);

namespace Hexa\JpnTools\Submissions;

use Hexa\JpnTools\Admin\HostRole;
use Hexa\JpnTools\Hosts\HostAvatar;
use Hexa\JpnTools\PluginMetadata;
use Hexa\JpnTools\Rest\HostController;
use Hexa\JpnTools\Shortcodes\ShortcodeCatalog;
use Hexa\JpnTools\VerifiedProfiles\Entries;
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

        $hostId = $type === 'claim' ? SubmissionInput::claimHostId($request->raw('host_id', '0', 'post')) : 0;
        $result = $hostId === null ? 'invalid' : 'failed';
        $flyer = 0;
        $nonce = $request->text('jpn_form_nonce', '', 'post');
        // Summary: bind the claim nonce to the host displayed by WordPress.
        // Issue: the editable form could submit a host ID different from the profile shown.
        // Solution: verify the nonce for this exact ID before resolving the current host and accepting the claim.
        if ($hostId !== null && wp_verify_nonce($nonce, $this->nonceAction($type, $hostId))) {
            try {
                $form = $request->all('post');
                $payload = $this->input->validate($type, $form);
                $payload = (array) apply_filters(PluginMetadata::PREFIX . '_submission_origin', $payload, $type);
                $token = $request->raw('cf-turnstile-response', '', 'post');
                if (is_string($token) && $this->protection->allows($token, $payload['email'], $_SERVER)) {
                    if ($type === 'event') {
                        $flyer = (new SubmissionFlyer())->upload();
                        $payload['flyer_id'] = $flyer;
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
        if ($type === 'claim' && $hostId > 0) {
            $target = add_query_arg('claim_host', $hostId, $target);
        }
        wp_safe_redirect(add_query_arg('jpn_form', $result, $target) . '#jpn-submission-form', 303);
        exit;
    }

    /** Place the existing JPN claim link on the host's public page. */
    public function claimLink(): void
    {
        if ($this->claimLinkPrinted) {
            return;
        }
        // Summary: keep the same claim form reachable after the author redirect.
        // Issue: a managed single host page has a post as its queried object, not a user.
        // Solution: resolve only the linked host on enabled sites and keep the author fallback.
        $host = is_author() ? get_queried_object() : null;
        if (is_singular('host') && has_action('hexa_jpn_tools_prepare_host_links')) {
            $id = (int) get_post_meta(get_queried_object_id(), Entries::SOURCE, true);
            if ($id && $id === (int) get_post_field('post_author', get_queried_object_id())) {
                $host = get_userdata($id);
            }
        }
        if (!$host instanceof WP_User || !in_array(HostRole::ROLE, $host->roles, true)) {
            return;
        }
        $this->claimLinkPrinted = true;
        $this->style();
        echo '<div class="jpn-profile-claim"><a class="jpn-submission-button" href="'
            . esc_url(SubmissionConfig::claimUrl($host->ID)) . '">'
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
            'invalid' => $type === 'event'
                ? __('Enter your name and a valid email, then upload a JPG, PNG, or WebP flyer up to 10 MB. Include the country code if you enter a WhatsApp number.', PluginMetadata::SLUG)
                : __('Check the required fields and enter a valid Instagram profile or @handle.', PluginMetadata::SLUG),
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
            $whatsApp = SubmissionConfig::whatsAppContact();
            if ($whatsApp !== '') {
                /* translators: %s: site WhatsApp number linked to the chat. */
                $html .= '<p class="jpn-submission-note">' . sprintf(esc_html__('You can also send your event on WhatsApp at %s.', PluginMetadata::SLUG), $whatsApp) . '</p>';
            }
        }

        $host = $type === 'claim'
            ? SubmissionInput::claimHost(SubmissionInput::claimHostId((new AjaxRequest())->raw('claim_host', '0', 'get')) ?? 0)
            : null;
        $html .= '<form method="post" enctype="multipart/form-data" data-jpn-submission="' . esc_attr($type) . '" action="' . esc_url(home_url('/' . self::PATH . '/')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . '<input type="hidden" name="submission_type" value="' . esc_attr($type) . '">'
            . wp_nonce_field($this->nonceAction($type, $host->ID ?? 0), 'jpn_form_nonce', false, false)
            . ($type === 'claim' ? $this->claimOrganization($host) : '')
            . $this->field('name', __('Your name', PluginMetadata::SLUG), 'text', true, 200)
            . $this->field('email', __('Your email', PluginMetadata::SLUG), 'email', true, 254)
            . ($type === 'event' ? $this->eventFields() : $this->claimFields($host))
            . $widget . '<button class="jpn-submission-button" type="submit">'
            . esc_html($type === 'event' ? __('Submit event', PluginMetadata::SLUG) : __('Send claim', PluginMetadata::SLUG))
            . '</button></form></section>';
        return $html;
    }

    /** Ask for the flyer and give the sender one place to supply any missing facts. */
    private function eventFields(): string
    {
        return $this->field('whatsapp_number', __('WhatsApp number (optional, include country code)', PluginMetadata::SLUG), 'tel', false, 32)
            . '<label>' . esc_html__('Event flyer (image, up to 10 MB)', PluginMetadata::SLUG)
            . '<input type="file" name="flyer" accept="image/jpeg,image/png,image/webp" required></label>'
            . '<div><label for="jpn-event-description">' . esc_html__('Description / additional information', PluginMetadata::SLUG) . '</label>'
            . '<p id="jpn-event-description-help" class="jpn-submission-note">'
            . esc_html__('Your flyer should show the event name, date, start and end times, venue name and address, host or organizer, RSVP or ticket link, and price. Write anything the flyer leaves out or that can’t be worked out from it below.', PluginMetadata::SLUG)
            . '</p><textarea id="jpn-event-description" name="description" aria-describedby="jpn-event-description-help" maxlength="8000" rows="5"></textarea></div>';
    }

    /**
     * Summary: show the organization choice before asking for the claimant's details.
     * Issue: the selected organization stayed editable and the manual help applied to both paths.
     * Solution: show the site's host identity for a valid selection and place the help next to the manual field.
     */
    private function claimOrganization(?WP_User $host): string
    {
        $hidden = '<input type="hidden" name="host_id" value="' . esc_attr((string) ($host->ID ?? 0)) . '">';
        if ($host === null) {
            return $hidden . '<div>'
                . $this->field('organization', __('Organization', PluginMetadata::SLUG), 'text', true, 200, '', 'jpn-claim-organization-help')
                . '<p id="jpn-claim-organization-help" class="jpn-claim-help">'
                . esc_html__('Not listed? Enter your organization’s name above and we’ll set up its profile.', PluginMetadata::SLUG)
                . '</p></div>';
        }

        $avatar = HostAvatar::url($host->ID);
        $media = $avatar !== ''
            ? '<img src="' . esc_url($avatar) . '" alt="" width="56" height="56">'
            : '<span aria-hidden="true">' . esc_html(HostAvatar::initials($host->display_name)) . '</span>';
        /* translators: %s: public name of the selected organization. */
        $heading = sprintf(esc_html__('You are claiming: %s', PluginMetadata::SLUG), esc_html($host->display_name));
        return $hidden . '<div class="jpn-claim-selection"><div class="jpn-claim-avatar">' . $media . '</div>'
            . '<div><p class="jpn-claim-name">' . $heading . '</p>'
            . '<a class="jpn-claim-change" href="' . esc_url(SubmissionConfig::claimUrl()) . '">'
            . esc_html__('Not you? Choose another organization', PluginMetadata::SLUG) . '</a></div></div>';
    }

    /** Collect contact and optional details using the same claim fields for both modes. */
    private function claimFields(?WP_User $host): string
    {
        $instagram = $host ? (string) (HostController::summary($host)['instagram_handle'] ?? '') : '';
        return $this->field('phone', __('Phone', PluginMetadata::SLUG), 'tel', true, 60)
            . $this->field('instagram', __('Instagram profile (@handle or URL)', PluginMetadata::SLUG), 'text', true, 2048, $instagram !== '' ? '@' . $instagram : '')
            . $this->field('website', __('Organization website', PluginMetadata::SLUG), 'url', false, 2048)
            . '<label>' . esc_html__('Message (optional)', PluginMetadata::SLUG) . '<textarea name="message" maxlength="4000" rows="4"></textarea></label>';
    }

    /** Scope the existing WordPress nonce to the selected host where a claim has one. */
    private function nonceAction(string $type, int $hostId): string
    {
        return self::ACTION . '_' . $type . ($hostId > 0 ? '_' . $hostId : '');
    }

    /** Render one visibly labeled form control and associate its help where provided. */
    private function field(string $name, string $label, string $type, bool $required, int $length, string $value = '', string $helpId = ''): string
    {
        return '<label>' . esc_html($label) . '<input type="' . esc_attr($type) . '" name="'
            . esc_attr($name) . '" value="' . esc_attr($value) . '"' . ($required ? ' required' : '')
            . ' maxlength="' . $length . '"'
            . ($helpId !== '' ? ' aria-describedby="' . esc_attr($helpId) . '"' : '') . '></label>';
    }

    /** Load the submission layout only when a form or host CTA is visible. */
    private function style(): void
    {
        wp_enqueue_style('hexa-jpn-submissions', HEXA_JPN_TOOLS_PLUGIN_URL . 'assets/submissions.css', [], PluginMetadata::VERSION);
    }
}
