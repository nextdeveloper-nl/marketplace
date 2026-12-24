<?php

namespace NextDeveloper\Marketplace\Helpers;

/**
 * leo4#1584: the calendar page a product's "Book a demo" button opens (a Google Calendar appointment page,
 * Calendly, Microsoft Bookings, ...). Set per product, optional, https only.
 */
class DemoBookingUrl
{
    public const MAX_LENGTH = 2048;

    public const MESSAGE_NOT_HTTPS = 'The Book a demo link must start with https://.';

    public const MESSAGE_INVALID = 'The Book a demo link must be a full web address, for example https://calendly.com/your-name/demo.';

    /**
     * Empty input clears the link.
     */
    public static function normalize(mixed $url): ?string
    {
        if (! is_string($url)) {
            return null;
        }

        $url = trim($url);

        return $url === '' ? null : $url;
    }

    /**
     * The message to show on the field, or null when the link is acceptable (an empty link is: it clears it).
     */
    public static function problemWith(mixed $url): ?string
    {
        if ($url === null) {
            return null;
        }

        if (! is_string($url)) {
            return self::MESSAGE_INVALID;
        }

        $url = self::normalize($url);

        if ($url === null) {
            return null;
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) === 1 && stripos($url, 'https://') !== 0) {
            return self::MESSAGE_NOT_HTTPS;
        }

        if (stripos($url, 'https://') !== 0) {
            return self::MESSAGE_INVALID;
        }

        return self::isValid($url) ? null : self::MESSAGE_INVALID;
    }

    /**
     * An https address of a public host (a domain with a letter TLD; no localhost or IP), with no whitespace,
     * no user info and only one "://", so two addresses pasted into one field are refused.
     */
    public static function isValid(?string $url): bool
    {
        $url = self::normalize($url);

        if ($url === null
            || strlen($url) > self::MAX_LENGTH
            || preg_match('/\s/', $url) === 1
            || substr_count($url, '://') !== 1
            || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $parts = parse_url($url);

        if (! is_array($parts)
            || strtolower($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user'])
            || isset($parts['pass'])) {
            return false;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));

        return filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            && preg_match('/\.[a-z]{2,63}\z/', $host) === 1;
    }

    /**
     * Validation rule for the product create/update requests.
     *
     * @return array<int, mixed>
     */
    public static function rules(): array
    {
        return [
            'nullable',
            function (string $attribute, mixed $value, \Closure $fail) {
                $problem = self::problemWith($value);

                if ($problem !== null) {
                    $fail($problem);
                }
            },
        ];
    }
}
