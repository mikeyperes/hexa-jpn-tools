<?php
/** Validates an event submitter's WhatsApp number and formats its contact link. */

declare(strict_types=1);

namespace Hexa\JpnTools\Submissions;

use InvalidArgumentException;

/** Keep the stored number and its clickable display consistent across review surfaces. */
final class SubmissionWhatsApp
{
    /** Accept international numbers with familiar formatting and store only digits. */
    public static function normalize(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        $digits = preg_replace('/[ ().-]/', '', ltrim($value, '+'));
        if (preg_match('/\A\+?[0-9 ().-]+\z/D', $value) !== 1 || self::url($digits) === '') {
            throw new InvalidArgumentException('Enter a WhatsApp number with its country code.');
        }
        return $digits;
    }

    /** Return a direct WhatsApp destination only for a valid stored number. */
    public static function url(string $digits): string
    {
        return preg_match('/\A[1-9][0-9]{7,14}\z/D', $digits) === 1 ? 'https://wa.me/' . $digits : '';
    }

    /** Present North American numbers with familiar spacing and include the country code. */
    public static function label(string $digits): string
    {
        $label = '+' . $digits;
        return preg_replace('/\A\+1(\d{3})(\d{3})(\d{4})\z/D', '+1 $1 $2 $3', $label);
    }

    /** Render a safe link for the submission dashboard and reviewer. */
    public static function link(string $digits): string
    {
        $url = self::url($digits);
        return $url === '' ? '' : '<a href="' . esc_url($url) . '">' . esc_html(self::label($digits)) . '</a>';
    }
}
