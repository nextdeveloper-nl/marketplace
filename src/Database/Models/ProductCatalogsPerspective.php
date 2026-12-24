<?php

namespace NextDeveloper\Marketplace\Database\Models;

use Illuminate\Database\Eloquent\SoftDeletes;
use NextDeveloper\Commons\Database\Traits\HasStates;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Model;
use NextDeveloper\Commons\Database\Traits\Filterable;
use NextDeveloper\Marketplace\Database\Observers\ProductCatalogsPerspectiveObserver;
use NextDeveloper\Commons\Database\Traits\UuidId;
use NextDeveloper\Commons\Common\Cache\Traits\CleanCache;
use NextDeveloper\Commons\Database\Traits\Taggable;
use NextDeveloper\Commons\Database\Traits\RunAsAdministrator;

/**
 * ProductCatalogsPerspective model.
 *
 * @package  NextDeveloper\Marketplace\Database\Models
 * @property integer $id
 * @property string $uuid
 * @property string $name
 * @property $price
 * @property $args
 * @property array $tags
 * @property integer $quantity_in_inventory
 * @property integer $trial_date
 * @property string $sku
 * @property boolean $is_public
 * @property array $features
 * @property integer $marketplace_product_id
 * @property string $product
 * @property integer $iam_account_id
 * @property integer $iam_user_id
 * @property string $stock_status
 * @property \Carbon\Carbon $expected_arrival_at
 * @property string $offering_type
 * @property string $billing_period
 * @property integer $min_rental_duration
 * @property integer $max_rental_duration
 * @property string $specifications
 * @property \Carbon\Carbon $created_at
 * @property \Carbon\Carbon $updated_at
 * @property \Carbon\Carbon $deleted_at
 */
class ProductCatalogsPerspective extends Model
{
    use Filterable, UuidId, CleanCache, Taggable, HasStates, RunAsAdministrator;
    use SoftDeletes;

    public $timestamps = true;

    protected $table = 'marketplace_product_catalogs_perspective';


    /**
     @var array
     */
    protected $guarded = [];

    protected $fillable = [
            'name',
            'price',
            'args',
            'tags',
            'quantity_in_inventory',
            'trial_date',
            'sku',
            'is_public',
            'features',
            'marketplace_product_id',
            'product',
            'iam_account_id',
            'iam_user_id',
            'stock_status',
            'expected_arrival_at',
            'offering_type',
            'billing_period',
            'min_rental_duration',
            'max_rental_duration',
            'specifications',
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
    'args' => 'array',
    'tags' => \NextDeveloper\Commons\Database\Casts\TextArray::class,
    'quantity_in_inventory' => 'integer',
    'trial_date' => 'integer',
    'sku' => 'string',
    'is_public' => 'boolean',
    'features' => \NextDeveloper\Commons\Database\Casts\TextArray::class,
    'marketplace_product_id' => 'integer',
    'product' => 'string',
    'created_at' => 'datetime',
    'updated_at' => 'datetime',
    'deleted_at' => 'datetime',
    'stock_status' => 'string',
    'expected_arrival_at' => 'datetime',
    'offering_type' => 'string',
    'billing_period' => 'string',
    'min_rental_duration' => 'integer',
    'max_rental_duration' => 'integer',
    'specifications' => 'string',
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
    'expected_arrival_at',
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
        parent::observe(ProductCatalogsPerspectiveObserver::class);

        self::registerScopes();
    }

    public static function registerScopes()
    {
        $globalScopes = config('marketplace.scopes.global');
        $modelScopes = config('marketplace.scopes.marketplace_product_catalogs_perspective');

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

    // EDIT AFTER HERE - WARNING: ABOVE THIS LINE MAY BE REGENERATED AND YOU MAY LOSE CODE















}
