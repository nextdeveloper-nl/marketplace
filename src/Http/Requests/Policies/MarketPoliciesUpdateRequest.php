<?php

namespace NextDeveloper\Marketplace\Http\Requests\Policies;

use NextDeveloper\Commons\Http\Requests\AbstractFormRequest;
use NextDeveloper\Marketplace\Helpers\MarketPolicies;

class MarketPoliciesUpdateRequest extends AbstractFormRequest
{
    /**
     * @return array<string, string>
     */
    public function rules(): array
    {
        return array_fill_keys(MarketPolicies::types(), 'sometimes|nullable|string');
    }
}
