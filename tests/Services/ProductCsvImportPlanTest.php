<?php

namespace NextDeveloper\Marketplace\Tests\Services;

use Illuminate\Support\Collection;
use NextDeveloper\Marketplace\Helpers\ProductCsv;
use NextDeveloper\Marketplace\Services\ProductCsvImportService;
use PHPUnit\Framework\TestCase;

/**
 * leo4#1479: what each CSV row does (create / update / skip / error), given what the market already has.
 * No database needed: the market's products, plans, categories and currencies come as the context.
 */
class ProductCsvImportPlanTest extends TestCase
{
    /**
     * Market with product 10 (slug "blue-shirt", plan SKU "SH-1", has an image) and product 11 (slug "mug",
     * no plan, no image). SKU "DUP" is used by both.
     *
     * @return array<string, mixed>
     */
    private function context(): array
    {
        return [
            'currencies' => ['USD' => 1, 'TRY' => 2],
            'market_currency_id' => 2,
            'categories' => ['shirts' => 'cat-uuid-1', 'giyim' => 'cat-uuid-1'],
            'products' => new Collection([
                10 => (object) ['id' => 10, 'uuid' => 'product-10', 'slug' => 'blue-shirt'],
                11 => (object) ['id' => 11, 'uuid' => 'product-11', 'slug' => 'mug'],
            ]),
            'products_by_uuid' => ['0a0a0a0a-0000-4000-8000-000000000010' => 10, '0a0a0a0a-0000-4000-8000-000000000011' => 11],
            'products_by_slug' => ['blue-shirt' => 10, 'mug' => 11],
            'products_by_sku' => ['sh-1' => [10 => 'plan-10'], 'dup' => [10 => 'plan-10', 11 => 'plan-11']],
            'first_plan' => [10 => 'plan-10'],
            'with_images' => [10 => 0],
        ];
    }

    /**
     * @param  array<string, string>  $values
     * @return array<string, mixed>
     */
    private function plan(array $values, string $onExisting = 'update'): array
    {
        $row = ['line' => 2] + ProductCsv::validateRow($values);

        return ProductCsvImportService::planRow($row, $this->context(), $onExisting);
    }

    public function test_new_product_is_created(): void
    {
        $plan = $this->plan(['name' => 'Hat', 'sku' => 'HAT-1', 'price' => '10', 'currency' => 'usd', 'category' => 'Shirts']);

        $this->assertSame('create', $plan['status']);
        $this->assertSame([], $plan['errors']);
        $this->assertNull($plan['product_id']);
        $this->assertNull($plan['plan']);
        $this->assertSame(1, $plan['currency_id']);
        $this->assertSame('cat-uuid-1', $plan['category_id']);
    }

    public function test_existing_product_is_found_by_sku_case_insensitively(): void
    {
        $plan = $this->plan(['name' => 'Blue shirt v2', 'sku' => 'sh-1', 'price' => '12']);

        $this->assertSame('update', $plan['status']);
        $this->assertSame('product-10', $plan['product_id']);
        $this->assertSame('plan-10', $plan['plan']);
    }

    public function test_existing_product_is_found_by_slug_and_its_first_plan_is_used(): void
    {
        $plan = $this->plan(['name' => 'Blue shirt', 'slug' => 'blue-shirt', 'stock' => '4']);

        $this->assertSame('update', $plan['status']);
        $this->assertSame('plan-10', $plan['plan']);
    }

    public function test_id_from_an_export_finds_the_product_even_without_sku_or_slug(): void
    {
        $plan = $this->plan(['id' => '0A0A0A0A-0000-4000-8000-000000000011', 'name' => 'Mug renamed']);

        $this->assertSame('update', $plan['status']);
        $this->assertSame('product-11', $plan['product_id']);
    }

    public function test_id_of_another_market_is_an_error_not_a_new_product(): void
    {
        $plan = $this->plan(['id' => '0a0a0a0a-0000-4000-8000-000000000099', 'name' => 'Ghost']);

        $this->assertSame('error', $plan['status']);
        $this->assertStringStartsWith('id:', $plan['errors'][0]);
    }

    public function test_id_with_the_sku_of_another_product_is_an_error(): void
    {
        $plan = $this->plan(['id' => '0a0a0a0a-0000-4000-8000-000000000011', 'name' => 'Mug', 'sku' => 'SH-1']);

        $this->assertSame('error', $plan['status']);
        $this->assertStringStartsWith('sku:', $plan['errors'][0]);
    }

    public function test_id_with_its_own_sku_updates_that_plan(): void
    {
        $plan = $this->plan(['id' => '0a0a0a0a-0000-4000-8000-000000000010', 'name' => 'Blue', 'sku' => 'SH-1', 'price' => '9']);

        $this->assertSame('update', $plan['status']);
        $this->assertSame('plan-10', $plan['plan']);
    }

    public function test_existing_product_is_skipped_when_asked(): void
    {
        $plan = $this->plan(['name' => 'Blue shirt', 'sku' => 'SH-1'], 'skip');

        $this->assertSame('skip', $plan['status']);
        $this->assertSame('product-10', $plan['product_id']);
    }

    public function test_sku_and_slug_of_different_products_is_an_error(): void
    {
        $plan = $this->plan(['name' => 'X', 'sku' => 'SH-1', 'slug' => 'mug']);

        $this->assertSame('error', $plan['status']);
        $this->assertStringStartsWith('slug:', $plan['errors'][0]);
    }

    public function test_sku_shared_by_several_products_is_an_error(): void
    {
        $plan = $this->plan(['name' => 'X', 'sku' => 'DUP']);

        $this->assertSame('error', $plan['status']);
        $this->assertStringContainsString('more than one product', $plan['errors'][0]);
    }

    public function test_unknown_category_and_currency_are_errors(): void
    {
        $plan = $this->plan(['name' => 'X', 'price' => '1', 'category' => 'Secret', 'currency' => 'XYZ']);

        $this->assertSame('error', $plan['status']);
        $this->assertCount(2, $plan['errors']);
    }

    public function test_new_product_with_stock_but_no_price_is_an_error(): void
    {
        $plan = $this->plan(['name' => 'X', 'stock' => '5']);

        $this->assertSame('error', $plan['status']);
        $this->assertStringStartsWith('price:', $plan['errors'][0]);
    }

    public function test_new_product_with_only_a_name_is_created_without_a_plan(): void
    {
        $this->assertSame('create', $this->plan(['name' => 'Just a name'])['status']);
    }

    public function test_stock_for_a_product_without_a_plan_needs_a_price(): void
    {
        $plan = $this->plan(['name' => 'Mug', 'slug' => 'mug', 'stock' => '3']);

        $this->assertSame('error', $plan['status']);
        $this->assertStringContainsString('no plan yet', $plan['errors'][0]);
    }

    public function test_specifications_need_a_plan_to_live_on(): void
    {
        $new = $this->plan(['name' => 'X', 'specifications' => 'Weight | 2 | kg']);
        $planless = $this->plan(['name' => 'Mug', 'slug' => 'mug', 'specifications' => 'Weight | 2 | kg']);
        $withPlan = $this->plan(['name' => 'Blue shirt', 'sku' => 'SH-1', 'specifications' => "Weight | 2 | kg\nMaterial | Cotton"]);

        $this->assertSame('error', $new['status']);
        $this->assertStringStartsWith('price:', $new['errors'][0]);
        $this->assertSame('error', $planless['status']);
        $this->assertStringContainsString('no plan yet', $planless['errors'][0]);
        $this->assertSame('update', $withPlan['status']);
        $this->assertSame([['title' => null, 'items' => [
            ['label' => 'Weight', 'value' => '2', 'unit' => 'kg'],
            ['label' => 'Material', 'value' => 'Cotton', 'unit' => null],
        ]]], $withPlan['data']['specifications']);
    }

    public function test_public_needs_an_image(): void
    {
        $this->assertSame('error', $this->plan(['name' => 'Hat', 'public' => 'yes'])['status']);
        $this->assertSame('error', $this->plan(['name' => 'Mug', 'slug' => 'mug', 'public' => 'yes'])['status']);

        //  An image in the row, or one the product already has, is enough.
        $this->assertSame('create', $this->plan(['name' => 'Hat', 'public' => 'yes', 'image_urls' => 'https://cdn.example.com/h.jpg'])['status']);
        $this->assertSame('update', $this->plan(['name' => 'Blue', 'slug' => 'blue-shirt', 'public' => 'yes'])['status']);
    }

    public function test_cell_errors_are_kept(): void
    {
        $plan = $this->plan(['name' => 'X', 'price' => 'free']);

        $this->assertSame('error', $plan['status']);
        $this->assertStringStartsWith('price:', $plan['errors'][0]);
    }
}
