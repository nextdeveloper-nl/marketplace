<?php

namespace NextDeveloper\Marketplace\Helpers;

/**
 * leo4#1582: the specifications table of a product catalog (plan / variant), kept free of the database so it can be
 * tested alone.
 *
 * Stored in marketplace_product_catalogs.specifications (json) as a list of groups:
 *
 *     [
 *         {"title": null, "items": [{"label": "Height", "value": "173", "unit": "cm"}, ...]},
 *         {"title": "Manufacturer specifications", "items": [{"label": "Battery", "value": "1152 Wh", "unit": null}]}
 *     ]
 *
 * A group without a title is the main group. Label and value are required, the unit is optional. No text may hold a
 * line break or "|", which keeps the one-cell CSV form (toText / fromText) lossless.
 */
final class ProductSpecifications
{
    public const MAX_GROUPS = 10;

    /** Rows of all groups together. */
    public const MAX_ITEMS = 100;

    public const MAX_TITLE_LENGTH = 100;

    public const MAX_LABEL_LENGTH = 100;

    public const MAX_VALUE_LENGTH = 255;

    public const MAX_UNIT_LENGTH = 20;

    /** CSV: a line starting with this (and without "|") starts a named group. */
    public const CSV_GROUP_PREFIX = '#';

    public const CSV_SEPARATOR = '|';

    /**
     * Why the input is not a valid specifications table; empty when it is (null counts as "no specifications").
     * Rows whose label, value and unit are all empty are ignored, as normalize() drops them.
     *
     * @return list<string>
     */
    public static function errors(mixed $input): array
    {
        if ($input === null || $input === '' || $input === []) {
            return [];
        }

        if (! is_array($input) || ! array_is_list($input)) {
            return ['specifications: must be a list of groups.'];
        }

        if (count($input) > self::MAX_GROUPS) {
            return ['specifications: at most '.self::MAX_GROUPS.' groups.'];
        }

        $errors = [];
        $itemCount = 0;

        foreach ($input as $g => $group) {
            $where = 'specifications group '.($g + 1);

            if (! is_array($group) || array_is_list($group) && $group !== []) {
                $errors[] = $where.': must be an object with a title and items.';

                continue;
            }

            $title = $group['title'] ?? null;
            if ($title !== null && ! is_string($title)) {
                $errors[] = $where.': the title must be text.';
            } elseif (is_string($title)) {
                $errors = array_merge($errors, self::textErrors($where.' title', trim($title), self::MAX_TITLE_LENGTH));
            }

            $items = $group['items'] ?? [];
            if (! is_array($items) || ! array_is_list($items)) {
                $errors[] = $where.': items must be a list.';

                continue;
            }

            foreach ($items as $i => $item) {
                $row = $where.', row '.($i + 1);

                if (! is_array($item)) {
                    $errors[] = $row.': must be an object with label, value and unit.';

                    continue;
                }

                $label = self::scalarText($item['label'] ?? null);
                $value = self::scalarText($item['value'] ?? null);
                $unit = self::scalarText($item['unit'] ?? null);

                if ($label === false || $value === false || $unit === false) {
                    $errors[] = $row.': label, value and unit must be text.';

                    continue;
                }

                if ($label === '' && $value === '' && $unit === '') {
                    continue;
                }

                $itemCount++;

                if ($label === '') {
                    $errors[] = $row.': the label is required.';
                }
                if ($value === '') {
                    $errors[] = $row.': the value is required.';
                }

                $errors = array_merge(
                    $errors,
                    self::textErrors($row.' label', $label, self::MAX_LABEL_LENGTH),
                    self::textErrors($row.' value', $value, self::MAX_VALUE_LENGTH),
                    self::textErrors($row.' unit', $unit, self::MAX_UNIT_LENGTH),
                );
            }
        }

        if ($itemCount > self::MAX_ITEMS) {
            $errors[] = 'specifications: at most '.self::MAX_ITEMS.' rows in all.';
        }

        return $errors;
    }

    /**
     * The stored form of valid input: texts trimmed, empty rows and groups without rows dropped, an empty title
     * becomes null, numbers become text. Null when nothing is left, so "no specifications" is always NULL.
     * Call errors() first: invalid parts are dropped here, not reported.
     *
     * @return list<array{title: ?string, items: list<array{label: string, value: string, unit: ?string}>}>|null
     */
    public static function normalize(mixed $input): ?array
    {
        if (is_string($input) && $input !== '') {
            $input = json_decode($input, true);
        }

        if (! is_array($input) || ! array_is_list($input)) {
            return null;
        }

        $groups = [];

        foreach ($input as $group) {
            if (! is_array($group) || ! is_array($group['items'] ?? null)) {
                continue;
            }

            $items = [];

            foreach ($group['items'] as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $label = self::scalarText($item['label'] ?? null);
                $value = self::scalarText($item['value'] ?? null);
                $unit = self::scalarText($item['unit'] ?? null);

                if (! is_string($label) || ! is_string($value) || ! is_string($unit) || $label === '' || $value === '') {
                    continue;
                }

                $items[] = ['label' => $label, 'value' => $value, 'unit' => $unit === '' ? null : $unit];
            }

            if ($items === []) {
                continue;
            }

            $title = is_string($group['title'] ?? null) ? trim($group['title']) : '';

            $groups[] = ['title' => $title === '' ? null : $title, 'items' => $items];
        }

        return $groups === [] ? null : $groups;
    }

    /**
     * One-cell text form for the products CSV: one "Label | Value | Unit" line per row (the unit part is optional),
     * and a "# Title" line before the rows of a named group. Rows before the first "#" line are the main group.
     */
    public static function toText(mixed $specifications): string
    {
        $lines = [];

        foreach (self::normalize($specifications) ?? [] as $group) {
            if ($group['title'] !== null) {
                $lines[] = self::CSV_GROUP_PREFIX.' '.$group['title'];
            }

            foreach ($group['items'] as $item) {
                $parts = [$item['label'], $item['value']];
                if ($item['unit'] !== null) {
                    $parts[] = $item['unit'];
                }
                $lines[] = implode(' '.self::CSV_SEPARATOR.' ', $parts);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Reads toText()'s form back. Returns the groups (not yet normalized, so errors() can report on them) and the
     * lines it could not read.
     *
     * @return array{groups: list<array{title: ?string, items: list<array{label: string, value: string, unit: ?string}>}>, errors: list<string>}
     */
    public static function fromText(string $text): array
    {
        $groups = [];
        $errors = [];
        $current = null;

        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $n => $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            if (str_starts_with($line, self::CSV_GROUP_PREFIX) && ! str_contains($line, self::CSV_SEPARATOR)) {
                $groups[] = ['title' => trim(substr($line, strlen(self::CSV_GROUP_PREFIX))), 'items' => []];
                $current = array_key_last($groups);

                continue;
            }

            $parts = array_map('trim', explode(self::CSV_SEPARATOR, $line));

            if (count($parts) < 2 || count($parts) > 3) {
                $errors[] = 'specifications line '.($n + 1).': write "Label | Value" or "Label | Value | Unit".';

                continue;
            }

            if ($current === null) {
                array_unshift($groups, ['title' => null, 'items' => []]);
                $current = 0;
            }

            $groups[$current]['items'][] = ['label' => $parts[0], 'value' => $parts[1], 'unit' => $parts[2] ?? null];
        }

        return ['groups' => $groups, 'errors' => $errors];
    }

    /**
     * A scalar as trimmed text ('' for null), or false when it is not a scalar.
     */
    private static function scalarText(mixed $value): string|false
    {
        if ($value === null) {
            return '';
        }

        if (is_string($value) || is_int($value) || is_float($value)) {
            return trim((string) $value);
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function textErrors(string $where, string $text, int $max): array
    {
        $errors = [];

        if (mb_strlen($text) > $max) {
            $errors[] = $where.': at most '.$max.' characters.';
        }

        if (preg_match('/[\r\n|]/', $text)) {
            $errors[] = $where.': no line breaks or "|".';
        }

        return $errors;
    }
}
