<?php

namespace NextDeveloper\Marketplace\Database\Models;

use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Model;
use NextDeveloper\Commons\Database\Traits\Filterable;
use NextDeveloper\Commons\Database\Traits\HasStates;
use NextDeveloper\Marketplace\Database\Observers\ProductsObserver;
use NextDeveloper\Commons\Database\Traits\UuidId;
use NextDeveloper\Commons\Common\Cache\Traits\CleanCache;
use NextDeveloper\Commons\Database\Traits\Taggable;
use NextDeveloper\Commons\Database\Traits\RunAsAdministrator;

/**
 * Products model.
 *
 * @package  NextDeveloper\Marketplace\Database\Models
 * @property integer $id
 * @property string $uuid
 * @property string $name
 * @property string $description
 * @property string $content
 * @property array $highlights
 * @property string $after_sales_introduction
 * @property string $support_content
 * @property string $refund_policy
 * @property string $eula
 * @property $subscription_type
 * @property string $slug
 * @property string $version
 * @property $product_type
 * @property boolean $is_in_maintenance
 * @property boolean $is_public
 * @property boolean $is_invisible
 * @property boolean $is_active
 * @property integer $common_category_id
 * @property integer $iam_account_id
 * @property integer $iam_user_id
 * @property array $tags
 * @property \Carbon\Carbon $created_at
 * @property \Carbon\Carbon $updated_at
 * @property \Carbon\Carbon $deleted_at
 * @property boolean $is_service
 * @property integer $marketplace_market_id
 * @property string $sales_pitch
 * @property boolean $is_approved
 * @property integer $marketplace_provider_id
 * @property $payment_gateway_mappings
 * @property boolean $is_additional_product
 * @property integer $parent_marketplace_product_id
 * @property array $metadata
 * @property string|null $demo_booking_url
 * @property array|null $industries crm_industries ids (leo4#1586)
 */
class Products extends Model
{
    use Filterable, UuidId, CleanCache, Taggable, HasStates, RunAsAdministrator;
    use SoftDeletes;

    public $timestamps = true;

    protected $table = 'marketplace_products';


    /**
     @var array
     */
    protected $guarded = [];

    protected $fillable = [
            'name',
            'description',
            'content',
            'highlights',
            'after_sales_introduction',
            'support_content',
            'refund_policy',
            'eula',
            'subscription_type',
            'slug',
            'version',
            'product_type',
            'is_in_maintenance',
            'is_public',
            'is_invisible',
            'is_active',
            'common_category_id',
            'iam_account_id',
            'iam_user_id',
            'tags',
            'is_service',
            'marketplace_market_id',
            'sales_pitch',
            'is_approved',
            'marketplace_provider_id',
            'payment_gateway_mappings',
            'is_additional_product',
            'parent_marketplace_product_id',
            'metadata',
            'archived_at',
            'demo_booking_url',
            'industries',
    ];

    /**
      Here we have the fulltext fields. We can use these for fulltext search if enabled.
     */
    protected $fullTextFields = [

    ];

    /**
     @var array
     */
    protected $appends = [

    ];

    /**
     We are casting fields to objects so that we can work on them better
     *
     @var array
     */
    protected $casts = [
    'id' => 'integer',
    'name' => 'string',
    'description' => 'string',
    'content' => 'string',
    'highlights' => \NextDeveloper\Commons\Database\Casts\TextArray::class,
    'after_sales_introduction' => 'string',
    'support_content' => 'string',
    'refund_policy' => 'string',
    'eula' => 'string',
    'slug' => 'string',
    'version' => 'string',
    'is_in_maintenance' => 'boolean',
    'is_public' => 'boolean',
    'is_invisible' => 'boolean',
    'is_active' => 'boolean',
    'common_category_id' => 'integer',
    'tags' => \NextDeveloper\Commons\Database\Casts\TextArray::class,
    'created_at' => 'datetime',
    'updated_at' => 'datetime',
    'deleted_at' => 'datetime',
    'is_service' => 'boolean',
    'marketplace_market_id' => 'integer',
    'sales_pitch' => 'string',
    'is_approved' => 'boolean',
    'marketplace_provider_id' => 'integer',
    'payment_gateway_mappings' => 'array',
    'is_additional_product' => 'boolean',
    'parent_marketplace_product_id' => 'integer',
    'metadata' => 'array',
    'archived_at' => 'datetime',
    // leo4#1586: bigint[] of crm_industries ids. The custom cast, not array:integer, which cannot write a pg array.
    'industries' => \NextDeveloper\Commons\Database\Casts\IntegerArray::class,
    ];

    /**
     We are casting data fields.
     *
     @var array
     */
    protected $dates = [
    'created_at',
    'updated_at',
    'deleted_at',
    ];

    /**
     @var array
     */
    protected $with = [

    ];

    /**
     @var int
     */
    protected $perPage = 20;

    /**
     @return void
     */
    public static function boot()
    {
        parent::boot();

        //  We create and add Observer even if we wont use it.
        parent::observe(ProductsObserver::class);

        self::registerScopes();
    }

    public static function registerScopes()
    {
        $globalScopes = config('marketplace.scopes.global');
        $modelScopes = config('marketplace.scopes.marketplace_products');

        if(!$modelScopes) { $modelScopes = [];
        }
        if (!$globalScopes) { $globalScopes = [];
        }

        $scopes = array_merge(
            $globalScopes,
            $modelScopes
        );

        if($scopes) {
            foreach ($scopes as $scope) {
                static::addGlobalScope(app($scope));
            }
        }
    }

    public function productCatalogs() : \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\NextDeveloper\Marketplace\Database\Models\ProductCatalogs::class);
    }

    public function markets() : \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\NextDeveloper\Marketplace\Database\Models\Markets::class);
    }

    public function categories() : \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\NextDeveloper\Commons\Database\Models\Categories::class);
    }

    public function accounts() : \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\NextDeveloper\IAM\Database\Models\Accounts::class);
    }

    public function users() : \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\NextDeveloper\IAM\Database\Models\Users::class);
    }

    public function providers() : \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\NextDeveloper\Marketplace\Database\Models\Providers::class);
    }

    public function orders() : \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\NextDeveloper\Marketplace\Database\Models\Orders::class);
    }

    public function productMappings() : \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\NextDeveloper\Marketplace\Database\Models\ProductMappings::class);
    }

    // EDIT AFTER HERE - WARNING: ABOVE THIS LINE MAY BE REGENERATED AND YOU MAY LOSE CODE

    /**
     * The family of this product (leo4#1397): links to its accessories, spare parts and bundled items.
     */
    public function familyItems() : \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\NextDeveloper\Marketplace\Database\Models\ProductRelations::class, 'marketplace_product_id');
    }

    /**
     * The families this product belongs to as an accessory, spare part or bundled item. Several are allowed.
     */
    public function families() : \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\NextDeveloper\Marketplace\Database\Models\ProductRelations::class, 'related_marketplace_product_id');
    }



















}
