<?php

namespace NextDeveloper\Marketplace\Services;

use Illuminate\Database\Eloquent\Model;
use NextDeveloper\Commons\Database\GlobalScopes\LimitScope;
use NextDeveloper\Commons\Database\Models\Media;
use NextDeveloper\Commons\Exceptions\NotAllowedException;
use NextDeveloper\Commons\Exceptions\NotFoundException;
use NextDeveloper\IAM\Database\Scopes\AuthorizationScope;
use NextDeveloper\Marketplace\Database\Models\Markets;
use NextDeveloper\Marketplace\Database\Models\Products;
use NextDeveloper\Marketplace\Database\Models\ProductsPerspective;
use NextDeveloper\Marketplace\Helpers\MarketPolicies;
use NextDeveloper\Marketplace\Helpers\ProductAccess;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The after-sales, support, refund policy and EULA that apply to a product (leo4#1567): the product's own version
 * when it has one, otherwise its market's.
 *
 * This is the ONE place that answers "which policy applies to this product". Every buyer surface (product page,
 * public website, a future checkout or order email) must read it from here and not from the product's columns,
 * which only hold the override. The rule itself is MarketPolicies::resolve().
 *
 * Overrides are the product's four text columns, as before, plus product documents of the four policy types.
 */
class ProductPoliciesService
{
    /**
     * The policies of a product for the API: what applies, and for the owner also the two versions behind it.
     *
     * @return list<array<string, mixed>>
     *
     * @throws NotFoundException
     */
    public static function forProduct(string $productRef): array
    {
        $product = self::product($productRef);
        $withLayers = ProductAccess::owns($product);

        return array_map(function (array $policy) use ($withLayers) {
            $payload = [
                'type' => $policy['type'],
                'source' => $policy['source'],
                'text' => $policy['text'],
                'document' => self::documentPayload($policy['document']),
            ];

            if ($withLayers) {
                foreach (['override', 'market_default'] as $layer) {
                    $payload[$layer] = [
                        'text' => $policy[$layer]['text'],
                        'document' => self::documentPayload($policy[$layer]['document']),
                    ];
                }
            }

            return $payload;
        }, array_values(self::effective([$product])[$product->id]));
    }

    /**
     * What applies to each of the given products, keyed by product id then policy type. Three queries at most,
     * however many products.
     *
     * Does not authorise: only pass products the reader may already see. A market that was deleted gives no
     * defaults; a private market does, because its policies are part of the product the reader can see.
     *
     * @param  iterable<Products|ProductsPerspective>  $products
     * @return array<int, array<string, array{type: string, source: string|null, text: string|null, document: Media|null, override: array{text: string|null, document: Media|null}, market_default: array{text: string|null, document: Media|null}}>>
     */
    public static function effective(iterable $products): array
    {
        $products = collect($products);

        if ($products->isEmpty()) {
            return [];
        }

        $markets = Markets::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->whereIn('id', $products->pluck('marketplace_market_id')->filter()->unique()->values()->all())
            ->get()
            ->keyBy('id');

        $productDocuments = self::documentsByOwner(Products::class, $products);
        $marketDocuments = self::documentsByOwner(Markets::class, $markets);

        $result = [];

        foreach ($products as $product) {
            $market = $markets->get($product->marketplace_market_id);

            foreach (MarketPolicies::COLUMNS as $type => $column) {
                $override = [
                    'text' => MarketPolicies::textOrNull($product->getAttributes()[$column] ?? null),
                    'document' => $productDocuments[$product->id][$type] ?? null,
                ];
                $default = [
                    // Null too while the market columns do not exist yet (schemas/2026_12_21_market_policies.sql).
                    'text' => MarketPolicies::textOrNull($market?->getAttributes()[$column] ?? null),
                    'document' => $market ? ($marketDocuments[$market->id][$type] ?? null) : null,
                ];

                $result[$product->id][$type] = ['type' => $type]
                    + MarketPolicies::resolve($override['text'], $override['document'], $default['text'], $default['document'])
                    + ['override' => $override, 'market_default' => $default];
            }
        }

        return $result;
    }

    /**
     * Drops the product's own version of a policy, text and PDF, so the market's applies again.
     *
     * @throws NotAllowedException|NotFoundException
     */
    public static function clearOverride(string $productRef, string $type): void
    {
        self::assertType($type);

        $product = self::product($productRef);

        if (! ProductAccess::owns($product)) {
            throw new NotAllowedException('Only the account that owns this product can change its policies.');
        }

        $column = MarketPolicies::COLUMNS[$type];

        // The text first: it goes through the product's own update rules, so a refusal keeps the PDF too.
        if ($product->getAttributes()[$column] !== null) {
            ProductsService::update($product->uuid, [$column => null]);
        }

        foreach (DocumentFilesService::query(Products::class, [$product])->get() as $media) {
            if (DocumentFilesService::typeOf($media, [$type]) === $type) {
                DocumentFilesService::purge($media);
            }
        }
    }

    /**
     * Streams the PDF of the policy that applies to the product, to anyone who can see the product.
     *
     * @throws NotFoundException
     */
    public static function download(string $productRef, string $type): StreamedResponse
    {
        return self::streamFor(self::product($productRef), $type);
    }

    /**
     * Same, for a product the caller has already checked the reader may see (the public product page).
     *
     * @throws NotFoundException
     */
    public static function streamFor(Products|ProductsPerspective $product, string $type): StreamedResponse
    {
        self::assertType($type);

        $document = self::effective([$product])[$product->id][$type]['document'];

        if (! $document) {
            throw new NotFoundException('This policy has no document.');
        }

        return DocumentFilesService::stream($document);
    }

    /**
     * What a reader may know about the file. No storage key, disk or address: it is read through the download
     * endpoints only.
     *
     * @return array{id: string, name: string|null, file_name: string|null, size: int|null, updated_at: string|null}|null
     */
    public static function documentPayload(?Media $media): ?array
    {
        return $media ? [
            'id' => $media->uuid,
            'name' => $media->name,
            'file_name' => $media->file_name,
            'size' => $media->size !== null ? (int) $media->size : null,
            'updated_at' => $media->created_at?->toIso8601String(),
        ] : null;
    }

    /**
     * Policy documents of the owners, keyed by owner id then type. The newest one wins if two uploads of a type
     * ever raced.
     *
     * @param  iterable<Model>  $owners
     * @return array<int, array<string, Media>>
     */
    public static function documentsByOwner(string $ownerClass, iterable $owners): array
    {
        $documents = [];

        foreach (DocumentFilesService::query($ownerClass, $owners)->get() as $media) {
            $type = DocumentFilesService::typeOf($media, MarketPolicies::types());

            if ($type) {
                $documents[$media->object_id][$type] = $media;
            }
        }

        return $documents;
    }

    /**
     * @throws NotFoundException
     */
    public static function assertType(string $type): void
    {
        if (! array_key_exists($type, MarketPolicies::COLUMNS)) {
            throw new NotFoundException('There is no such policy. Known policies: '.implode(', ', MarketPolicies::types()).'.');
        }
    }

    /**
     * Goes through Products' AuthorizationScope and ProductAccess: a product the caller cannot see is not found.
     *
     * @throws NotFoundException
     */
    private static function product(string $ref): Products
    {
        $product = ProductsService::getByRef($ref);

        if (! $product || ! ProductAccess::canRead($product)) {
            throw new NotFoundException('The product cannot be found.');
        }

        return $product;
    }
}
