<?php

namespace NextDeveloper\Marketplace\Http\Controllers\Policies;

use NextDeveloper\Marketplace\Http\Controllers\AbstractController;
use NextDeveloper\Marketplace\Services\ProductPoliciesService;

/**
 * The policies that apply to a product (leo4#1567). {policy} is after_sales, support, refund_policy or eula.
 * Overrides are written as before: the text on the product, the PDF as a product document of the policy's type.
 */
class ProductPoliciesController extends AbstractController
{
    /** GET /marketplace/products/{product}/policies */
    public function index($ref)
    {
        return response()->json(['data' => ProductPoliciesService::forProduct($ref)]);
    }

    /** GET /marketplace/products/{product}/policies/{policy}/document */
    public function document($ref, $policy)
    {
        return ProductPoliciesService::download($ref, $policy);
    }

    /** DELETE /marketplace/products/{product}/policies/{policy} - back to the market default. */
    public function destroy($ref, $policy)
    {
        ProductPoliciesService::clearOverride($ref, $policy);

        return response()->json(['data' => ProductPoliciesService::forProduct($ref)]);
    }
}
