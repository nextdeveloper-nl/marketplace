<?php

namespace NextDeveloper\Marketplace\Helpers;

/**
 * leo4#1479: the CSV format of the product import / export, kept free of the database so it can be tested alone.
 *
 * One row = one product with its main plan (price, SKU, stock). Only "name" is required. Column names are matched
 * case-insensitively, spaces and dashes count as underscores, and unknown columns are an error (so a typo in a
 * header is not silently ignored). Comma and semicolon separated files are both read (Excel in many locales saves
 * with semicolons). On update an empty cell leaves the stored value as it is.
 */
final class ProductCsv
{
    /**
     * The columns, in the order the template and the export use.
     *
     * @var list<string>
     */
    public const COLUMNS = [
        'id',
        'name',
        'sku',
        'slug',
        'description',
        'category',
        'price',
        'currency',
        'stock',
        'stock_status',
        'specifications',
        'status',
        'public',
        'image_urls',
    ];

    public const REQUIRED_COLUMNS = ['name'];

    public const STATUSES = ['draft', 'published'];

    /** Image URLs in one cell are separated with this character (or a new line). */
    public const IMAGE_SEPARATOR = '|';

    public const MAX_ROWS = 5000;

    public const MAX_IMAGES_PER_ROW = 20;

    /**
     * What each column means, for the template's documentation and the panel.
     *
     * @var array<string, string>
     */
    public const DESCRIPTIONS = [
        'id' => 'Product id from an export. Leave empty for new products. When set, the row updates that product.',
        'name' => 'Required. Product name.',
        'sku' => 'Stock keeping unit of the product\'s plan. Used to find an existing product in this market.',
        'slug' => 'URL name (a-z, 0-9 and dashes). Used to find an existing product when there is no SKU. Generated when empty.',
        'description' => 'Short description.',
        'category' => 'Category name or slug. It must be a category you can use.',
        'price' => 'Price of the plan, a number with a dot for decimals (e.g. 199.90). Needed to create the plan.',
        'currency' => 'Currency code, e.g. USD, EUR, TRY. Empty = the market\'s currency.',
        'stock' => 'Units in stock, a whole number. Empty = not counted (unlimited).',
        'stock_status' => 'in_stock, out_of_stock, in_transit, at_customs or on_order. Optional.',
        'specifications' => 'Specifications table of the plan: one "Label | Value | Unit" line per row (unit optional), and a "# Title" line before the rows of a named group. Optional.',
        'status' => 'draft or published. Empty = draft for new products.',
        'public' => 'yes or no. A public product needs at least one image. Empty = no for new products.',
        'image_urls' => 'Public http(s) image addresses separated with |. The first one is the cover.',
    ];

    /**
     * The downloadable template: the header and one example row.
     */
    public static function template(): string
    {
        return self::toCsv([[
            'id' => '',
            'name' => 'Example T-shirt',
            'sku' => 'TSHIRT-001',
            'slug' => '',
            'description' => 'Cotton t-shirt, unisex.',
            'category' => '',
            'price' => '199.90',
            'currency' => '',
            'stock' => '25',
            'stock_status' => 'in_stock',
            'specifications' => "Material | 100% cotton\nWeight | 180 | g\n# Care\nWashing | 30 | °C",
            'status' => 'draft',
            'public' => 'no',
            'image_urls' => 'https://example.com/images/tshirt-front.jpg|https://example.com/images/tshirt-back.jpg',
        ]]);
    }

    /**
     * Reads the file into rows keyed by column name. Rows that are entirely empty are dropped.
     *
     * @return array{columns: list<string>, rows: list<array{line: int, values: array<string, string>}>}
     *
     * @throws \InvalidArgumentException when the file itself cannot be used (no header, unknown or missing columns,
     *                                   too many rows)
     */
    public static function parse(string $contents): array
    {
        $contents = self::toUtf8(preg_replace('/^\xEF\xBB\xBF/', '', $contents) ?? $contents);

        if (trim($contents) === '') {
            throw new \InvalidArgumentException('The file is empty.');
        }

        $delimiter = self::detectDelimiter($contents);

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $contents);
        rewind($stream);

        $header = fgetcsv($stream, 0, $delimiter, '"', '');

        if ($header === false || $header === [null]) {
            fclose($stream);
            throw new \InvalidArgumentException('The file has no header row.');
        }

        $columns = array_map(fn ($name) => self::normalizeColumn((string) $name), $header);

        $unknown = array_values(array_filter($columns, fn ($c) => $c !== '' && ! in_array($c, self::COLUMNS, true)));
        if ($unknown) {
            fclose($stream);
            throw new \InvalidArgumentException('Unknown column(s): '.implode(', ', $unknown).'. Allowed: '.implode(', ', self::COLUMNS).'.');
        }

        $duplicates = array_keys(array_filter(array_count_values(array_filter($columns)), fn ($n) => $n > 1));
        if ($duplicates) {
            fclose($stream);
            throw new \InvalidArgumentException('Column(s) given more than once: '.implode(', ', $duplicates).'.');
        }

        $missing = array_values(array_diff(self::REQUIRED_COLUMNS, $columns));
        if ($missing) {
            fclose($stream);
            throw new \InvalidArgumentException('Missing required column(s): '.implode(', ', $missing).'.');
        }

        $rows = [];
        $line = 1;

        while (($cells = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            $line++;

            if ($cells === [null] || trim(implode('', array_map('strval', $cells))) === '') {
                continue;
            }

            $values = [];
            foreach ($columns as $index => $column) {
                if ($column === '') {
                    continue;
                }
                $values[$column] = trim((string) ($cells[$index] ?? ''));
            }

            $rows[] = ['line' => $line, 'values' => $values];

            if (count($rows) > self::MAX_ROWS) {
                fclose($stream);
                throw new \InvalidArgumentException('A file can have at most '.self::MAX_ROWS.' products. Split it into smaller files.');
            }
        }

        fclose($stream);

        if (! $rows) {
            throw new \InvalidArgumentException('The file has no product rows.');
        }

        return ['columns' => array_values(array_filter($columns)), 'rows' => $rows];
    }

    /**
     * Checks one row on its own (no database) and returns its normalized values. Keys of columns the file does not
     * have, or whose cell is empty, are left out of "data", so an update only touches what the row gives.
     *
     * @param  array<string, string>  $values
     * @return array{data: array{id?: string, name?: string, sku?: string, slug?: string, description?: string, category?: string, price?: float, currency?: string, stock?: int, stock_status?: string, specifications?: list<array{title: ?string, items: list<array{label: string, value: string, unit: ?string}>}>, status?: string, public?: bool, image_urls?: list<string>}, errors: list<string>}
     */
    public static function validateRow(array $values): array
    {
        $data = [];
        $errors = [];

        $text = fn (string $key) => trim((string) ($values[$key] ?? ''));

        if ($text('name') === '') {
            $errors[] = 'name: required.';
        } elseif (mb_strlen($text('name')) > 255) {
            $errors[] = 'name: at most 255 characters.';
        } else {
            $data['name'] = $text('name');
        }

        if ($text('id') !== '') {
            if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $text('id'))) {
                $errors[] = 'id: must be a product id from an export, or empty.';
            } else {
                $data['id'] = strtolower($text('id'));
            }
        }

        if ($text('sku') !== '') {
            if (mb_strlen($text('sku')) > 100) {
                $errors[] = 'sku: at most 100 characters.';
            } else {
                $data['sku'] = $text('sku');
            }
        }

        if ($text('slug') !== '') {
            $slug = strtolower($text('slug'));
            if (! preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) || strlen($slug) > 200) {
                $errors[] = 'slug: only a-z, 0-9 and single dashes, at most 200 characters.';
            } else {
                $data['slug'] = $slug;
            }
        }

        if ($text('description') !== '') {
            $data['description'] = $text('description');
        }

        if ($text('category') !== '') {
            $data['category'] = $text('category');
        }

        if ($text('price') !== '') {
            $price = self::parseNumber($text('price'));
            if ($price === null || $price < 0) {
                $errors[] = 'price: must be a number of 0 or more (e.g. 199.90).';
            } else {
                $data['price'] = $price;
            }
        }

        if ($text('currency') !== '') {
            $currency = strtoupper($text('currency'));
            if (! preg_match('/^[A-Z]{3}$/', $currency)) {
                $errors[] = 'currency: must be a 3-letter currency code such as USD.';
            } else {
                $data['currency'] = $currency;
            }
        }

        if ($text('stock') !== '') {
            if (! preg_match('/^\d+$/', $text('stock')) || (int) $text('stock') > 2147483647) {
                $errors[] = 'stock: must be a whole number of 0 or more.';
            } else {
                $data['stock'] = (int) $text('stock');
            }
        }

        if ($text('stock_status') !== '') {
            $status = strtolower($text('stock_status'));
            if (! in_array($status, StockLedger::STATUSES, true)) {
                $errors[] = 'stock_status: must be one of '.implode(', ', StockLedger::STATUSES).'.';
            } else {
                $data['stock_status'] = $status;
            }
        }

        if ($text('specifications') !== '') {
            // One "Label | Value | Unit" line per row, "# Title" before a named group (ProductSpecifications::toText).
            // A cell starting with "-", "=", "+" or "@" is prefixed with ' by the export (safeCell) so a spreadsheet
            // does not run it: drop that prefix again so an export re-imports unchanged.
            $specifications = $text('specifications');
            if (preg_match('/^\'[=+\-@]/', $specifications)) {
                $specifications = substr($specifications, 1);
            }
            $read = ProductSpecifications::fromText($specifications);
            $specErrors = array_merge($read['errors'], ProductSpecifications::errors($read['groups']));
            if ($specErrors) {
                array_push($errors, ...$specErrors);
            } elseif (($groups = ProductSpecifications::normalize($read['groups'])) !== null) {
                $data['specifications'] = $groups;
            }
        }

        if ($text('status') !== '') {
            $status = strtolower($text('status'));
            if (! in_array($status, self::STATUSES, true)) {
                $errors[] = 'status: must be draft or published.';
            } else {
                $data['status'] = $status;
            }
        }

        if ($text('public') !== '') {
            $public = self::parseBoolean($text('public'));
            if ($public === null) {
                $errors[] = 'public: must be yes or no.';
            } else {
                $data['public'] = $public;
            }
        }

        if ($text('image_urls') !== '') {
            $urls = array_values(array_unique(array_filter(array_map('trim', preg_split('/[|\r\n]+/', $text('image_urls')) ?: []))));

            if (count($urls) > self::MAX_IMAGES_PER_ROW) {
                $errors[] = 'image_urls: at most '.self::MAX_IMAGES_PER_ROW.' images per product.';
            }

            foreach ($urls as $url) {
                if (! self::isPublicHttpUrl($url)) {
                    $errors[] = 'image_urls: "'.mb_strimwidth($url, 0, 80, '…').'" is not a public http(s) address.';
                }
            }

            $data['image_urls'] = $urls;
        }

        return ['data' => $data, 'errors' => $errors];
    }

    /**
     * Line numbers of rows that repeat an id, SKU or slug given earlier in the same file, with the reason. A file that
     * lists one product twice would otherwise create it and then update it with the second row.
     *
     * @param  list<array{line: int, data: array<string, mixed>}>  $rows
     * @return array<int, string> line => error
     */
    public static function duplicateKeys(array $rows): array
    {
        $seen = ['id' => [], 'sku' => [], 'slug' => []];
        $errors = [];

        foreach ($rows as $row) {
            foreach (['id', 'sku', 'slug'] as $key) {
                $value = $row['data'][$key] ?? null;
                if ($value === null) {
                    continue;
                }

                $folded = mb_strtolower((string) $value);

                if (isset($seen[$key][$folded])) {
                    $errors[$row['line']] = $key.': "'.$value.'" is already used on line '.$seen[$key][$folded].' of this file.';

                    continue 2;
                }

                $seen[$key][$folded] = $row['line'];
            }
        }

        return $errors;
    }

    /**
     * Writes rows (keyed by column name) as CSV with the standard header. A text cell that a spreadsheet would run
     * as a formula (starting with =, +, -, @, tab or carriage return) is prefixed with a single quote.
     *
     * @param  iterable<array<string, scalar|null>>  $rows
     */
    public static function toCsv(iterable $rows): string
    {
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, self::COLUMNS, ',', '"', '');

        foreach ($rows as $row) {
            $cells = [];
            foreach (self::COLUMNS as $column) {
                $cells[] = self::safeCell($row[$column] ?? '');
            }
            fputcsv($stream, $cells, ',', '"', '');
        }

        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    /**
     * A number written with a dot or a comma for decimals; thousands separators are not accepted, since "1,234"
     * could mean either.
     */
    public static function parseNumber(string $value): ?float
    {
        $value = str_replace(' ', '', trim($value));

        if (! preg_match('/^\d+(?:[.,]\d+)?$/', $value)) {
            return null;
        }

        return (float) str_replace(',', '.', $value);
    }

    public static function parseBoolean(string $value): ?bool
    {
        return match (strtolower(trim($value))) {
            'yes', 'y', 'true', '1', 'evet', 'e' => true,
            'no', 'n', 'false', '0', 'hayir', 'hayır', 'h' => false,
            default => null,
        };
    }

    /**
     * An http(s) address on a public host. The platform does not fetch it, but marketplaces will.
     */
    public static function isPublicHttpUrl(string $url): bool
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (! filter_var($url, FILTER_VALIDATE_URL) || strlen($url) > 2048
            || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true) || $host === '') {
            return false;
        }

        if ($host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return false;
        }

        $ip = trim($host, '[]');

        return ! filter_var($ip, FILTER_VALIDATE_IP)
            || (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }

    public static function normalizeColumn(string $name): string
    {
        $name = strtolower(trim($name));

        return trim((string) preg_replace('/[\s\-]+/', '_', $name), '_');
    }

    private static function detectDelimiter(string $contents): string
    {
        $firstLine = strtok($contents, "\r\n") ?: '';

        return substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';
    }

    /**
     * Excel on Windows saves "CSV" in the local code page; a file that is not valid UTF-8 is read as Windows-1254
     * (Turkish), which is a superset of Latin-1 for the letters sellers use.
     */
    private static function toUtf8(string $contents): string
    {
        if (mb_check_encoding($contents, 'UTF-8')) {
            return $contents;
        }

        $converted = @iconv('Windows-1254', 'UTF-8//IGNORE', $contents);

        return $converted === false ? mb_convert_encoding($contents, 'UTF-8', 'ISO-8859-1') : $converted;
    }

    private static function safeCell(mixed $value): string
    {
        $value = (string) $value;

        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }
}
