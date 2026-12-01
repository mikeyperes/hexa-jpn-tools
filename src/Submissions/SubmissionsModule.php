<?php
/** Wires submissions, email editing, review actions and schema on sites that opt in. */

declare(strict_types=1);

namespace Hexa\JpnTools\Submissions;

use Hexa\JpnTools\Admin\Dashboard;
use Hexa\JpnTools\Events\EventDates;
use Hexa\JpnTools\Hosts\ClaimApproval;
use Hexa\JpnTools\Hosts\ClaimPassword;
use Hexa\JpnTools\PluginMetadata;
use Hexa\PluginCore\FrontendForms\ModeratedSubmissions;
use Hexa\PluginCore\FrontendForms\SubmissionStore;

final class SubmissionsModule
{
    private const SCHEMA = PluginMetadata::PREFIX . '_submissions_schema';
    private static ?SubmissionWorkflow $workflow = null;

    /** Register the site's public and staff surfaces when submissions are enabled. */
    public function register(): void
    {
        if (!SubmissionConfig::enabled()) {
            return;
        }

        $base = new SubmissionStore();
        $store = $base->moderated(SubmissionConfig::COLLECTION);
        $resets = new ClaimPassword();
        $claims = new ClaimApproval($store);
        $flags = new SubmissionFlags($store);
        $emails = new SubmissionEmails($resets);
        $input = new SubmissionInput(new EventDates());
        $workflow = new SubmissionWorkflow($store, $emails, $flags, $claims, new CodeDelivery(), $input);
        self::$workflow = $workflow;
        $admin = new SubmissionAdmin($store, $workflow, $emails, $flags);

        add_action('init', static function () use ($base, $store): void {
            self::install($base, $store);
        }, 30);
        $resets->register();
        $claims->register();
        $emails->register();
        $workflow->register();
        $admin->register();
        (new SubmissionForms($input, new SubmissionProtection($base), $workflow))->register();
        (new InboundEmail($input, $store, $workflow))->register();

        add_filter(Dashboard::TABS_FILTER, static fn (array $tabs): array => $tabs + [
            'submissions' => __('Submissions', PluginMetadata::SLUG),
            'emails' => __('Emails', PluginMetadata::SLUG),
        ]);
        add_filter('hexa_jpn_tools_dashboard_tab_groups', static function (array $groups): array {
            array_unshift($groups, ['label' => __('Submissions', PluginMetadata::SLUG), 'tabs' => ['submissions', 'emails']]);
            return $groups;
        });
        add_filter(Dashboard::RENDER_FILTER, static function (bool $rendered, string $tab) use ($admin, $emails): bool {
            if ($rendered || !in_array($tab, ['submissions', 'emails'], true)) {
                return $rendered;
            }
            $tab === 'submissions' ? $admin->render() : $emails->render();
            return true;
        }, 10, 2);
    }

    /** Let authenticated site integrations feed the same enabled workflow. */
    public static function workflow(): ?SubmissionWorkflow
    {
        return self::$workflow;
    }

    /** Install the shared storage only for enabled sites and only once per schema version. */
    private static function install(SubmissionStore $base, ModeratedSubmissions $store): void
    {
        if ((int) get_option(self::SCHEMA, 0) === 1) {
            return;
        }
        $base->install();
        if ($store->install()) {
            update_option(self::SCHEMA, 1, false);
        }
    }
}
