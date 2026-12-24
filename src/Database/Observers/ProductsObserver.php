<?php

namespace NextDeveloper\Marketplace\Database\Observers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use NextDeveloper\Commons\Exceptions\NotAllowedException;
use NextDeveloper\IAM\Helpers\UserHelper;
use NextDeveloper\Events\Services\Events;

/**
 * Class ProductsObserver
 *
 * @package NextDeveloper\Marketplace\Database\Observers
 */
class ProductsObserver
{
    /**
     * Triggered when a new record is retrieved.
     *
     * @param Model $model
     */
    public function retrieved(Model $model)
    {

    }

    /**
     * @param Model $model
     *
     * @return mixed
     */
    public function creating(Model $model)
    {
        throw_if(
            !UserHelper::can('create', $model),
            new NotAllowedException('You are not allowed to create this record')
        );

        Events::fire('creating:NextDeveloper\Marketplace\Products', $model);
    }

    /**
     * @param Model $model
     *
     * @return mixed
     */
    public function created(Model $model)
    {
        Events::fire('created:NextDeveloper\Marketplace\Products', $model);
    }

    /**
     * @param Model $model
     *
     * @return mixed
     */
    public function saving(Model $model)
    {
        throw_if(
            !UserHelper::can('save', $model),
            new NotAllowedException('You are not allowed to save this record')
        );

        Events::fire('saving:NextDeveloper\Marketplace\Products', $model);
    }

    /**
     * @param Model $model
     *
     * @return mixed
     */
    public function saved(Model $model)
    {
        Events::fire('saved:NextDeveloper\Marketplace\Products', $model);
    }


    /**
     * @param Model $model
     */
    public function updating(Model $model)
    {
        throw_if(
            !UserHelper::can('update', $model),
            new NotAllowedException('You are not allowed to update this record')
        );

        Events::fire('updating:NextDeveloper\Marketplace\Products', $model);
    }

    /**
     * @param Model $model
     *
     * @return mixed
     */
    public function updated(Model $model)
    {
        Events::fire('updated:NextDeveloper\Marketplace\Products', $model);
    }


    /**
     * @param Model $model
     */
    public function deleting(Model $model)
    {
        throw_if(
            !UserHelper::can('delete', $model),
            new NotAllowedException('You are not allowed to delete this record')
        );

        Events::fire('deleting:NextDeveloper\Marketplace\Products', $model);
    }

    /**
     * @param Model $model
     *
     * @return mixed
     */
    public function deleted(Model $model)
    {
        // A soft delete keeps images and documents so the product can be restored; its plans and store
        // links go to the trash with it (same deleted_at, see ProductLifecycleService::restore()).
        if (! $model->isForceDeleting()) {
            try {
                \NextDeveloper\Marketplace\Services\ProductLifecycleService::cascadeSoftDelete($model);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning(__METHOD__.' - cascade soft delete failed', ['product' => $model->uuid, 'error' => $e->getMessage()]);
            }
        } else {
            // Added: drop the product's image references (the files themselves stay with the customer).
            try {
                \NextDeveloper\Marketplace\Services\ProductImagesService::detachAll($model);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning(__METHOD__.' - image cleanup failed', ['product' => $model->uuid, 'error' => $e->getMessage()]);
            }

            // Added (leo4#1398): and its document rows (the files stay; see ProductDocumentsService::detachAll()).
            try {
                \NextDeveloper\Marketplace\Services\ProductDocumentsService::detachAll($model);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning(__METHOD__.' - document cleanup failed', ['product' => $model->uuid, 'error' => $e->getMessage()]);
            }

            // Added (leo4#1583): and its video and download rows (download files stay, like documents).
            try {
                \NextDeveloper\Marketplace\Services\ProductMediaService::detachAll($model);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning(__METHOD__.' - video/download cleanup failed', ['product' => $model->uuid, 'error' => $e->getMessage()]);
            }

        }

        Events::fire('deleted:NextDeveloper\Marketplace\Products', $model);
    }

    /**
     * @param Model $model
     *
     * @return mixed
     */
    public function restoring(Model $model)
    {
        throw_if(
            !UserHelper::can('restore', $model),
            new NotAllowedException('You are not allowed to restore this record')
        );

        Events::fire('restoring:NextDeveloper\Marketplace\Products', $model);
    }

    /**
     * @param Model $model
     *
     * @return mixed
     */
    public function restored(Model $model)
    {
        Events::fire('restored:NextDeveloper\Marketplace\Products', $model);
    }
    // EDIT AFTER HERE - WARNING: ABOVE THIS LINE MAY BE REGENERATED AND YOU MAY LOSE CODE
}
