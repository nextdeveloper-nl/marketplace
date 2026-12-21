<?php

namespace NextDeveloper\Marketplace\Helpers;

/**
 * The four buyer policies of a market (leo4#1567) and the one rule that decides which version applies to a
 * product. Pure: no database, no filesystem.
 *
 * The rule, per policy type: a product that has its own text OR its own PDF uses its own version, whole; otherwise
 * the market's version applies, whole. The two are never mixed (a product's own text is not shown next to the
 * market's PDF, which could contradict it).
 */
final class MarketPolicies
{
    public const AFTER_SALES = 'after_sales';

    public const SUPPORT = 'support';

    public const REFUND_POLICY = 'refund_policy';

    public const EULA = 'eula';

    /**
     * Policy type => text column, the same on marketplace_products and marketplace_markets.
     *
     * @var array<string, string>
     */
    public const COLUMNS = [
        self::AFTER_SALES => 'after_sales_introduction',
        self::SUPPORT => 'support_content',
        self::REFUND_POLICY => 'refund_policy',
        self::EULA => 'eula',
    ];

    /** Where the effective version of a policy comes from. */
    public const SOURCE_PRODUCT = 'product';

    public const SOURCE_MARKET = 'market';

    /**
     * @return list<string>
     */
    public static function types(): array
    {
        return array_keys(self::COLUMNS);
    }

    /**
     * The text, or null when a reader would see nothing: empty, whitespace, or the empty markup an editor leaves
     * behind (<p><br></p>). Texts are otherwise returned exactly as stored.
     */
    public static function textOrNull(mixed $text): ?string
    {
        if (! is_string($text)) {
            return null;
        }

        $visible = html_entity_decode(strip_tags($text, '<img><video><iframe><embed><object>'), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return preg_match('/[^\s\x{00A0}\x{200B}\x{FEFF}]/u', $visible) === 1 ? $text : null;
    }

    /**
     * The version of one policy that applies to a product.
     *
     * @template TDocument
     *
     * @param  TDocument|null  $productDocument
     * @param  TDocument|null  $marketDocument
     * @return array{source: string|null, text: string|null, document: TDocument|null}
     */
    public static function resolve(mixed $productText, mixed $productDocument, mixed $marketText, mixed $marketDocument): array
    {
        $productText = self::textOrNull($productText);

        if ($productText !== null || $productDocument !== null) {
            return ['source' => self::SOURCE_PRODUCT, 'text' => $productText, 'document' => $productDocument];
        }

        $marketText = self::textOrNull($marketText);

        if ($marketText !== null || $marketDocument !== null) {
            return ['source' => self::SOURCE_MARKET, 'text' => $marketText, 'document' => $marketDocument];
        }

        return ['source' => null, 'text' => null, 'document' => null];
    }
}
