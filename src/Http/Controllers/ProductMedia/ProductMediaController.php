<?php

namespace NextDeveloper\Marketplace\Http\Controllers\ProductMedia;

use Illuminate\Http\Request;
use NextDeveloper\Commons\Database\Models\Media;
use NextDeveloper\Marketplace\Http\Controllers\AbstractController;
use NextDeveloper\Marketplace\Http\Requests\ProductMedia\ProductDownloadsUploadRequest;
use NextDeveloper\Marketplace\Services\ProductMediaService;
use NextDeveloper\Marketplace\Services\ProductsService;

/**
 * Product videos and downloads (leo4#1583). Delegates to ProductMediaService.
 */
class ProductMediaController extends AbstractController
{
    /** GET /marketplace/products/{product}/videos */
    public function videos($ref)
    {
        return $this->videoList(ProductMediaService::videos($ref));
    }

    /** POST /marketplace/products/{product}/videos  Body: `url` (YouTube or Vimeo), optional `title`. */
    public function storeVideo($ref, Request $request)
    {
        $data = $request->validate([
            'url' => 'required|string|max:2048',
            'title' => 'nullable|string|max:255',
        ]);

        return response()->json(['data' => ProductMediaService::videoPayload(ProductMediaService::addVideo($ref, $data['url'], $data['title'] ?? null))], 201);
    }

    /** PATCH /marketplace/products/{product}/videos/{video}  Body: `title`. */
    public function updateVideo($ref, $videoId, Request $request)
    {
        $data = $request->validate(['title' => 'required|string|max:255']);

        return response()->json(['data' => ProductMediaService::videoPayload(
            ProductMediaService::update($ref, ProductMediaService::KIND_VIDEO, $videoId, $data)
        )]);
    }

    /** PUT /marketplace/products/{product}/videos/order  Body: `order` - list of video ids. */
    public function reorderVideos($ref, Request $request)
    {
        $data = $request->validate(['order' => 'required|array|min:1', 'order.*' => 'required|uuid']);

        return $this->videoList(ProductMediaService::reorder($ref, ProductMediaService::KIND_VIDEO, $data['order']));
    }

    /** DELETE /marketplace/products/{product}/videos/{video} */
    public function destroyVideo($ref, $videoId)
    {
        ProductMediaService::remove($ref, ProductMediaService::KIND_VIDEO, $videoId);

        return response()->json(null, 204);
    }

    /** GET /marketplace/products/{product}/downloads */
    public function downloads($ref)
    {
        return $this->downloadList($ref, ProductMediaService::downloads($ref));
    }

    /**
     * POST /marketplace/products/{product}/downloads  (multipart)
     * Body: `file`, optional `title`, `label` (Datasheet, Certificate, ...), `is_public` (default false).
     */
    public function storeDownload($ref, ProductDownloadsUploadRequest $request)
    {
        $data = $request->validated();

        $media = ProductMediaService::addDownload(
            $ref,
            $request->file('file'),
            $data['title'] ?? null,
            $data['label'] ?? null,
            (bool) ($data['is_public'] ?? false)
        );

        return response()->json(['data' => $this->downloadItem($ref, $media)], 201);
    }

    /** PATCH /marketplace/products/{product}/downloads/{download}  Body: any of `title`, `label`, `is_public`. */
    public function updateDownload($ref, $downloadId, Request $request)
    {
        $data = $request->validate([
            'title' => 'sometimes|required|string|max:255',
            'label' => 'sometimes|nullable|string|max:100',
            'is_public' => 'sometimes|boolean',
        ]);

        if (array_key_exists('is_public', $data)) {
            $data['is_public'] = (bool) $data['is_public'];
        }

        return response()->json(['data' => $this->downloadItem(
            $ref,
            ProductMediaService::update($ref, ProductMediaService::KIND_DOWNLOAD, $downloadId, $data)
        )]);
    }

    /** PUT /marketplace/products/{product}/downloads/order  Body: `order` - list of download ids. */
    public function reorderDownloads($ref, Request $request)
    {
        $data = $request->validate(['order' => 'required|array|min:1', 'order.*' => 'required|uuid']);

        return $this->downloadList($ref, ProductMediaService::reorder($ref, ProductMediaService::KIND_DOWNLOAD, $data['order']));
    }

    /** GET /marketplace/products/{product}/downloads/{download}/download  (signed in; private and public files) */
    public function streamDownload($ref, $downloadId)
    {
        return ProductMediaService::stream($ref, $downloadId);
    }

    /** DELETE /marketplace/products/{product}/downloads/{download} */
    public function destroyDownload($ref, $downloadId)
    {
        ProductMediaService::remove($ref, ProductMediaService::KIND_DOWNLOAD, $downloadId);

        return response()->json(null, 204);
    }

    private function videoList($items)
    {
        return response()->json(['data' => $items->map(fn (Media $m) => ProductMediaService::videoPayload($m))->values()]);
    }

    private function downloadList($ref, $items)
    {
        $productUuid = $this->productUuid($ref);

        return response()->json(['data' => $items->map(fn (Media $m) => ProductMediaService::downloadPayload($m, $productUuid))->values()]);
    }

    private function downloadItem($ref, Media $media): array
    {
        return ProductMediaService::downloadPayload($media, $this->productUuid($ref));
    }

    /** The route takes a uuid or a slug; the public address always uses the uuid (synced products have no slug). */
    private function productUuid($ref): string
    {
        return (string) (ProductsService::getByRef($ref)?->uuid ?? $ref);
    }
}
