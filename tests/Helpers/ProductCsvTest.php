<?php

namespace NextDeveloper\Marketplace\Tests\Helpers;

use NextDeveloper\Marketplace\Helpers\ProductCsv;
use NextDeveloper\Marketplace\Helpers\ProductSpecifications;
use PHPUnit\Framework\TestCase;

/**
 * leo4#1479: the product CSV format. No database needed.
 */
class ProductCsvTest extends TestCase
{
    public function test_template_parses_back_into_one_valid_row(): void
    {
        $parsed = ProductCsv::parse(ProductCsv::template());

        $this->assertSame(ProductCsv::COLUMNS, $parsed['columns']);
        $this->assertCount(1, $parsed['rows']);
        $this->assertSame(2, $parsed['rows'][0]['line']);

        $checked = ProductCsv::validateRow($parsed['rows'][0]['values']);

        $this->assertSame([], $checked['errors']);
        $this->assertSame('Example T-shirt', $checked['data']['name']);
        $this->assertSame(199.9, $checked['data']['price']);
        $this->assertSame(25, $checked['data']['stock']);
        $this->assertFalse($checked['data']['public']);
        $this->assertCount(2, $checked['data']['image_urls']);
        $this->assertSame([
            ['title' => null, 'items' => [['label' => 'Material', 'value' => '100% cotton', 'unit' => null], ['label' => 'Weight', 'value' => '180', 'unit' => 'g']]],
            ['title' => 'Care', 'items' => [['label' => 'Washing', 'value' => '30', 'unit' => '°C']]],
        ], $checked['data']['specifications']);
    }

    public function test_header_is_matched_loosely_and_bom_and_semicolons_are_read(): void
    {
        $parsed = ProductCsv::parse("\xEF\xBB\xBFName;SKU;Image URLs;stock-status\nShirt;S-1;https://cdn.example.com/a.jpg;in_stock\n");

        $this->assertSame(['name', 'sku', 'image_urls', 'stock_status'], $parsed['columns']);
        $this->assertSame('S-1', $parsed['rows'][0]['values']['sku']);
        $this->assertSame('in_stock', $parsed['rows'][0]['values']['stock_status']);
    }

    public function test_quoted_cells_keep_commas_and_new_lines(): void
    {
        $parsed = ProductCsv::parse("name,description\n\"Shirt, blue\",\"Line one\nLine two\"\n");

        $this->assertSame('Shirt, blue', $parsed['rows'][0]['values']['name']);
        $this->assertSame("Line one\nLine two", $parsed['rows'][0]['values']['description']);
    }

    public function test_blank_rows_are_skipped_and_line_numbers_follow_the_file(): void
    {
        $parsed = ProductCsv::parse("name,sku\nA,1\n,\n\nB,2\n");

        $this->assertSame([2, 5], array_column($parsed['rows'], 'line'));
    }

    public function test_windows_1254_file_is_read_as_utf8(): void
    {
        $parsed = ProductCsv::parse(iconv('UTF-8', 'Windows-1254', "name\nÇiçekli gömlek\n"));

        $this->assertSame('Çiçekli gömlek', $parsed['rows'][0]['values']['name']);
    }

    public function test_unknown_column_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown column(s): prize');

        ProductCsv::parse("name,prize\nA,1\n");
    }

    public function test_missing_name_column_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing required column(s): name');

        ProductCsv::parse("sku,price\nA,1\n");
    }

    public function test_repeated_column_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('more than once: sku');

        ProductCsv::parse("name,sku,SKU\nA,1,2\n");
    }

    public function test_file_without_rows_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('no product rows');

        ProductCsv::parse("name,sku\n");
    }

    public function test_too_many_rows_are_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('at most '.ProductCsv::MAX_ROWS);

        ProductCsv::parse("name\n".str_repeat("x\n", ProductCsv::MAX_ROWS + 1));
    }

    public function test_every_bad_cell_is_reported(): void
    {
        $checked = ProductCsv::validateRow([
            'name' => '',
            'slug' => 'Not a slug!',
            'price' => '-5',
            'currency' => 'dollars',
            'stock' => '2.5',
            'stock_status' => 'lost',
            'status' => 'live',
            'public' => 'maybe',
            'image_urls' => 'ftp://example.com/a.jpg|http://127.0.0.1/b.jpg|http://localhost/c.jpg',
        ]);

        $fields = array_map(fn ($e) => strstr($e, ':', true), $checked['errors']);

        $this->assertSame(
            ['name', 'slug', 'price', 'currency', 'stock', 'stock_status', 'status', 'public', 'image_urls', 'image_urls', 'image_urls'],
            $fields
        );
    }

    public function test_values_are_normalized_and_empty_cells_left_out(): void
    {
        $checked = ProductCsv::validateRow([
            'name' => 'Shirt',
            'slug' => 'Blue-Shirt',
            'price' => '1 299,50',
            'currency' => 'try',
            'stock' => '0',
            'status' => 'Published',
            'public' => 'Evet',
            'description' => '',
            'image_urls' => "https://cdn.example.com/a.jpg\nhttps://cdn.example.com/a.jpg | https://cdn.example.com/b.jpg",
        ]);

        $this->assertSame([], $checked['errors']);
        $this->assertSame([
            'name' => 'Shirt',
            'slug' => 'blue-shirt',
            'price' => 1299.5,
            'currency' => 'TRY',
            'stock' => 0,
            'status' => 'published',
            'public' => true,
            'image_urls' => ['https://cdn.example.com/a.jpg', 'https://cdn.example.com/b.jpg'],
        ], $checked['data']);
    }

    public function test_ambiguous_thousands_separator_is_rejected(): void
    {
        $this->assertNull(ProductCsv::parseNumber('1,234.50'));
        $this->assertSame(12.5, ProductCsv::parseNumber('12,5'));
        $this->assertSame(12.0, ProductCsv::parseNumber('12'));
    }

    public function test_repeated_sku_or_slug_in_the_file_is_reported_on_the_later_line(): void
    {
        $errors = ProductCsv::duplicateKeys([
            ['line' => 2, 'data' => ['sku' => 'A-1', 'slug' => 'a']],
            ['line' => 3, 'data' => ['sku' => 'a-1']],
            ['line' => 4, 'data' => ['slug' => 'a']],
            ['line' => 5, 'data' => ['sku' => 'B-1']],
        ]);

        $this->assertSame([3, 4], array_keys($errors));
        $this->assertStringContainsString('line 2', $errors[3]);
    }

    public function test_export_round_trips_and_neutralizes_formulas(): void
    {
        $csv = ProductCsv::toCsv([
            ['name' => '=HYPERLINK("http://evil")', 'sku' => 'S-1', 'description' => "Two\nlines, with comma", 'price' => '10.5'],
        ]);

        $parsed = ProductCsv::parse($csv);
        $values = $parsed['rows'][0]['values'];

        $this->assertSame(ProductCsv::COLUMNS, $parsed['columns']);
        $this->assertSame('\'=HYPERLINK("http://evil")', $values['name']);
        $this->assertSame("Two\nlines, with comma", $values['description']);
        $this->assertSame('', $values['stock']);
    }

    public function test_specifications_survive_an_export_and_bad_lines_are_reported(): void
    {
        $groups = [
            ['title' => null, 'items' => [['label' => '-20 °C rating', 'value' => 'yes', 'unit' => null], ['label' => 'Height', 'value' => '173', 'unit' => 'cm']]],
            ['title' => 'Manufacturer specifications', 'items' => [['label' => 'Battery', 'value' => 'Dual packs, 1152 Wh', 'unit' => null]]],
        ];

        $parsed = ProductCsv::parse(ProductCsv::toCsv([['name' => 'Robot', 'specifications' => ProductSpecifications::toText($groups)]]));
        $checked = ProductCsv::validateRow($parsed['rows'][0]['values']);

        $this->assertStringStartsWith("'-20 °C rating | yes", $parsed['rows'][0]['values']['specifications']);
        $this->assertSame([], $checked['errors']);
        $this->assertSame($groups, $checked['data']['specifications']);

        $bad = ProductCsv::validateRow(['name' => 'Robot', 'specifications' => "Height 173 cm\nWeight |  | kg"]);
        $this->assertCount(2, $bad['errors']);
        $this->assertStringContainsString('line 1', $bad['errors'][0]);
        $this->assertStringContainsString('value is required', $bad['errors'][1]);
        $this->assertArrayNotHasKey('specifications', $bad['data']);

        $this->assertArrayNotHasKey('specifications', ProductCsv::validateRow(['name' => 'Robot', 'specifications' => '  '])['data']);
    }
}
