# Products CSV import / export (leo4#1479)

Sellers add or update many products of one market at once from a CSV file. The format is defined in
`src/Helpers/ProductCsv.php`; the work is done by `src/Services/ProductCsvImportService.php`.
Only the account that owns the market can import into it or export it.

## Endpoints

| Method | Path | What it does |
|---|---|---|
| GET | `/marketplace/products/csv/template` | Template CSV: the header and one example row. |
| GET | `/marketplace/products/csv/columns` | The columns, which are required, and what each one means (JSON). |
| GET | `/marketplace/products/csv/export?marketplace_market_id=` | The market's products in the import format. |
| POST | `/marketplace/products/csv/import` | Multipart: `file`, `marketplace_market_id`, `dry_run` (bool), `on_existing` (`update` or `skip`). |
| GET | `/marketplace/products/csv/imports/{import_id}` | State of a queued import. |

`import` answers `200 {data: result}` when it ran inline (every dry run, and files of up to
`marketplace.csv_import.sync_max_rows` rows, default 100), or `202 {data: {import_id, state: "queued", total}}` when the
file went to the `marketplace-sync` queue. The queued state (`queued`, `running`, `done` or `failed`, with `processed`
and `result`) is kept in the cache for a day.

Result:

```json
{
  "dry_run": false, "on_existing": "update",
  "total": 2, "created": 1, "updated": 0, "skipped": 0, "failed": 1,
  "rows": [
    {"line": 2, "name": "Hat", "sku": "HAT-1", "status": "create", "product_id": "…uuid…", "errors": []},
    {"line": 3, "name": "Mug", "sku": null, "status": "error", "product_id": null, "errors": ["price: must be a number of 0 or more (e.g. 199.90)."]}
  ]
}
```

`status` is one of `create`, `update`, `skip`, `error`; in a dry run it says what would happen.

## Columns

Only `name` is required. Column names are matched case-insensitively; spaces and dashes count as underscores.
Unknown or repeated columns reject the file. Comma or semicolon separated, UTF-8 (a Windows-1254 file saved by Excel is
converted). At most 5000 rows and 5 MB per file.

| Column | Meaning |
|---|---|
| `id` | Product id from an export. Leave empty for new products. When set, the row updates that product. |
| `name` | Required. Product name. |
| `sku` | SKU of the product's plan. Used to find an existing product in this market. |
| `slug` | URL name (a-z, 0-9, dashes). Used to find an existing product when there is no id or SKU. Generated when empty. |
| `description` | Short description. |
| `category` | Category name or slug, among the categories the seller can use. |
| `price` | Price of the plan (`199.90` or `199,90`). Needed to create the plan. |
| `currency` | Currency code (USD, EUR, TRY…). Empty = the market's currency. |
| `stock` | Units in stock, whole number. Empty = not counted (unlimited). Set with one `adjustment` stock movement. |
| `stock_status` | `in_stock`, `out_of_stock`, `in_transit`, `at_customs` or `on_order`. |
| `specifications` | Spec table of the plan, in one (quoted) cell: one `Label \| Value \| Unit` line per row (unit optional), and a `# Title` line before the rows of a named group; rows before the first `#` line are the main group. A line that is not 2 or 3 `\|`-separated parts is an error. An empty cell keeps the stored table, so it cannot be cleared from the CSV. |
| `status` | `draft` or `published`. Empty = draft for new products. |
| `public` | `yes` or `no`. A public product needs at least one image (in `image_urls` or already on the product). |
| `image_urls` | Public http(s) image addresses separated with `|`. The first one is the cover. Registered, not downloaded. |

## Rules

- Every row is checked before anything is written. A row with an error is reported with its line number and reasons
  and is not written; the other rows still are. Each row is written in its own transaction, so a failing row leaves
  nothing half-made.
- An existing product of the market is found by `id`, else by the plan `sku` (case-insensitive), else by `slug`.
  A SKU used by several products of the market, or an id, SKU and slug pointing at different products, is an error.
  The same id, SKU or slug twice in one file is an error on the later line.
- `on_existing=update` (default) changes the matched product with the cells the row fills: an empty cell keeps the
  stored value. `on_existing=skip` leaves matched products alone.
- One row = one product and its first plan. Related products, add-ons and further plans are edited by hand.
- Export leaves deleted products out, writes archived ones as `draft`, and prefixes text that a spreadsheet would run
  as a formula (`=`, `+`, `-`, `@`) with `'`.
