<?php

namespace NextDeveloper\Marketplace\Http\Controllers\Products;

use Illuminate\Http\Request;
use NextDeveloper\Marketplace\Http\Controllers\AbstractController;
use NextDeveloper\Commons\Http\Response\ResponsableFactory;
use NextDeveloper\Marketplace\Http\Requests\Products\ProductsUpdateRequest;
use NextDeveloper\Marketplace\Database\Filters\ProductsQueryFilter;
use NextDeveloper\Marketplace\Database\Models\Products;
use NextDeveloper\Marketplace\Services\ProductsService;
use NextDeveloper\Marketplace\Http\Requests\Products\ProductsCreateRequest;
use NextDeveloper\Commons\Http\Traits\Tags;use NextDeveloper\Commons\Http\Traits\Addresses;
class ProductsController extends AbstractController
{
    private $model = Products::class;

    use Tags;
    use Addresses;
    /**
     * This method returns the list of products.
     *
     * optional http params:
     * - paginate: If you set paginate parameter, the result will be returned paginated.
     *
     * @param  ProductsQueryFilter $filter  An object that builds search query
     * @param  Request             $request Laravel request object, this holds all data about request. Automatically populated.
     * @return \Illuminate\Http\JsonResponse
     */
    public function index(ProductsQueryFilter $filter, Request $request)
    {
        $data = ProductsService::get($filter, $request->all());

        return ResponsableFactory::makeResponse($this, $data);
    }

    /**
     * This function returns the list of actions that can be performed on this object.
     *
     * @return void
     */
    public function getActions()
    {
        $data = ProductsService::getActions();

        return ResponsableFactory::makeResponse($this, $data);
    }

    /**
     * Makes the related action to the object
     *
     * @param  $objectId
     * @param  $action
     * @return array
     */
    public function doAction($objectId, $action)
    {
        $actionId = ProductsService::doAction($objectId, $action, request()->all());

        return $this->withArray(
            [
            'action_id' =>  $actionId
            ]
        );
    }

    /**
     * This method receives ID for the related model and returns the item to the client.
     *
     * @param  $productsId
     * @return mixed|null
     * @throws \Laravel\Octane\Exceptions\DdException
     */
    public function show($ref)
    {
        //  Here we are not using Laravel Route Model Binding. Please check routeBinding.md file
        //  in NextDeveloper Platform Project
        $model = ProductsService::getByRef($ref);

        return ResponsableFactory::makeResponse($this, $model);
    }

    /**
     * This method returns the list of sub objects the related object. Sub object means an object which is preowned by
     * this object.
     *
     * It can be tags, addresses, states etc.
     *
     * @param  $ref
     * @param  $subObject
     * @return void
     */
    public function relatedObjects($ref, $subObject)
    {
        $objects = ProductsService::relatedObjects($ref, $subObject);

        return ResponsableFactory::makeResponse($this, $objects);
    }

    /**
     * This method created Products object on database.
     *
     * @param  ProductsCreateRequest $request
     * @return mixed|null
     * @throws \NextDeveloper\Commons\Exceptions\CannotCreateModelException
     */
    public function store(ProductsCreateRequest $request)
    {
        if($request->has('validateOnly') && $request->get('validateOnly') == true) {
            return [
                'validation'    =>  'success'
            ];
        }

        $model = ProductsService::create($request->validated());

        return ResponsableFactory::makeResponse($this, $model);
    }

    /**
     * This method updates Products object on database.
     *
     * @param  $productsId
     * @param  ProductsUpdateRequest $request
     * @return mixed|null
     * @throws \NextDeveloper\Commons\Exceptions\CannotCreateModelException
     */
    public function update($productsId, ProductsUpdateRequest $request)
    {
        if($request->has('validateOnly') && $request->get('validateOnly') == true) {
            return [
                'validation'    =>  'success'
            ];
        }

        $model = ProductsService::update($productsId, $request->validated());

        return ResponsableFactory::makeResponse($this, $model);
    }

    /**
     * This method updates Products object on database.
     *
     * @param  $productsId
     * @return mixed|null
     * @throws \NextDeveloper\Commons\Exceptions\CannotCreateModelException
     */
    public function destroy($productsId)
    {
        $model = ProductsService::delete($productsId);

        return $this->noContent();
    }

    // EDIT AFTER HERE - WARNING: ABOVE THIS LINE MAY BE REGENERATED AND YOU MAY LOSE CODE

    /**
     * Moves the product to a lifecycle: published, draft, maintenance or archived.
     *
     * @param  string  $ref
     */
    public function lifecycle($ref, Request $request)
    {
        $validated = $request->validate([
            'lifecycle' => 'required|string|in:'.implode(',', \NextDeveloper\Marketplace\Services\ProductLifecycleService::LIFECYCLES),
        ]);

        $model = \NextDeveloper\Marketplace\Services\ProductLifecycleService::setLifecycle($ref, $validated['lifecycle']);

        return ResponsableFactory::makeResponse($this, $model);
    }

    /**
     * Archives the product: hidden from every listing, kept with its plans, orders and store links.
     *
     * @param  string  $ref
     */
    public function archive($ref)
    {
        $model = \NextDeveloper\Marketplace\Services\ProductLifecycleService::setLifecycle($ref, 'archived');

        return ResponsableFactory::makeResponse($this, $model);
    }

    /**
     * Takes the product out of the archive as a draft, so it is not listed again before it is checked.
     *
     * @param  string  $ref
     */
    public function unarchive($ref)
    {
        $model = \NextDeveloper\Marketplace\Services\ProductLifecycleService::setLifecycle($ref, 'draft');

        return ResponsableFactory::makeResponse($this, $model);
    }

    /**
     * Brings a deleted product back with the plans and store links deleted together with it.
     *
     * @param  string  $ref
     */
    public function restore($ref)
    {
        $model = \NextDeveloper\Marketplace\Services\ProductLifecycleService::restore($ref);

        return ResponsableFactory::makeResponse($this, $model);
    }

    /**
     * What archiving or deleting the product touches: plans, orders, subscriptions, store links.
     *
     * @param  string  $ref
     */
    public function impact($ref)
    {
        return response()->json(['data' => \NextDeveloper\Marketplace\Services\ProductLifecycleService::impact($ref)]);
    }

    /**
     * Lifecycle counts, trash size, duplicate SKUs and products without plans for one market.
     */
    public function stats(Request $request)
    {
        $validated = $request->validate([
            'marketplace_market_id' => 'required|uuid',
        ]);

        return response()->json(['data' => \NextDeveloper\Marketplace\Services\ProductLifecycleService::stats($validated['marketplace_market_id'])]);
    }

    /**
     * The current account's deleted products, optionally of one market.
     */
    public function trash(Request $request)
    {
        $validated = $request->validate([
            'marketplace_market_id' => 'nullable|uuid',
        ]);

        return response()->json(['data' => \NextDeveloper\Marketplace\Services\ProductLifecycleService::trash($validated['marketplace_market_id'] ?? null)]);
    }

}
