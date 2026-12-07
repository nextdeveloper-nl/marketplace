<?php

namespace NextDeveloper\Marketplace\Http\Requests\ProductsCsv;

use NextDeveloper\Commons\Http\Requests\AbstractFormRequest;
use NextDeveloper\Marketplace\Services\ProductCsvImportService;

/**
 * leo4#1479: upload of a product CSV for one market.
 */
class ProductsCsvImportRequest extends AbstractFormRequest
{
    public const MAX_KB = 5120;

    /**
     * @return array<string, string>
     */
    public function rules(): array
    {
        return [
            'file' => 'required|file|mimes:csv,txt|max:'.self::MAX_KB,
            'marketplace_market_id' => 'required|uuid',
            'dry_run' => 'nullable|boolean',
            'on_existing' => 'nullable|string|in:'.implode(',', ProductCsvImportService::ON_EXISTING),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.required' => 'Choose a CSV file to import.',
            'file.mimes' => 'Only CSV files can be imported. In Excel, use "Save as" > "CSV UTF-8".',
            'file.max' => 'A CSV file can be at most '.(int) (self::MAX_KB / 1024).' MB.',
            'marketplace_market_id.required' => 'Choose the market to import the products into.',
            'on_existing.in' => 'on_existing must be update or skip.',
        ];
    }
}
