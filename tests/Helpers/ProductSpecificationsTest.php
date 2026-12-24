<?php

namespace NextDeveloper\Marketplace\Tests\Helpers;

use NextDeveloper\Marketplace\Helpers\ProductSpecifications;
use PHPUnit\Framework\TestCase;

/**
 * leo4#1582: the specifications table of a plan.
 */
class ProductSpecificationsTest extends TestCase
{
    private function table(): array
    {
        return [
            ['title' => null, 'items' => [
                ['label' => 'Height', 'value' => '173', 'unit' => 'cm'],
                ['label' => 'Dimensions (H x W x L)', 'value' => '173 x 52 x 30', 'unit' => 'cm'],
                ['label' => 'Degrees of freedom', 'value' => '31', 'unit' => null],
                ['label' => 'Connectivity', 'value' => 'WiFi, 4G/5G, Bluetooth', 'unit' => null],
            ]],
            ['title' => 'Manufacturer specifications', 'items' => [
                ['label' => 'Maximum endurance', 'value' => '10', 'unit' => 'h'],
                ['label' => 'Battery', 'value' => 'Dual battery packs, 1152 Wh, hot-swappable', 'unit' => null],
            ]],
        ];
    }

    public function test_a_valid_table_has_no_errors_and_is_stored_as_is(): void
    {
        $this->assertSame([], ProductSpecifications::errors($this->table()));
        $this->assertSame($this->table(), ProductSpecifications::normalize($this->table()));
    }

    public function test_nothing_is_null(): void
    {
        foreach ([null, '', [], [['title' => 'Empty', 'items' => []]], [['title' => null, 'items' => [['label' => ' ', 'value' => '', 'unit' => null]]]]] as $input) {
            $this->assertSame([], ProductSpecifications::errors($input));
            $this->assertNull(ProductSpecifications::normalize($input));
        }
    }

    public function test_normalize_trims_drops_empty_rows_and_turns_numbers_into_text(): void
    {
        $normalized = ProductSpecifications::normalize([
            ['title' => '  ', 'items' => [
                ['label' => ' Weight ', 'value' => 55, 'unit' => ' kg '],
                ['label' => '', 'value' => '', 'unit' => ''],
                ['label' => 'Speed', 'value' => 1.5, 'unit' => ''],
            ]],
            ['title' => 'Empty group', 'items' => []],
        ]);

        $this->assertSame([['title' => null, 'items' => [
            ['label' => 'Weight', 'value' => '55', 'unit' => 'kg'],
            ['label' => 'Speed', 'value' => '1.5', 'unit' => null],
        ]]], $normalized);
    }

    public function test_json_text_from_the_database_is_read(): void
    {
        $this->assertSame($this->table(), ProductSpecifications::normalize(json_encode($this->table())));
    }

    public function test_label_and_value_are_required(): void
    {
        $errors = ProductSpecifications::errors([['title' => null, 'items' => [
            ['label' => 'Height', 'value' => '', 'unit' => 'cm'],
            ['label' => '', 'value' => '55', 'unit' => null],
        ]]]);

        $this->assertSame([
            'specifications group 1, row 1: the value is required.',
            'specifications group 1, row 2: the label is required.',
        ], $errors);
    }

    public function test_limits_and_forbidden_characters_are_reported(): void
    {
        $row = fn (array $extra = []) => ['label' => 'L', 'value' => 'V', 'unit' => null] + $extra;

        $this->assertNotEmpty(ProductSpecifications::errors([['title' => null, 'items' => [['label' => str_repeat('a', ProductSpecifications::MAX_LABEL_LENGTH + 1), 'value' => 'V']]]]));
        $this->assertNotEmpty(ProductSpecifications::errors([['title' => null, 'items' => [['label' => 'L', 'value' => str_repeat('a', ProductSpecifications::MAX_VALUE_LENGTH + 1)]]]]));
        $this->assertNotEmpty(ProductSpecifications::errors([['title' => null, 'items' => [['label' => 'L', 'value' => 'V', 'unit' => str_repeat('a', ProductSpecifications::MAX_UNIT_LENGTH + 1)]]]]));
        $this->assertNotEmpty(ProductSpecifications::errors([['title' => str_repeat('a', ProductSpecifications::MAX_TITLE_LENGTH + 1), 'items' => [$row()]]]));
        $this->assertNotEmpty(ProductSpecifications::errors([['title' => null, 'items' => [['label' => 'A | B', 'value' => 'V']]]]));
        $this->assertNotEmpty(ProductSpecifications::errors([['title' => "Two\nlines", 'items' => [$row()]]]));

        $groups = array_fill(0, ProductSpecifications::MAX_GROUPS + 1, ['title' => 'G', 'items' => [$row()]]);
        $this->assertSame(['specifications: at most '.ProductSpecifications::MAX_GROUPS.' groups.'], ProductSpecifications::errors($groups));

        $rows = [['title' => null, 'items' => array_fill(0, ProductSpecifications::MAX_ITEMS + 1, $row())]];
        $this->assertSame(['specifications: at most '.ProductSpecifications::MAX_ITEMS.' rows in all.'], ProductSpecifications::errors($rows));
    }

    public function test_wrong_shapes_are_errors(): void
    {
        $this->assertNotEmpty(ProductSpecifications::errors('Height: 173 cm'));
        $this->assertNotEmpty(ProductSpecifications::errors(['main' => []]));
        $this->assertNotEmpty(ProductSpecifications::errors([['title' => null, 'items' => 'Height']]));
        $this->assertNotEmpty(ProductSpecifications::errors([['title' => null, 'items' => [['label' => ['x'], 'value' => 'V']]]]));
        $this->assertNotEmpty(ProductSpecifications::errors([['title' => 5, 'items' => []]]));
    }

    public function test_text_form_round_trips(): void
    {
        $text = ProductSpecifications::toText($this->table());

        $this->assertSame(
            "Height | 173 | cm\nDimensions (H x W x L) | 173 x 52 x 30 | cm\nDegrees of freedom | 31\nConnectivity | WiFi, 4G/5G, Bluetooth\n"
            ."# Manufacturer specifications\nMaximum endurance | 10 | h\nBattery | Dual battery packs, 1152 Wh, hot-swappable",
            $text
        );

        $read = ProductSpecifications::fromText(str_replace("\n", "\r\n", $text));
        $this->assertSame([], $read['errors']);
        $this->assertSame($this->table(), ProductSpecifications::normalize($read['groups']));
    }

    public function test_text_form_reports_lines_it_cannot_read(): void
    {
        $read = ProductSpecifications::fromText("# Only a title\nHeight 173\nA | B | C | D\nWeight | 55 | kg");

        $this->assertCount(2, $read['errors']);
        $this->assertStringContainsString('line 2', $read['errors'][0]);
        $this->assertStringContainsString('line 3', $read['errors'][1]);
        $this->assertSame([['title' => 'Only a title', 'items' => [['label' => 'Weight', 'value' => '55', 'unit' => 'kg']]]], $read['groups']);
    }
}
