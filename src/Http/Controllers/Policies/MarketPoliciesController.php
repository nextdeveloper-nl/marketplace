<?php

namespace NextDeveloper\Marketplace\Http\Controllers\Policies;

use NextDeveloper\Marketplace\Http\Controllers\AbstractController;
use NextDeveloper\Marketplace\Http\Requests\Policies\MarketPoliciesUpdateRequest;
use NextDeveloper\Marketplace\Http\Requests\Policies\PolicyDocumentUploadRequest;
use NextDeveloper\Marketplace\Services\MarketPoliciesService;

/**
 * The default policies of a market (leo4#1567). {policy} is after_sales, support, refund_policy or eula.
 * Delegates to MarketPoliciesService; every write answers with the market's policies after the change.
 */
class MarketPoliciesController extends AbstractController
{
    /** GET /marketplace/markets/{market}/policies */
    public function index($ref)
    {
        return response()->json(['data' => MarketPoliciesService::get($ref)]);
    }

    /** PUT|PATCH /marketplace/markets/{market}/policies - body: policy type => text; missing types are left alone. */
    public function update($ref, MarketPoliciesUpdateRequest $request)
    {
        return response()->json(['data' => MarketPoliciesService::saveTexts($ref, $request->validated())]);
    }

    /** POST /marketplace/markets/{market}/policies/{policy}/document (multipart: `file`, optional `name`) */
    public function storeDocument($ref, $policy, PolicyDocumentUploadRequest $request)
    {
        return response()->json([
            'data' => MarketPoliciesService::uploadDocument($ref, $policy, $request->file('file'), $request->validated('name')),
        ], 201);
    }

    /** GET /marketplace/markets/{market}/policies/{policy}/document */
    public function document($ref, $policy)
    {
        return MarketPoliciesService::download($ref, $policy);
    }

    /** DELETE /marketplace/markets/{market}/policies/{policy}/document */
    public function destroyDocument($ref, $policy)
    {
        return response()->json(['data' => MarketPoliciesService::removeDocument($ref, $policy)]);
    }
}
