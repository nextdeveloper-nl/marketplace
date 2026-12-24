<?php

namespace NextDeveloper\Marketplace\Helpers;

use Illuminate\Support\Str;

/**
 * leo4#1480: rules of a market's website connection that need no database - the public key, which browser
 * origins may call the website endpoints, and the shape of a plan as the website sees it.
 */
final class MarketWebsite
{
    public const KEY_PREFIX = 'mw_';

    public const KEY_LENGTH = 40;

    public const MAX_EXTRA_ORIGINS = 10;

    public const DEFAULT_PER_PAGE = 24;

    public const MAX_PER_PAGE = 100;

    /**
     * A new public key. Random enough that it cannot be guessed; it is the only thing that finds a market.
     */
    public static function generateKey(): string
    {
        return self::KEY_PREFIX.Str::random(self::KEY_LENGTH);
    }

    /**
     * Whether the string looks like a key at all, so junk is turned away before any query.
     */
    public static function isWellFormedKey(mixed $key): bool
    {
        return is_string($key)
            && preg_match('/^'.self::KEY_PREFIX.'[A-Za-z0-9]{'.self::KEY_LENGTH.'}\z/', $key) === 1;
    }

    /**
     * The origin (scheme://host[:port]) of an http(s) address, lowercased; null when it is not one.
     */
    public static function originOf(?string $url): ?string
    {
        if (! is_string($url) || trim($url) === '') {
            return null;
        }

        $parts = parse_url(trim($url));

        if (! is_array($parts) || empty($parts['host']) || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return null;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $origin = strtolower($parts['scheme']).'://'.strtolower($parts['host']);

        if (isset($parts['port'])) {
            $origin .= ':'.$parts['port'];
        }

        return $origin;
    }

    /**
     * Whether a seller typed a usable website address: an http(s) address of a real host (a domain with a
     * letter TLD, localhost or an IP) with nothing after the host and port but an optional trailing slash.
     * Refuses glued or partial input such as "https://shop.comhttps://www.shop.com" or "https://shop.com/store".
     */
    public static function isWebsiteAddress(?string $url): bool
    {
        if (! self::isCleanAddress($url)) {
            return false;
        }

        $origin = self::originOf($url);

        return $origin !== null
            && strtolower(rtrim(trim($url), '/')) === $origin
            && self::isRealHost((string) parse_url(trim($url), PHP_URL_HOST));
    }

    /**
     * Every origin allowed to call the website endpoints from a browser: the website itself, its www / bare twin,
     * and the extra origins the seller listed (staging sites, a second domain).
     *
     * @param  array<int, string>|null  $extraOrigins
     * @return list<string>
     */
    public static function allowedOrigins(?string $websiteUrl, ?array $extraOrigins): array
    {
        $origins = [];

        foreach (array_merge([$websiteUrl], $extraOrigins ?? []) as $url) {
            $origin = self::originOf(is_string($url) ? $url : null);

            if ($origin === null) {
                continue;
            }

            $origins[] = $origin;
            $origins[] = self::wwwTwin($origin);
        }

        return array_values(array_unique($origins));
    }

    /**
     * Whether a request may be answered. A request without an Origin header comes from a server (a feed reader,
     * the seller's backend) or from a same-origin page and is allowed: the key is what scopes it. A browser always
     * sends Origin on a cross-site call and page scripts cannot change it, so another site cannot reuse the key
     * from its visitors' browsers.
     *
     * @param  list<string>  $allowedOrigins
     */
    public static function allowsOrigin(array $allowedOrigins, ?string $requestOrigin): bool
    {
        if ($requestOrigin === null || trim($requestOrigin) === '') {
            return true;
        }

        $origin = self::originOf($requestOrigin);

        return $origin !== null && in_array($origin, $allowedOrigins, true);
    }

    /**
     * The page size a caller asked for, kept between 1 and MAX_PER_PAGE.
     */
    public static function perPage(mixed $requested): int
    {
        $perPage = filter_var($requested, FILTER_VALIDATE_INT);

        if ($perPage === false || $perPage === null) {
            return self::DEFAULT_PER_PAGE;
        }

        return max(1, min(self::MAX_PER_PAGE, $perPage));
    }

    /**
     * A plan as the website shows it. Stock is only a count when the plan keeps one (StockLedger::UNLIMITED and
     * null mean the seller does not count stock).
     *
     * @param  array{uuid: string, name: ?string, sku: ?string, price: mixed, currency: ?string, offering_type: ?string, billing_period: ?string, stock_status: ?string, quantity_in_inventory: ?int, expected_arrival_at: ?string, specifications?: ?string}  $plan
     * @return array{id: string, name: ?string, sku: ?string, price: ?string, currency: ?string, offering_type: ?string, billing_period: ?string, stock_status: string, in_stock: bool, quantity: ?int, expected_arrival_at: ?string, specifications: ?string}
     */
    public static function planPayload(array $plan): array
    {
        $quantity = $plan['quantity_in_inventory'];
        $counted = $quantity !== null && (int) $quantity !== StockLedger::UNLIMITED;
        $status = $plan['stock_status'] ?: ($counted && (int) $quantity <= 0 ? 'out_of_stock' : 'in_stock');

        return [
            'id' => $plan['uuid'],
            'name' => $plan['name'],
            'sku' => $plan['sku'],
            'price' => self::price($plan['price']),
            'currency' => $plan['currency'],
            'offering_type' => $plan['offering_type'],
            'billing_period' => $plan['billing_period'],
            'stock_status' => $status,
            'in_stock' => $status === 'in_stock' && (! $counted || (int) $quantity > 0),
            'quantity' => $counted ? max(0, (int) $quantity) : null,
            'expected_arrival_at' => $plan['expected_arrival_at'],
            'specifications' => self::specifications($plan['specifications'] ?? null),
        ];
    }

    /**
     * leo4#1582: the plan's specifications as written (plain text, line breaks kept, the website escapes it);
     * null when empty so the website can hide the section.
     */
    public static function specifications(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));

        return $text === '' ? null : $text;
    }

    /**
     * The lowest price among the plans, with its currency; null when no plan has a price.
     *
     * @param  list<array{price: ?string, currency: ?string}>  $plans
     * @return array{amount: string, currency: ?string}|null
     */
    public static function startingPrice(array $plans): ?array
    {
        $lowest = null;

        foreach ($plans as $plan) {
            if ($plan['price'] === null) {
                continue;
            }

            if ($lowest === null || (float) $plan['price'] < (float) $lowest['amount']) {
                $lowest = ['amount' => $plan['price'], 'currency' => $plan['currency']];
            }
        }

        return $lowest;
    }

    /**
     * Link to a product on the seller website: the product page template with {slug} (the product's slug, or its id
     * when it has none - synced products often have no slug) and {id} filled in, or the website itself when the
     * seller gave no template.
     */
    public static function productLink(?string $websiteUrl, ?string $productUrlTemplate, ?string $slug, string $id): ?string
    {
        if (! self::hasPlaceholder($productUrlTemplate)) {
            return $websiteUrl;
        }

        return str_replace(
            ['{slug}', '{id}'],
            [rawurlencode($slug !== null && $slug !== '' ? $slug : $id), rawurlencode($id)],
            $productUrlTemplate
        );
    }

    /**
     * Whether a product page template is usable: an http(s) address with {slug} or {id} in it.
     */
    public static function isValidProductUrlTemplate(?string $template): bool
    {
        if (! self::hasPlaceholder($template) || ! self::isCleanAddress($template)) {
            return false;
        }

        $address = str_replace(['{slug}', '{id}'], 'x', $template);

        return self::originOf($address) !== null && self::isRealHost((string) parse_url(trim($address), PHP_URL_HOST));
    }

    /**
     * No whitespace inside and exactly one "://", so two addresses pasted into one field are refused.
     */
    private static function isCleanAddress(?string $url): bool
    {
        return is_string($url)
            && preg_match('/\s/', trim($url)) === 0
            && substr_count($url, '://') === 1;
    }

    private static function isRealHost(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));

        if ($host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        return filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            && preg_match('/\.[a-z]{2,63}\z/', $host) === 1;
    }

    private static function hasPlaceholder(?string $template): bool
    {
        return is_string($template) && (str_contains($template, '{slug}') || str_contains($template, '{id}'));
    }

    private static function price(mixed $price): ?string
    {
        if ($price === null || $price === '' || ! is_numeric($price)) {
            return null;
        }

        return number_format((float) $price, 2, '.', '');
    }

    private static function wwwTwin(string $origin): string
    {
        [$scheme, $hostAndPort] = explode('://', $origin, 2);

        return str_starts_with($hostAndPort, 'www.')
            ? $scheme.'://'.substr($hostAndPort, 4)
            : $scheme.'://www.'.$hostAndPort;
    }
}
