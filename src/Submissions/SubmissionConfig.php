<?php
/** Resolves the current site's submission settings and public pages. */

declare(strict_types=1);

namespace Hexa\JpnTools\Submissions;

use Hexa\JpnTools\Pages\PageTypes;
use Hexa\JpnTools\PluginMetadata;

final class SubmissionConfig
{
    public const COLLECTION = 'jpn_submissions';
    public const ENABLED = PluginMetadata::PREFIX . '_submissions_enabled';
    public const REVIEWER = PluginMetadata::PREFIX . '_submission_reviewer';
    public const CODE_URL = PluginMetadata::PREFIX . '_submission_code_url';
    public const CODE_CREDENTIAL = 'submission_code_key';

    /** Keep public forms off until enabled on this site. */
    public static function enabled(): bool
    {
        return (bool) get_option(self::ENABLED, false);
    }

    /** Resolve the city review email from this site's configuration. */
    public static function reviewer(): string
    {
        $email = strtolower((string) get_option(self::REVIEWER, ''));
        return is_email($email) ? $email : '';
    }

    /** Normalize the domain used by the Code signature and site sender. */
    public static function domain(): string
    {
        $host = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    /** Resolve the selected page or its catalog fallback for links in forms and email. */
    public static function page(string $key): string
    {
        $id = PageTypes::manager()->resolve_page_id($key);
        if ($id > 0) {
            return (string) get_permalink($id);
        }
        $page = PageTypes::definitions()[$key] ?? null;
        return $page === null ? '' : home_url('/' . $page['slug'] . '/');
    }

    /** Use the standard sign-in entry until the city's branded portal is enabled. */
    public static function login(): string
    {
        return (string) apply_filters(PluginMetadata::PREFIX . '_host_login_url', wp_login_url());
    }
}
