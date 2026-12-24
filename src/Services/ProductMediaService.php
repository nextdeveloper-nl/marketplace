<?php

namespace NextDeveloper\Marketplace\Services;

use Aws\Exception\AwsException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;
use NextDeveloper\Commons\Common\Cache\CacheHelper;
use NextDeveloper\Commons\Database\GlobalScopes\LimitScope;
use NextDeveloper\Commons\Database\Models\Media;
use NextDeveloper\Commons\Exceptions\NotAllowedException;
use NextDeveloper\Commons\Exceptions\NotFoundException;
use NextDeveloper\Commons\Services\MediaService;
use NextDeveloper\IAM\Database\Scopes\AuthorizationScope;
use NextDeveloper\Marketplace\Database\Models\Products;
use NextDeveloper\Marketplace\Database\Models\ProductsPerspective;
use NextDeveloper\Marketplace\Helpers\ProductAccess;
use NextDeveloper\Marketplace\Helpers\ProductVideos;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Product videos and downloads (leo4#1583), next to the images of ProductImagesService and the fixed PDF slots of
 * ProductDocumentsService (catalog, user manual, policies), which this class does not touch.
 *
 * Both are ordinary Commons media rows on the product, told apart by collection and tag. No table of their own.
 *  - Video:    collection `videos`, tag `marketplace-product-video`. A reference to a YouTube or Vimeo video: no file.
 *              cdn_url is the canonical watch link; provider, video_id and embed_url are in custom_properties.
 *  - Download: collection `downloads`, tag `marketplace-product-download` plus `public` or `private`. A file of any
 *              allowed type (config marketplace.downloads), stored as a PRIVATE object on the documents disk.
 *              custom_properties carries `label` (Datasheet, Certificate, ...) and `is_public`.
 * Each row's `name` is its title and `order_column` its position in its own list.
 *
 * Who sees what:
 *  - Anyone who can see the product lists its videos and downloads and reads private downloads through the
 *    signed-in download endpoint (the same rule as the product documents).
 *  - A download marked public is also served without sign-in (publicStream()), and only public downloads are in
 *    the website payload (websitePayloads()). The file stays a private object either way; switching a download
 *    between public and private is a flag, nothing moves.
 *  - Only the account that owns the product changes them.
 */
class ProductMediaService
{
    public const KIND_VIDEO = 'video';

    public const KIND_DOWNLOAD = 'download';

    public const VIDEO_COLLECTION = 'videos';

    public const DOWNLOAD_COLLECTION = 'downloads';

    public const VIDEO_TAG = 'marketplace-product-video';

    public const DOWNLOAD_TAG = 'marketplace-product-download';

    public const MAX_VIDEOS = 20;

    public const MAX_DOWNLOADS = 50;

    /** Extensions accepted for a download unless config marketplace.downloads.extensions says otherwise. */
    public const DEFAULT_EXTENSIONS = ['pdf', 'zip', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'csv', 'txt', 'png', 'jpg', 'jpeg', 'webp'];

    // --- Videos -------------------------------------------------------------------------------------------------

    /**
     * @return Collection<int, Media>
     */
    public static function videos(string $productRef): Collection
    {
        return self::query(self::product($productRef), self::VIDEO_COLLECTION)->get();
    }

    public static function addVideo(string $productRef, string $url, ?string $title = null): Media
    {
        $product = self::product($productRef, true);
        $video = ProductVideos::parse($url);

        if (! $video) {
            self::refuse('url', 'Only YouTube and Vimeo video links can be added.');
        }

        $existing = self::query($product, self::VIDEO_COLLECTION)->get();

        if ($existing->contains(fn (Media $m) => data_get($m->custom_properties, 'provider') === $video['provider']
            && (string) data_get($m->custom_properties, 'video_id') === $video['video_id'])) {
            self::refuse('url', 'This video is already on the product.');
        }

        if ($existing->count() >= self::MAX_VIDEOS) {
            self::refuse('url', 'A product can have at most '.self::MAX_VIDEOS.' videos.');
        }

        $media = MediaService::create([
            'object_type' => Products::class,
            'object_id' => $product->uuid,
            'collection_name' => self::VIDEO_COLLECTION,
            'name' => self::title($title) ?? ucfirst($video['provider']).' video',
            'cdn_url' => $video['url'],
            'file_name' => $video['video_id'],
            'mime_type' => 'video/x-'.$video['provider'],
            'disk' => $video['provider'],
            'order_column' => self::nextPosition($existing),
            'tags' => [self::VIDEO_TAG, $video['provider']],
        ]);

        // MediaService::create() sets custom_properties.source for a link; the video details are added after.
        self::mergeProperties($media->uuid, [
            'provider' => $video['provider'],
            'video_id' => $video['video_id'],
            'embed_url' => $video['embed_url'],
            'thumbnail_url' => $video['thumbnail_url'],
        ]);

        self::forget($product);

        return self::fresh($media->uuid);
    }

    // --- Downloads ----------------------------------------------------------------------------------------------

    /**
     * @return Collection<int, Media>
     */
    public static function downloads(string $productRef): Collection
    {
        return self::query(self::product($productRef), self::DOWNLOAD_COLLECTION)->get();
    }

    /**
     * Stores the file as a new download of the product. Several downloads may share a label; nothing is replaced.
     */
    public static function addDownload(string $productRef, UploadedFile $file, ?string $title = null, ?string $label = null, bool $isPublic = false): Media
    {
        $product = self::product($productRef, true);
        $existing = self::query($product, self::DOWNLOAD_COLLECTION)->get();

        if ($existing->count() >= self::MAX_DOWNLOADS) {
            self::refuse('file', 'A product can have at most '.self::MAX_DOWNLOADS.' downloads.');
        }

        $disk = DocumentFilesService::disk();
        $originalName = $file->getClientOriginalName();

        try {
            $media = MediaService::create([
                'file' => $file,
                'object_type' => Products::class,
                'object_id' => $product->id,
                'collection_name' => self::DOWNLOAD_COLLECTION,
                'name' => self::title($title) ?? (pathinfo($originalName, PATHINFO_FILENAME) ?: 'Download'),
                'order_column' => self::nextPosition($existing),
                'tags' => [self::DOWNLOAD_TAG, $isPublic ? 'public' : 'private'],
                'storage' => $disk,
            ]);
        } catch (FilesystemException|AwsException $e) {
            Log::error(__METHOD__.' - the download could not be written to its disk', [
                'disk' => $disk,
                'product' => $product->uuid,
                'error' => $e->getMessage(),
            ]);

            DocumentFilesService::refuse('file', 'The file could not be stored right now. Please try again later.');
        }

        // The stored object has a random name; keep the name the seller uploaded so a reader saves it under that.
        Media::withoutGlobalScopes()->where('uuid', $media->uuid)->update(['file_name' => mb_substr($originalName, 0, 255) ?: 'download']);

        self::mergeProperties($media->uuid, [
            'label' => self::label($label),
            'is_public' => $isPublic,
        ]);

        self::forget($product);

        return self::fresh($media->uuid);
    }

    /**
     * Streams a download to anyone who can see the product (private and public ones alike).
     */
    public static function stream(string $productRef, string $mediaId): StreamedResponse
    {
        $product = self::product($productRef);
        $media = self::query($product, self::DOWNLOAD_COLLECTION)->where('uuid', $mediaId)->first();

        if (! $media) {
            throw new NotFoundException('The download cannot be found.');
        }

        return self::streamFile($media, false);
    }

    /**
     * Streams a PUBLIC download without sign-in. The product must be live (active, public, not archived); a private
     * download, or one of a product that is not live, is not found.
     */
    public static function publicStream(string $productUuid, string $mediaId): StreamedResponse
    {
        $product = Products::withoutGlobalScope(AuthorizationScope::class)
            ->withoutGlobalScope(LimitScope::class)
            ->where('uuid', $productUuid)
            ->where('is_active', true)
            ->where('is_public', true)
            ->whereNull('archived_at')
            ->first();

        $media = $product
            ? self::ownedQuery([$product], self::DOWNLOAD_COLLECTION)->where('uuid', $mediaId)->first()
            : null;

        if (! $media || ! self::isPublic($media)) {
            throw new NotFoundException('The download cannot be found.');
        }

        return self::streamFile($media, true);
    }

    // --- Shared -------------------------------------------------------------------------------------------------

    /**
     * Renames a video or a download, and for a download changes its label and public flag. Only the given keys
     * change.
     *
     * @param  array{title?: string|null, label?: string|null, is_public?: bool}  $changes
     */
    public static function update(string $productRef, string $kind, string $mediaId, array $changes): Media
    {
        $product = self::product($productRef, true);
        $media = self::query($product, self::collection($kind))->where('uuid', $mediaId)->first();

        if (! $media) {
            self::refuse('id', 'This '.$kind.' does not belong to the product.');
        }

        if (array_key_exists('title', $changes)) {
            $title = self::title($changes['title']);
            if ($title === null) {
                self::refuse('title', 'The title cannot be empty.');
            }
            MediaService::update($media->uuid, ['name' => $title]);
        }

        if ($kind === self::KIND_DOWNLOAD) {
            $properties = [];

            if (array_key_exists('label', $changes)) {
                $properties['label'] = self::label($changes['label']);
            }

            if (array_key_exists('is_public', $changes)) {
                $properties['is_public'] = (bool) $changes['is_public'];
                $tags = array_values(array_diff((array) $media->tags, ['public', 'private']));
                MediaService::update($media->uuid, ['tags' => array_merge($tags, [$properties['is_public'] ? 'public' : 'private'])]);
            }

            if ($properties) {
                self::mergeProperties($media->uuid, $properties);
            }
        }

        self::forget($product);

        return self::fresh($media->uuid);
    }

    /**
     * Sets the order of the videos or downloads. $orderedIds are media uuids; those not listed keep their relative
     * order after them.
     *
     * @param  array<int, string>  $orderedIds
     * @return Collection<int, Media>
     */
    public static function reorder(string $productRef, string $kind, array $orderedIds): Collection
    {
        $product = self::product($productRef, true);
        $collection = self::collection($kind);
        $items = self::query($product, $collection)->get()->keyBy('uuid');

        foreach ($orderedIds as $id) {
            if (! $items->has($id)) {
                self::refuse('order', ucfirst($kind)." {$id} does not belong to this product.");
            }
        }

        $orderedIds = array_values(array_unique($orderedIds));
        $rest = $items->keys()->diff($orderedIds)->values()->all();

        foreach (array_merge($orderedIds, $rest) as $position => $id) {
            if ((int) $items[$id]->order_column !== $position) {
                MediaService::update($id, ['order_column' => $position]);
            }
        }

        self::forget($product);

        return self::query($product, $collection)->get();
    }

    /**
     * Removes a video (the row) or a download (the stored file and the row).
     */
    public static function remove(string $productRef, string $kind, string $mediaId): void
    {
        $product = self::product($productRef, true);
        $media = self::query($product, self::collection($kind))->where('uuid', $mediaId)->first();

        if (! $media) {
            self::refuse('id', 'This '.$kind.' does not belong to the product.');
        }

        if ($kind === self::KIND_DOWNLOAD) {
            DocumentFilesService::purge($media);
        } else {
            $media->delete();
        }

        self::forget($product);
    }

    /**
     * The product is going away: soft delete its video and download rows. Download files stay, like documents.
     */
    public static function detachAll(Products $product): void
    {
        foreach ([self::VIDEO_COLLECTION, self::DOWNLOAD_COLLECTION] as $collection) {
            foreach (self::ownedQuery([$product], $collection)->get() as $media) {
                $media->delete();
            }
        }
    }

    // --- Payloads -----------------------------------------------------------------------------------------------

    /**
     * What a reader may know about a video.
     *
     * @return array<string, mixed>
     */
    public static function videoPayload(Media $media): array
    {
        $props = (array) $media->custom_properties;

        return [
            'id' => $media->uuid,
            'title' => $media->name,
            'provider' => $props['provider'] ?? null,
            'video_id' => $props['video_id'] ?? null,
            'url' => $media->cdn_url,
            'embed_url' => $props['embed_url'] ?? null,
            'thumbnail_url' => $props['thumbnail_url'] ?? null,
            'order' => (int) $media->order_column,
        ];
    }

    /**
     * What a reader may know about a download. No storage key or disk: the file is read through the download
     * endpoints only. public_url is the sign-in-free address, for a public download only.
     *
     * @return array<string, mixed>
     */
    public static function downloadPayload(Media $media, string $productUuid): array
    {
        $isPublic = self::isPublic($media);

        return [
            'id' => $media->uuid,
            'title' => $media->name,
            'label' => data_get($media->custom_properties, 'label'),
            'is_public' => $isPublic,
            'file_name' => $media->file_name,
            'mime_type' => $media->mime_type,
            'size' => $media->size !== null ? (int) $media->size : null,
            'order' => (int) $media->order_column,
            'public_url' => $isPublic ? self::publicUrl($productUuid, $media->uuid) : null,
            'updated_at' => ($media->updated_at ?? $media->created_at)?->toIso8601String(),
        ];
    }

    /**
     * Videos and PUBLIC downloads of several products of one account, for the seller's website (leo4#1480):
     * product id => ['videos' => [...], 'downloads' => [...]]. Private downloads are never read here.
     *
     * $accountId is the account that owns all of them, for callers that load products without that column (the
     * website loads a few columns only); otherwise each product's own iam_account_id is used.
     *
     * @param  iterable<Products|ProductsPerspective>  $products
     * @return array<int, array{videos: list<array<string, mixed>>, downloads: list<array<string, mixed>>}>
     */
    public static function websitePayloads(iterable $products, ?int $accountId = null): array
    {
        $uuids = [];
        $owners = [];
        $result = [];

        foreach ($products as $product) {
            $uuids[(int) $product->id] = (string) $product->uuid;
            $owners[] = ['id' => (int) $product->id, 'iam_account_id' => $accountId ?? (int) $product->iam_account_id];
            $result[(int) $product->id] = ['videos' => [], 'downloads' => []];
        }

        if (! $uuids) {
            return [];
        }

        $rows = self::ownedQuery($owners, [self::VIDEO_COLLECTION, self::DOWNLOAD_COLLECTION])->get();

        foreach ($rows as $media) {
            $productId = (int) $media->object_id;

            if ($media->collection_name === self::VIDEO_COLLECTION) {
                $result[$productId]['videos'][] = self::websiteVideo($media);
            } elseif (self::isPublic($media)) {
                $result[$productId]['downloads'][] = self::websiteDownload($media, $uuids[$productId]);
            }
        }

        return $result;
    }

    public static function isPublic(Media $media): bool
    {
        return (bool) data_get($media->custom_properties, 'is_public', false);
    }

    public static function publicUrl(string $productUuid, string $mediaUuid): string
    {
        $base = config('marketplace.downloads.public_url');
        $base = is_string($base) && $base !== '' ? rtrim($base, '/') : rtrim((string) config('app.url'), '/').'/public/marketplace/products';

        return $base.'/'.$productUuid.'/downloads/'.$mediaUuid;
    }

    /**
     * @return array<int, string>
     */
    public static function allowedExtensions(): array
    {
        $configured = config('marketplace.downloads.extensions');

        if (is_string($configured) && trim($configured) !== '') {
            $configured = explode(',', $configured);
        }

        $extensions = is_array($configured) && $configured !== [] ? $configured : self::DEFAULT_EXTENSIONS;

        // Never anything a browser would run or render as a page, whatever the configuration says.
        return array_values(array_diff(
            array_map(fn ($e) => strtolower(trim((string) $e)), $extensions),
            ['', 'html', 'htm', 'xhtml', 'svg', 'svgz', 'js', 'mjs', 'php', 'phtml', 'exe', 'sh', 'bat', 'xml']
        ));
    }

    public static function maxKb(): int
    {
        return max(1, (int) config('marketplace.downloads.max_kb', config('marketplace.documents.max_kb', 20480)));
    }

    // ------------------------------------------------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private static function websiteVideo(Media $media): array
    {
        $payload = self::videoPayload($media);
        unset($payload['id'], $payload['order']);

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private static function websiteDownload(Media $media, string $productUuid): array
    {
        return [
            'title' => $media->name,
            'label' => data_get($media->custom_properties, 'label'),
            'file_name' => $media->file_name,
            'mime_type' => $media->mime_type,
            'size' => $media->size !== null ? (int) $media->size : null,
            'url' => self::publicUrl($productUuid, $media->uuid),
        ];
    }

    /**
     * Always a download (attachment), never shown inline, and never sniffed: a file uploaded as a download cannot
     * become a page on the platform's own domain.
     */
    private static function streamFile(Media $media, bool $public): StreamedResponse
    {
        $path = data_get($media->custom_properties, 'path');

        if (! $path || ! $media->disk || ! config('filesystems.disks.'.$media->disk) || ! Storage::disk($media->disk)->exists($path)) {
            throw new NotFoundException('The download file is missing.');
        }

        $response = Storage::disk($media->disk)->download($path, $media->file_name ?: 'download', [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => $public ? 'public, max-age=300' : 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);

        return $response;
    }

    /**
     * Reads go through Products' AuthorizationScope and ProductAccess: a product the caller cannot see is not found.
     * Writes also need the caller's account to own the product.
     */
    private static function product(string $ref, bool $forWrite = false): Products
    {
        $product = ProductsService::getByRef($ref);

        if (! $product || ! ProductAccess::canRead($product)) {
            throw new NotFoundException('The product cannot be found.');
        }

        if ($forWrite && ! ProductAccess::owns($product)) {
            throw new NotAllowedException('Only the account that owns this product can change its videos and downloads.');
        }

        return $product;
    }

    private static function query(Products $product, string $collection): Builder
    {
        return self::ownedQuery([$product], $collection);
    }

    /**
     * Rows of the products in the collection(s). Media rows are scoped to their owner account, so a customer reading
     * a public product would not see them: the products have already been authorised, and each row is pinned to its
     * product's own account so a file attached by someone else through the generic media API never shows up.
     *
     * @param  iterable<Products|ProductsPerspective|array{id: int, iam_account_id: int}>  $products
     * @param  string|array<int, string>  $collection
     */
    private static function ownedQuery(iterable $products, string|array $collection): Builder
    {
        $idsByAccount = [];

        foreach ($products as $product) {
            $idsByAccount[(int) $product['iam_account_id']][] = (int) $product['id'];
        }

        return Media::withoutGlobalScopes()
            ->where('object_type', Products::class)
            ->whereIn('collection_name', (array) $collection)
            ->whereNull('deleted_at')
            ->where(function ($query) use ($idsByAccount) {
                if ($idsByAccount === []) {
                    $query->whereRaw('false');
                }

                foreach ($idsByAccount as $accountId => $ids) {
                    $query->orWhere(fn ($q) => $q->where('iam_account_id', $accountId)->whereIn('object_id', $ids));
                }
            })
            ->orderBy('order_column')
            ->orderBy('id');
    }

    private static function collection(string $kind): string
    {
        return match ($kind) {
            self::KIND_VIDEO => self::VIDEO_COLLECTION,
            self::KIND_DOWNLOAD => self::DOWNLOAD_COLLECTION,
            default => self::refuse('kind', 'Unknown media kind.'),
        };
    }

    /**
     * @param  Collection<int, Media>  $existing
     */
    private static function nextPosition(Collection $existing): int
    {
        return $existing->isEmpty() ? 0 : ((int) $existing->max('order_column')) + 1;
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private static function mergeProperties(string $uuid, array $properties): void
    {
        $media = Media::withoutGlobalScopes()->where('uuid', $uuid)->first();

        MediaService::update($uuid, [
            'custom_properties' => array_merge((array) $media->custom_properties, $properties),
        ]);
    }

    private static function fresh(string $uuid): Media
    {
        return Media::withoutGlobalScopes()->where('uuid', $uuid)->first();
    }

    private static function title(mixed $title): ?string
    {
        $title = is_string($title) ? trim($title) : '';

        return $title === '' ? null : mb_substr($title, 0, 255);
    }

    private static function label(mixed $label): ?string
    {
        $label = is_string($label) ? trim($label) : '';

        return $label === '' ? null : mb_substr($label, 0, 100);
    }

    /** The transformed product is cached; its media include must show the change. */
    private static function forget(Products $product): void
    {
        CacheHelper::deleteKeys(Products::class, $product->uuid);
    }

    private static function refuse(string $field, string $message): never
    {
        DocumentFilesService::refuse($field, $message);
    }
}
