<?php

namespace NextDeveloper\Marketplace\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use NextDeveloper\Commons\Database\Models\Media;
use NextDeveloper\Commons\Exceptions\NotAllowedException;
use NextDeveloper\Commons\Exceptions\NotFoundException;
use NextDeveloper\Marketplace\Database\Models\Products;
use NextDeveloper\Marketplace\Helpers\MarketPolicies;
use NextDeveloper\Marketplace\Helpers\ProductAccess;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Product documents (leo4#1398): typed PDF attachments of a product, such as its catalog (brochure) and its
 * user manual.
 *
 * A document is an ordinary Commons media row on the product, in collection `documents`, tagged
 * `marketplace-product-document` plus its type, with the type also in custom_properties.document_type. No table of
 * its own. Same pattern as the identity documents of the platform app.
 *
 * Storage and visibility: the file goes to a filesystem disk as a private object (config
 * marketplace.documents.disk) and has no public address. It is read back by streaming it through download(), which
 * lets anyone who can see the product read it: the owner account always, and every signed-in customer when the
 * product is public. Writes are for the account that owns the product only.
 *
 * One current version per type: uploading a type the product already has replaces it. The previous file is
 * deleted from the disk and its row soft deleted (no version history).
 */
class ProductDocumentsService
{
    public const COLLECTION = DocumentFilesService::COLLECTION;

    public const TAG = 'marketplace-product-document';

    public const TYPE_CATALOG = 'catalog';

    public const TYPE_USER_MANUAL = 'user_manual';

    /** @var array<int, string> */
    public const TYPES = [
        self::TYPE_CATALOG,
        self::TYPE_USER_MANUAL,
        // The product's own version of a market policy (leo4#1567); see ProductPoliciesService.
        MarketPolicies::AFTER_SALES,
        MarketPolicies::SUPPORT,
        MarketPolicies::REFUND_POLICY,
        MarketPolicies::EULA,
    ];

    public const MIME_TYPE = DocumentFilesService::MIME_TYPE;

    /** Storage names MediaService does not treat as a private disk (see disk()). */
    public const PUBLIC_STORAGE_KEYWORDS = DocumentFilesService::PUBLIC_STORAGE_KEYWORDS;

    /**
     * Documents of a product, one per type at most, in the order of TYPES.
     */
    public static function list(string $productRef): Collection
    {
        $product = self::product($productRef);

        return self::query($product)->get()
            ->sortBy(fn (Media $media) => array_search(self::typeOf($media), self::TYPES, true))
            ->values();
    }

    /**
     * Stores the PDF as the product's document of the given type, replacing the current one of that type.
     * The new file is stored first, so a failed upload never loses the document the product already had.
     */
    public static function upload(string $productRef, string $type, UploadedFile $file, ?string $name = null): Media
    {
        $product = self::product($productRef, true);

        if (! in_array($type, self::TYPES, true)) {
            self::refuse('type', 'The document type must be one of: '.implode(', ', self::TYPES).'.');
        }

        return DocumentFilesService::store($product, self::TAG, $type, $file, $name);
    }

    /**
     * Removes one document of the product: the stored file and the row.
     */
    public static function remove(string $productRef, string $mediaId): void
    {
        $product = self::product($productRef, true);
        $media = self::query($product)->where('uuid', $mediaId)->first();

        if (! $media) {
            self::refuse('document_id', 'The document does not belong to this product.');
        }

        DocumentFilesService::purge($media);
    }

    /**
     * Streams the file to anyone who can see the product.
     */
    public static function download(string $productRef, string $mediaId): StreamedResponse
    {
        $product = self::product($productRef);
        $media = self::query($product)->where('uuid', $mediaId)->first();

        if (! $media) {
            throw new NotFoundException('The document cannot be found.');
        }

        return DocumentFilesService::stream($media);
    }

    /**
     * The product is going away: soft delete its document rows. Files stay, so a restored product could get them
     * back by hand; they are never reachable without the product.
     */
    public static function detachAll(Products $product): void
    {
        foreach (self::query($product)->get() as $media) {
            $media->delete();
        }
    }

    public static function typeOf(Media $media): ?string
    {
        return DocumentFilesService::typeOf($media, self::TYPES);
    }

    // ------------------------------------------------------------------------------------------------------------

    /**
     * Reads go through Products' AuthorizationScope and ProductAccess: a product the caller cannot see is not found. Writes also
     * need the caller's account to own the product, as for images.
     */
    private static function product(string $ref, bool $forWrite = false): Products
    {
        $product = ProductsService::getByRef($ref);

        if (! $product || ! ProductAccess::canRead($product)) {
            throw new NotFoundException('The product cannot be found.');
        }

        if ($forWrite && ! ProductAccess::owns($product)) {
            throw new NotAllowedException('Only the account that owns this product can change its documents.');
        }

        return $product;
    }

    private static function query(Products $product): Builder
    {
        return DocumentFilesService::query(Products::class, [$product]);
    }

    /**
     * Why the named disk cannot hold documents, or null when it can. See DocumentFilesService.
     *
     * @param  array<string, mixed>|null  $diskConfig
     */
    public static function storageProblem(string $disk, mixed $diskConfig): ?string
    {
        return DocumentFilesService::storageProblem($disk, $diskConfig);
    }

    private static function refuse(string $field, string $message): never
    {
        DocumentFilesService::refuse($field, $message);
    }
}
