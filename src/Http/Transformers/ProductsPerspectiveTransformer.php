<?php

namespace NextDeveloper\Marketplace\Http\Transformers;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use NextDeveloper\Blogs\Database\Models\Posts;
use NextDeveloper\Blogs\Database\Models\PostsPerspective;
use NextDeveloper\Blogs\Http\Transformers\PostsPerspectiveTransformer;
use NextDeveloper\Commons\Common\Cache\CacheHelper;
use NextDeveloper\Commons\Database\Models\Media;
use NextDeveloper\Commons\Http\Transformers\MediaTransformer;
use NextDeveloper\IAM\Database\Scopes\AuthorizationScope;
use NextDeveloper\Marketplace\Database\Models\ProductCatalogs;
use NextDeveloper\Marketplace\Database\Models\ProductsPerspective;
use NextDeveloper\Commons\Http\Transformers\AbstractTransformer;
use NextDeveloper\Marketplace\Http\Transformers\AbstractTransformers\AbstractProductsPerspectiveTransformer;
use NextDeveloper\Marketplace\Services\ProductMediaService;
use NextDeveloper\Marketplace\Services\ProductsPerspectiveService;
use NextDeveloper\Partnership\Database\Models\Accounts;

/**
 * Class ProductsPerspectiveTransformer. This class is being used to manipulate the data we are serving to the customer
 *
 * @package NextDeveloper\Marketplace\Http\Transformers
 */
class ProductsPerspectiveTransformer extends AbstractProductsPerspectiveTransformer
{
    public function __construct()
    {
        parent::addInclude('catalogs');
        parent::addInclude('blogs');
    }

    /**
     * @param ProductsPerspective $model
     *
     * @return array
     */
    public function transform(ProductsPerspective $model)
    {
        $transformed = Cache::get(
            CacheHelper::getKey('ProductsPerspective', $model->uuid, 'Transformed')
        );

        if($transformed) {
            return $transformed;
        }

        $transformed = parent::transform($model);
        // Added: cover image address for list views (cached with the rest; cleared when the images change).
        $transformed['cover_image_url'] = \NextDeveloper\Marketplace\Services\ProductImagesService::coverUrlFor((int) $model->id, (int) $model->iam_account_id);
        // Added: lifecycle for the panel (archived > draft > maintenance > published).
        $transformed['archived_at'] = $model->archived_at ? \Illuminate\Support\Carbon::parse($model->archived_at)->toIso8601String() : null;
        $transformed['lifecycle'] = \NextDeveloper\Marketplace\Services\ProductLifecycleService::lifecycleOf($model);
        $transformed['sales_pitch_short'] = Str::words($transformed['sales_pitch'], 20);

        Cache::set(
            CacheHelper::getKey('ProductsPerspective', $model->uuid, 'Transformed'),
            $transformed
        );

        return $transformed;
    }

    public function includeBlogs(ProductsPerspective $model)
    {
        $blogs = PostsPerspective::whereRaw('tags @> ARRAY[\'' . $model->slug . '\']')->get();

        return $this->collection($blogs, app(PostsPerspectiveTransformer::class));
    }

    public function includeCatalogs(ProductsPerspective $model)
    {
        $product = ProductsPerspectiveService::getBySlug($model->slug);

        $catalogs = ProductCatalogs::where('marketplace_product_id', $product->id)->get();

        return $this->collection($catalogs, app(ProductCatalogsTransformer::class));
    }

    public function includeMedia(ProductsPerspective $model)
    {
        $media = Media::withoutGlobalScope(AuthorizationScope::class)
            ->where('object_type', 'NextDeveloper\Marketplace\Database\Models\Products')
            ->where('object_id', $model->id)
            // Videos and downloads have their own endpoints (leo4#1583); a download is a private file and its row
            // is not an image.
            ->where(fn ($query) => $query->whereNull('collection_name')
                ->orWhereNotIn('collection_name', [ProductMediaService::VIDEO_COLLECTION, ProductMediaService::DOWNLOAD_COLLECTION]))
            ->get();

        return $this->collection($media, new MediaTransformer());
    }
}
