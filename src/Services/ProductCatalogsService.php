<?php

namespace NextDeveloper\Marketplace\Services;

use NextDeveloper\Commons\Helpers\DatabaseHelper;
use NextDeveloper\Marketplace\Helpers\ProductSpecifications;
use NextDeveloper\Marketplace\Services\AbstractServices\AbstractProductCatalogsService;
use Override;

/**
 * This class is responsible from managing the data for ProductCatalogs
 *
 * Class ProductCatalogsService.
 */
class ProductCatalogsService extends AbstractProductCatalogsService
{
    // EDIT AFTER HERE - WARNING: ABOVE THIS LINE MAY BE REGENERATED AND YOU MAY LOSE CODE

    #[Override]
    public static function create(array $data)
    {
        if (array_key_exists('common_currency_id', $data)) {
            $data['common_currency_id'] = DatabaseHelper::uuidToId(
                '\NextDeveloper\Commons\Database\Models\Currencies',
                $data['common_currency_id']
            );
        }

        $data = self::normalizeSpecifications($data);

        return parent::create($data);
    }

    #[Override]
    public static function update($id, array $data)
    {
        if (array_key_exists('common_currency_id', $data)) {
            $data['common_currency_id'] = DatabaseHelper::uuidToId(
                '\NextDeveloper\Commons\Database\Models\Currencies',
                $data['common_currency_id']
            );
        }

        $data = self::normalizeSpecifications($data);

        return parent::update($id, $data);
    }

    /**
     * leo4#1582: stores the specifications table trimmed, without empty rows or groups, and NULL when empty
     * (the request has already checked it with ProductSpecifications::errors).
     */
    private static function normalizeSpecifications(array $data): array
    {
        if (array_key_exists('specifications', $data)) {
            $data['specifications'] = ProductSpecifications::normalize($data['specifications']);
        }

        return $data;
    }
}
