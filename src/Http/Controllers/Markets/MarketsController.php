<?php

namespace NextDeveloper\Marketplace\Http\Controllers\Markets;

use Illuminate\Http\Request;
use NextDeveloper\Marketplace\Http\Controllers\AbstractController;
use NextDeveloper\Commons\Http\Response\ResponsableFactory;
use NextDeveloper\Marketplace\Http\Requests\Markets\MarketsUpdateRequest;
use NextDeveloper\Marketplace\Database\Filters\MarketsQueryFilter;
use NextDeveloper\Marketplace\Database\Models\Markets;
use NextDeveloper\Marketplace\Services\MarketsService;
use NextDeveloper\Marketplace\Http\Requests\Markets\MarketsCreateRequest;
use NextDeveloper\Commons\Http\Traits\Tags;use NextDeveloper\Commons\Http\Traits\Addresses;
class MarketsController extends AbstractController
{
    private $model = Markets::class;

    use Tags;
    use Addresses;
    /**
     * This method returns the list of markets.
     *
     * optional http params:
     * - paginate: If you set paginate parameter, the result will be returned paginated.
     *
     * @param  MarketsQueryFilter $filter  An object that builds search query
     * @param  Request            $request Laravel request object, this holds all data about request. Automatically populated.
     * @return \Illuminate\Http\JsonResponse
     */
    public function index(MarketsQueryFilter $filter, Request $request)
    {
        $data = MarketsService::get($filter, $request->all());

        return ResponsableFactory::makeResponse($this, $data);
    }

    /**
     * This function returns the list of actions that can be performed on this object.
     *
     * @return void
     */
    public function getActions()
    {
        $data = MarketsService::getActions();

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
        $actionId = MarketsService::doAction($objectId, $action, request()->all());

        return $this->withArray(
            [
            'action_id' =>  $actionId
            ]
        );
    }

    /**
     * This method receives ID for the related model and returns the item to the client.
     *
     * @param  $marketsId
     * @return mixed|null
     * @throws \Laravel\Octane\Exceptions\DdException
     */
    public function show($ref)
    {
        //  Here we are not using Laravel Route Model Binding. Please check routeBinding.md file
        //  in NextDeveloper Platform Project
        $model = MarketsService::getByRef($ref);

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
        $objects = MarketsService::relatedObjects($ref, $subObject);

        return ResponsableFactory::makeResponse($this, $objects);
    }

    /**
     * This method created Markets object on database.
     *
     * @param  MarketsCreateRequest $request
     * @return mixed|null
     * @throws \NextDeveloper\Commons\Exceptions\CannotCreateModelException
     */
    public function store(MarketsCreateRequest $request)
    {
        if($request->has('validateOnly') && $request->get('validateOnly') == true) {
            return [
                'validation'    =>  'success'
            ];
        }

        $model = MarketsService::create($request->validated());

        return ResponsableFactory::makeResponse($this, $model);
    }

    /**
     * This method updates Markets object on database.
     *
     * @param  $marketsId
     * @param  MarketsUpdateRequest $request
     * @return mixed|null
     * @throws \NextDeveloper\Commons\Exceptions\CannotCreateModelException
     */
    public function update($marketsId, MarketsUpdateRequest $request)
    {
        if($request->has('validateOnly') && $request->get('validateOnly') == true) {
            return [
                'validation'    =>  'success'
            ];
        }

        $model = MarketsService::update($marketsId, $request->validated());

        return ResponsableFactory::makeResponse($this, $model);
    }

    /**
     * This method updates Markets object on database.
     *
     * @param  $marketsId
     * @return mixed|null
     * @throws \NextDeveloper\Commons\Exceptions\CannotCreateModelException
     */
    public function destroy($marketsId)
    {
        $model = MarketsService::delete($marketsId);

        return $this->noContent();
    }

    // EDIT AFTER HERE - WARNING: ABOVE THIS LINE MAY BE REGENERATED AND YOU MAY LOSE CODE

    /**
     * Product and 30-day order counts for every market of the current account.
     */
    public function stats()
    {
        return response()->json(['data' => \NextDeveloper\Marketplace\Services\MarketLifecycleService::stats()]);
    }

    /**
     * Whether creating a market also creates an S3 bucket for the current account, and what that bucket costs.
     */
    public function storageInfo()
    {
        return response()->json(['data' => \NextDeveloper\Marketplace\Services\MarketplaceBucketsService::storageInfo()]);
    }

    /**
     * What deleting the market leaves behind.
     *
     * @param  string  $ref
     */
    public function impact($ref)
    {
        return response()->json(['data' => \NextDeveloper\Marketplace\Services\MarketLifecycleService::impact($ref)]);
    }

    /**
     * Moves every product of the market to another market of the same account.
     *
     * @param  string  $ref
     */
    public function moveProducts($ref, Request $request)
    {
        $validated = $request->validate([
            'target_market_id' => 'required|uuid',
        ]);

        return response()->json(['data' => \NextDeveloper\Marketplace\Services\MarketLifecycleService::moveProducts($ref, $validated['target_market_id'])]);
    }

    /**
     * The market's website connection (leo4#1480): website address, public key and the ready-to-copy endpoints.
     *
     * @throws \NextDeveloper\Commons\Exceptions\NotAllowedException|\NextDeveloper\Commons\Exceptions\NotFoundException
     */
    public function website($ref)
    {
        return response()->json(['data' => \NextDeveloper\Marketplace\Services\MarketWebsiteService::connection($ref)]);
    }

    /**
     * Connects the market to a website or changes the connection; the key is created once and kept.
     *
     * @throws \NextDeveloper\Commons\Exceptions\NotAllowedException|\NextDeveloper\Commons\Exceptions\NotFoundException
     */
    public function saveWebsite($ref, \NextDeveloper\Marketplace\Http\Requests\Markets\MarketWebsiteRequest $request)
    {
        $validated = $request->validated();

        return response()->json(['data' => \NextDeveloper\Marketplace\Services\MarketWebsiteService::connect(
            $ref,
            $validated['website_url'],
            $validated['product_url_template'] ?? null,
            $validated['allowed_origins'] ?? []
        )]);
    }

    /**
     * Replaces the website key; the old key stops working at once.
     *
     * @throws \NextDeveloper\Commons\Exceptions\NotAllowedException|\NextDeveloper\Commons\Exceptions\NotFoundException
     */
    public function rotateWebsiteKey($ref)
    {
        return response()->json(['data' => \NextDeveloper\Marketplace\Services\MarketWebsiteService::rotateKey($ref)]);
    }

    /**
     * Disconnects the website: the key stops working and the settings are cleared.
     *
     * @throws \NextDeveloper\Commons\Exceptions\NotAllowedException|\NextDeveloper\Commons\Exceptions\NotFoundException
     */
    public function disconnectWebsite($ref)
    {
        return response()->json(['data' => \NextDeveloper\Marketplace\Services\MarketWebsiteService::disconnect($ref)]);
    }

}
