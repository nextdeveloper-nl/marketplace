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
            if (! MarketWebsite::isWebsiteAddress(is_string($value) ? $value : null)) {
                $fail('Enter only the website address, like https://shop.example.com (nothing after the domain).');
            }
        };

        return [
            'website_url' => ['required', 'string', 'max:500', $httpAddress],
            'product_url_template' => ['nullable', 'string', 'max:500', function (string $attribute, mixed $value, Closure $fail): void {
                if ($value !== null && $value !== '' && ! MarketWebsite::isValidProductUrlTemplate($value)) {
                    $fail('The product page address must be one https:// address on a real domain and contain {slug} or {id}.');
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
