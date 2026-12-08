<?php

namespace NextDeveloper\Marketplace\Http\Requests\Markets;

use Closure;
use NextDeveloper\Commons\Http\Requests\AbstractFormRequest;
use NextDeveloper\Marketplace\Helpers\MarketWebsite;

/**
 * Connects a market to the seller's website, or changes the connection (leo4#1480).
 */
class MarketWebsiteRequest extends AbstractFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $httpAddress = function (string $attribute, mixed $value, Closure $fail): void {
            if (MarketWebsite::originOf(is_string($value) ? $value : null) === null) {
                $fail('Enter a website address starting with https:// (or http://).');
            }
        };

        return [
            'website_url' => ['required', 'string', 'max:500', $httpAddress],
            'product_url_template' => ['nullable', 'string', 'max:500', function (string $attribute, mixed $value, Closure $fail): void {
                if ($value !== null && $value !== '' && ! MarketWebsite::isValidProductUrlTemplate($value)) {
                    $fail('The product page address must start with https:// and contain {slug} or {id}.');
                }
            }],
            'allowed_origins' => ['nullable', 'array', 'max:'.MarketWebsite::MAX_EXTRA_ORIGINS],
            'allowed_origins.*' => ['string', 'max:500', $httpAddress],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'website_url.required' => 'Enter the address of your website.',
            'allowed_origins.max' => 'You can add at most '.MarketWebsite::MAX_EXTRA_ORIGINS.' extra addresses.',
        ];
    }
}
