<?php

namespace NextDeveloper\Marketplace\Services;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use NextDeveloper\Commons\Common\Cache\CacheHelper;
use NextDeveloper\Commons\Common\Enums\GenericErrorCodes;
use NextDeveloper\Commons\Database\GlobalScopes\LimitScope;
use NextDeveloper\Commons\Exceptions\NotAllowedException;
use NextDeveloper\Commons\Exceptions\NotFoundException;
use NextDeveloper\IAM\Database\Scopes\AuthorizationScope;
use NextDeveloper\Marketplace\Database\Models\Markets;
use NextDeveloper\Marketplace\Database\Models\Products;
use NextDeveloper\Marketplace\Helpers\MarketAccess;
use NextDeveloper\Marketplace\Helpers\MarketPolicies;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The policies of a market (leo4#1567): after-sales introduction, support content, refund policy and EULA, each a
 * text and/or one PDF, written once and used by every product of the market that has no version of its own.
 * ProductPoliciesService decides what applies to a product.
 *
 * Readable by everyone who can see the market; changed only by the account that owns it (MarketAccess).
 */
class MarketPoliciesService
{
    public const TAG = 'marketplace-market-document';

    /**
     * @return array{can_edit: bool, accepts_text: bool, policies: list<array<string, mixed>>}
     *
     * @throws NotFoundException
     */
    public static function get(string $marketRef): array
    {
        return self::present(self::market($marketRef));
    }

    /**
     * Saves the given texts; policies that are not in $texts are left alone, a blank text removes it.
     *
     * @param  array<string, string|null>  $texts  policy type => text
     * @return array{can_edit: bool, accepts_text: bool, policies: list<array<string, mixed>>}
     *
     * @throws NotAllowedException|NotFoundException
     */
    public static function saveTexts(string $marketRef, array $texts): array
    {
        $market = self::ownedMarket($marketRef);
        $values = [];

        foreach (MarketPolicies::COLUMNS as $type => $column) {
            if (array_key_exists($type, $texts)) {
                $values[$column] = MarketPolicies::textOrNull($texts[$type]);
            }
        }

        if ($values !== []) {
            if (! self::acceptsText($market)) {
                throw new HttpResponseException(response()->json([
                    'message' => 'Policy texts cannot be saved on this installation yet. You can attach a PDF instead.',
                    'code' => GenericErrorCodes::VALIDATION_FAILED,
                ], 503));
            }

            // MarketAccess has decided. A model save would go through the observer, which refuses a public market
            // to everyone but the user who created it.
            Markets::withoutGlobalScope(AuthorizationScope::class)
                ->withoutGlobalScope(LimitScope::class)
                ->where('id', $market->id)
                ->update($values);

            CacheHelper::deleteKeys(Markets::class, $market->uuid);
        }

        return self::present($market->refresh());
    }

    /**
     * Stores the PDF as the market's document of the policy, replacing the current one.
     *
     * @return array{can_edit: bool, accepts_text: bool, policies: list<array<string, mixed>>}
     *
     * @throws NotAllowedException|NotFoundException
     */
    public static function uploadDocument(string $marketRef, string $type, UploadedFile $file, ?string $name = null): array
    {
        ProductPoliciesService::assertType($type);

        $market = self::ownedMarket($marketRef);

        DocumentFilesService::store($market, self::TAG, $type, $file, $name);

        return self::present($market);
    }

    /**
     * Removes the market's PDF of the policy. Products without their own version stop showing it at once.
     *
     * @return array{can_edit: bool, accepts_text: bool, policies: list<array<string, mixed>>}
     *
     * @throws NotAllowedException|NotFoundException
     */
    public static function removeDocument(string $marketRef, string $type): array
    {
        ProductPoliciesService::assertType($type);

        $market = self::ownedMarket($marketRef);

        foreach (DocumentFilesService::query(Markets::class, [$market])->get() as $media) {
            if (DocumentFilesService::typeOf($media, [$type]) === $type) {
                DocumentFilesService::purge($media);
            }
        }

        return self::present($market);
    }

    /**
     * Streams the market's PDF of the policy to anyone who can see the market.
     *
     * @throws NotFoundException
     */
    public static function download(string $marketRef, string $type): StreamedResponse
    {
        ProductPoliciesService::assertType($type);

        $market = self::market($marketRef);
        $document = ProductPoliciesService::documentsByOwner(Markets::class, [$market])[$market->id][$type] ?? null;

        if (! $document) {
            throw new NotFoundException('This policy has no document.');
        }

        return DocumentFilesService::stream($document);
    }

    // ------------------------------------------------------------------------------------------------------------

    /**
     * @return array{can_edit: bool, accepts_text: bool, policies: list<array<string, mixed>>}
     */
    private static function present(Markets $market): array
    {
        $canEdit = MarketAccess::allows($market, 'update');
        $documents = ProductPoliciesService::documentsByOwner(Markets::class, [$market])[$market->id] ?? [];
        $overrides = $canEdit ? self::overrideCounts($market) : [];
        $policies = [];

        foreach (MarketPolicies::COLUMNS as $type => $column) {
            $policies[] = [
                'type' => $type,
                'text' => MarketPolicies::textOrNull($market->getAttributes()[$column] ?? null),
                'document' => ProductPoliciesService::documentPayload($documents[$type] ?? null),
            ] + ($canEdit ? ['override_count' => $overrides[$type]] : []);
        }

        return ['can_edit' => $canEdit, 'accepts_text' => self::acceptsText($market), 'policies' => $policies];
    }

    /**
     * How many products of the market have their own version of each policy, so the owner knows which products a
     * change here does not reach. Counts texts the way the resolver reads them, close enough for a hint: a text
     * made only of empty markup counts as one.
     *
     * @return array<string, int>
     */
    private static function overrideCounts(Markets $market): array
    {
        $counts = [];

        foreach (MarketPolicies::COLUMNS as $type => $column) {
            $counts[$type] = Products::withoutGlobalScope(AuthorizationScope::class)
                ->withoutGlobalScope(LimitScope::class)
                ->where('marketplace_market_id', $market->id)
                ->where(function ($query) use ($type, $column) {
                    $query->whereRaw("btrim(coalesce($column, ''), E' \\t\\r\\n') <> ''")
                        ->orWhereExists(fn ($documents) => $documents->select(DB::raw(1))
                            ->from('common_media')
                            ->whereColumn('common_media.object_id', 'marketplace_products.id')
                            ->whereColumn('common_media.iam_account_id', 'marketplace_products.iam_account_id')
                            ->where('common_media.object_type', Products::class)
                            ->where('common_media.collection_name', DocumentFilesService::COLLECTION)
                            ->whereRaw('? = any(common_media.tags)', [$type])
                            ->whereNull('common_media.deleted_at'));
                })
                ->count();
        }

        return $counts;
    }

    /**
     * Whether the text columns exist (schemas/2026_12_21_market_policies.sql has been run).
     */
    private static function acceptsText(Markets $market): bool
    {
        return array_key_exists(MarketPolicies::COLUMNS[MarketPolicies::EULA], $market->getAttributes());
    }

    /**
     * Goes through Markets' AuthorizationScope: a market the caller cannot see is not found.
     *
     * @throws NotFoundException
     */
    private static function market(string $ref): Markets
    {
        $market = Markets::withoutGlobalScope(LimitScope::class)->where('uuid', $ref)->first();

        if (! $market) {
            throw new NotFoundException('Market not found.');
        }

        return $market;
    }

    /**
     * @throws NotAllowedException|NotFoundException
     */
    private static function ownedMarket(string $ref): Markets
    {
        $market = self::market($ref);

        if (! MarketAccess::allows($market, 'update')) {
            throw new NotAllowedException('Only the account that owns this market can change its policies.');
        }

        return $market;
    }
}
