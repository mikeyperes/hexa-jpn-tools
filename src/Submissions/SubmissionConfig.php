<?php
/** Resolves the current site's submission settings and public pages. */

declare(strict_types=1);

namespace Hexa\JpnTools\Submissions;

use Hexa\JpnTools\Pages\PageTypes;
use Hexa\JpnTools\PluginMetadata;
use Hexa\PluginCore\Fields\Field;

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

    /** Link to the city’s directory or to the form for a selected host. */
    public static function claimUrl(int $hostId = 0): string
    {
        $url = self::page('claim_profile');
        return $hostId > 0 ? add_query_arg('claim_host', $hostId, $url) . '#jpn-submission-form' : $url;
    }

    /** Use the site's configured WordPress login for hosts and administrators. */
    public static function login(): string
    {
        return wp_login_url();
    }

    /** Link the public form to the city's existing direct WhatsApp contact. */
    public static function whatsAppContact(): string
    {
        $url = (string) Field::get('whatsapp_url', 'option');
        return preg_match('~\Ahttps://wa\.me/([1-9][0-9]{7,14})/?\z~Di', $url, $matches) === 1
            ? SubmissionWhatsApp::link($matches[1])
            : '';
    }
}
