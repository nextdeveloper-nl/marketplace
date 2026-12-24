<?php

namespace NextDeveloper\Marketplace\Http\Transformers;

use Illuminate\Support\Facades\Cache;
use NextDeveloper\Blogs\Database\Models\Posts;
use NextDeveloper\Commons\Common\Cache\CacheHelper;
use NextDeveloper\Commons\Database\Models\Categories;
use NextDeveloper\IAM\Database\Scopes\AuthorizationScope;
use NextDeveloper\Marketplace\Database\Models\Markets;
use NextDeveloper\Marketplace\Database\Models\Products;
use NextDeveloper\Marketplace\Database\Models\Providers;
use NextDeveloper\Commons\Http\Transformers\AbstractTransformer;
use NextDeveloper\Marketplace\Http\Transformers\AbstractTransformers\AbstractProductsTransformer;

/**
 * Class ProductsTransformer. This class is being used to manipulate the data we are serving to the customer
 *
 * @package NextDeveloper\Marketplace\Http\Transformers
 */
class ProductsTransformer extends AbstractProductsTransformer
{
    public array $availableIncludes = [
        'states',
        'actions',
        'media',
        'comments',
        'votes',
        'socialMedia',
        'phoneNumbers',
        'addresses',
        'meta',
        'blogs'
    ];

    /**
     * @param Products $model
     *
     * @return array
     */
    public function transform(Products $model)
    {
        $transformed = Cache::get(
            CacheHelper::getKey('Products', $model->uuid, 'Transformed')
        );

        if($transformed) {
            return self::withIndustries(self::withOwnReferences($transformed, $model), $model);
        }

        $transformed = self::withOwnReferences(parent::transform($model), $model);
        // Added: cover image address for list views (cached with the rest; cleared when the images change).
        $transformed['cover_image_url'] = \NextDeveloper\Marketplace\Services\ProductImagesService::coverUrlFor((int) $model->id, (int) $model->iam_account_id);
        // Added: lifecycle for the panel (archived > draft > maintenance > published).
        $transformed['archived_at'] = $model->archived_at ? \Illuminate\Support\Carbon::parse($model->archived_at)->toIso8601String() : null;
        $transformed['lifecycle'] = \NextDeveloper\Marketplace\Services\ProductLifecycleService::lifecycleOf($model);
        // Added (leo4#1584): calendar page the "Book a demo" button opens; null hides the button.
        $transformed['demo_booking_url'] = $model->demo_booking_url;

        Cache::set(
            CacheHelper::getKey('Products', $model->uuid, 'Transformed'),
            $transformed
        );

        return self::withIndustries($transformed, $model);
    }

    /**
     * Added (leo4#1586): the product's industries as uuid + name pairs, never the stored ids. Read on every render,
     * outside the cached payload, so a renamed or deleted industry shows up at once (a deleted one is left out).
     *
     * @param  array<string, mixed>  $transformed
     * @return array<string, mixed>
     */
    private static function withIndustries(array $transformed, Products $model): array
    {
        $transformed['industries'] = \NextDeveloper\Marketplace\Helpers\ProductIndustries::present($model->industries);

        return $transformed;
    }

    /**
     * Added (leo4#1566): the parent looks the category, market and provider up through AuthorizationScope, so their ids
     * depend on who renders the product: a PATCH only sees the account's own categories, and a queue worker only
     * public rows. The payload is cached for everybody, so the product then looked as if it had none, and the
     * edit form showed them empty. They are attributes of the product, so they are read without that scope; ids
     * already cached as null are filled in too.
     *
     * @param  array<string, mixed>  $transformed
     * @return array<string, mixed>
     */
    private static function withOwnReferences(array $transformed, Products $model): array
    {
        $references = [
            'common_category_id' => Categories::class,
            'marketplace_market_id' => Markets::class,
            'marketplace_provider_id' => Providers::class,
        ];

        foreach ($references as $column => $class) {
            if (empty($transformed[$column]) && $model->{$column}) {
                $transformed[$column] = $class::withoutGlobalScope(AuthorizationScope::class)
                    ->where('id', $model->{$column})
                    ->value('uuid');
            }
        }

        return $transformed;
    }

    public function includeBlogs(Products $model)
    {
        $blogs = Posts::withoutGlobalScope(AuthorizationScope::class)
            ->where('tags', 'like', '%'.$model->slug.'%')
            ->take(3)
            ->orderBy('created_at', 'desc')
            ->get();

        return $this->collection($blogs, new \NextDeveloper\Blogs\Http\Transformers\PostsTransformer());
    }

    public function includeCatalogs()
    {

    }
}
