<?php

namespace NextDeveloper\Marketplace\Services;

use Aws\Exception\AwsException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;
use NextDeveloper\Commons\Common\Enums\GenericErrorCodes;
use NextDeveloper\Commons\Database\Models\Media;
use NextDeveloper\Commons\Exceptions\NotFoundException;
use NextDeveloper\Commons\Services\MediaService;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Storage of typed PDF attachments (leo4#1398, leo4#1567), shared by product documents and market policies.
 *
 * A document is an ordinary Commons media row on its owner (a product or a market), in collection `documents`,
 * tagged with the owner's document tag plus its type, with the type also in custom_properties.document_type. The
 * file is a private object on the disk named by config marketplace.documents.disk and has no public address.
 *
 * This class does NOT authorise anything: callers check who may see or change the owner first.
 */
class DocumentFilesService
{
    public const COLLECTION = 'documents';

    public const MIME_TYPE = 'application/pdf';

    /** Storage names MediaService does not treat as a private disk (see disk()). */
    public const PUBLIC_STORAGE_KEYWORDS = ['', 'local', 'publitio'];

    /**
     * The documents of an owner, or of several owners of the same class.
     *
     * Media rows are scoped to their owner account, so a customer reading a public product would not see them. The
     * owner has already been authorised; each row is pinned to its owner's own account so a file attached by
     * someone else through the generic media API never shows up.
     *
     * @param  iterable<array{id: int, iam_account_id: int}|Model>  $owners
     */
    public static function query(string $ownerClass, iterable $owners): Builder
    {
        $idsByAccount = [];

        foreach ($owners as $owner) {
            $idsByAccount[(int) $owner['iam_account_id']][] = (int) $owner['id'];
        }

        return Media::withoutGlobalScopes()
            ->where('object_type', $ownerClass)
            ->where('collection_name', self::COLLECTION)
            ->whereNull('deleted_at')
            ->where(function ($query) use ($idsByAccount) {
                if ($idsByAccount === []) {
                    $query->whereRaw('false');
                }

                foreach ($idsByAccount as $accountId => $ids) {
                    $query->orWhere(fn ($q) => $q->where('iam_account_id', $accountId)->whereIn('object_id', $ids));
                }
            })
            ->orderBy('id');
    }

    /**
     * Stores the PDF as the owner's document of the given type, replacing the current one of that type.
     * The new file is stored first, so a failed upload never loses the document the owner already had.
     */
    public static function store(Model $owner, string $tag, string $type, UploadedFile $file, ?string $name = null): Media
    {
        $disk = self::disk();
        $previous = self::query($owner::class, [$owner])->get()->filter(fn (Media $media) => self::typeOf($media, [$type]) === $type);

        try {
            $media = MediaService::create([
                'file' => $file,
                'object_type' => $owner::class,
                'object_id' => $owner->id,
                'collection_name' => self::COLLECTION,
                'name' => $name ?: pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME),
                'tags' => [$tag, $type],
                'storage' => $disk,
            ]);
        } catch (FilesystemException|AwsException $e) {
            Log::error(__METHOD__.' - the document could not be written to its disk', [
                'disk' => $disk,
                'owner' => $owner::class.' '.$owner->uuid,
                'error' => $e->getMessage(),
            ]);

            self::unavailable('The document could not be stored right now. Please try again later.');
        }

        // MediaService::create() replaces custom_properties with the storage details; the type is added after.
        $media = Media::where('uuid', $media->uuid)->first();
        MediaService::update($media->uuid, [
            'custom_properties' => array_merge((array) $media->custom_properties, ['document_type' => $type]),
        ]);

        foreach ($previous as $old) {
            self::purge($old);
        }

        return Media::where('uuid', $media->uuid)->first();
    }

    /**
     * Streams the stored file. The caller has already checked that the reader may see its owner.
     */
    public static function stream(Media $media): StreamedResponse
    {
        $path = self::storedPath($media);

        if (! $path || ! $media->disk || ! config('filesystems.disks.'.$media->disk) || ! Storage::disk($media->disk)->exists($path)) {
            throw new NotFoundException('The document file is missing.');
        }

        return Storage::disk($media->disk)->response($path, $media->file_name ?: 'document.pdf', [
            'Content-Type' => self::MIME_TYPE,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Deletes the stored file and soft deletes the row.
     */
    public static function purge(Media $media): void
    {
        $path = self::storedPath($media);

        if ($path && $media->disk && config('filesystems.disks.'.$media->disk)) {
            try {
                Storage::disk($media->disk)->delete($path);
            } catch (\Throwable $e) {
                // A storage hiccup may not keep the seller from replacing or removing a document.
                Log::warning(__METHOD__.' - could not delete document file', ['media' => $media->uuid, 'error' => $e->getMessage()]);
            }
        }

        $media->delete();
    }

    /**
     * The type of a document, when it is one of $types.
     *
     * @param  array<int, string>  $types
     */
    public static function typeOf(Media $media, array $types): ?string
    {
        $type = data_get($media->custom_properties, 'document_type');
        if (in_array($type, $types, true)) {
            return $type;
        }

        foreach ((array) $media->tags as $tag) {
            if (in_array($tag, $types, true)) {
                return $tag;
            }
        }

        return null;
    }

    /**
     * The disk must be a real, configured filesystem disk. MediaService treats '', 'local' and 'publitio' as
     * storage keywords (the PUBLIC local disk and the public CDN) and falls back to the public local disk for an
     * unknown name, any of which would give the file a public address. Also the disk of product downloads
     * (leo4#1583, ProductMediaService).
     */
    public static function disk(): string
    {
        $disk = (string) config('marketplace.documents.disk');
        $problem = self::storageProblem($disk, config('filesystems.disks.'.$disk));

        if ($problem) {
            Log::error(__METHOD__.' - documents have no usable storage', ['disk' => $disk, 'problem' => $problem]);

            self::unavailable('Documents cannot be stored on this installation yet: no storage is configured for them.');
        }

        return $disk;
    }

    /**
     * Why the named disk cannot hold documents, or null when it can. Pure, so it can be tested without
     * a filesystem: $diskConfig is the disk's entry in config/filesystems.php.
     *
     * An S3 disk is only usable with a bucket and credentials: an S3 disk whose bucket env is empty (the disk
     * exists in config/filesystems.php on every install) used to pass this check and fail on write with a 500.
     *
     * @param  array<string, mixed>|null  $diskConfig
     */
    public static function storageProblem(string $disk, mixed $diskConfig): ?string
    {
        if (in_array($disk, self::PUBLIC_STORAGE_KEYWORDS, true)) {
            return $disk === ''
                ? 'marketplace.documents.disk (MARKETPLACE_DOCUMENTS_DISK) is not set'
                : "'{$disk}' is a public storage keyword, not a private disk";
        }

        if (! is_array($diskConfig) || $diskConfig === []) {
            return "the disk '{$disk}' is not defined in config/filesystems.php";
        }

        if (($diskConfig['driver'] ?? null) === 's3') {
            foreach (['bucket', 'key', 'secret'] as $setting) {
                if (blank($diskConfig[$setting] ?? null)) {
                    return "the S3 disk '{$disk}' has no {$setting}";
                }
            }
        }

        return null;
    }

    private static function unavailable(string $message): never
    {
        throw new HttpResponseException(response()->json([
            'message' => $message,
            'code' => GenericErrorCodes::VALIDATION_FAILED,
        ], 503));
    }

    private static function storedPath(Media $media): ?string
    {
        return data_get($media->custom_properties, 'path');
    }

    public static function refuse(string $field, string $message): never
    {
        throw new HttpResponseException(response()->json([
            'message' => $message,
            'code' => GenericErrorCodes::VALIDATION_FAILED,
            'errors' => [$field => [$message]],
        ], 422));
    }
}
