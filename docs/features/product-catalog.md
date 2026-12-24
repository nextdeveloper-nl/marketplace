# Product Catalog

The catalog model separates **what a product is** from **what you can buy** — a `Product` holds the marketing/content side, a `ProductCatalog` holds the priced, sellable variant. Mapping tables reconcile both against whatever ID an external storefront (Shopify, Ideasoft) uses for the same item.

## Key Capabilities

- Define a Product once (name, content, sales pitch, EULA, refund policy) and offer it as one or more priced ProductCatalog variants (price, SKU, stock)
- Group products into families: a main product with its accessories, spare parts and bundled items (many-to-many)
- Say what each plan sells (sale, short or long term rental, service) and how often it is billed
- Reconcile internal Products/ProductCatalogs with external marketplace product/variant IDs so sync jobs know what maps to what
- (Planned) let other platform modules auto-generate a marketplace listing for their own resources via the `Productable`/`Catalogable` traits

## Products

A `Products` row is the abstract, sellable item definition: `name`, `content`, `highlights`, `subscription_type`, `product_type`, `sales_pitch`, `eula`, `refund_policy`, `is_service`, `is_approved`, and the owning `marketplace_market_id`/`marketplace_provider_id`. `product_type` also says the kind of product in a family: `product` (main product), `accessory`, `spare_part` or `service`. (The model still lists `parent_marketplace_product_id` / `is_additional_product`, but those columns do not exist in the database; families use `ProductRelations` below.) `ProductsPerspective` gives a denormalized, read-oriented view for listing.

**Industries (leo4#1586).** `industries` is a `bigint[]` of ids from the shared `crm_industries` list. The API never shows the ids: create/update take a list of industry uuids (`"industries": ["<uuid>", ...]`; `[]` or `null` clears it), and the product payload returns `industries: [{id: <uuid>, name}]`, sorted by name. An unknown or deleted industry is refused with 422, since the array has no foreign key; an industry deleted later is left out when the product is read. Filter with `?industries=<uuid>,<uuid>` on `/marketplace/products` and `/marketplace/products-perspective`: products in any of them. The public website payload (`/public/marketplace/website/{key}/products`) has `industries` as a list of names. The marketplace roles can read `/crm/industries` (for the picker) without a CRM role. DDL: `schemas/2026_12_24_product_industries.sql`.

## Product Catalogs

A `ProductCatalogs` row is the actual purchasable variant of a Product: `price`, `sku`, `quantity_in_inventory`, `trial_date`, `features`, `common_currency_id`, belonging to a Product. Subscriptions and Order Items reference the catalog row, not the Product directly — the catalog is "the SKU," the Product is "the listing." `ProductCatalogsPerspective` mirrors this for reporting/listing.

Each catalog row has its own `specifications` (leo4#1582): a spec table stored as json, a list of groups `{title, items: [{label, value, unit}]}`. The group with `title: null` is the main, untitled group; label and value are required, unit is optional. Limits (`Helpers/ProductSpecifications`): 10 groups, 100 rows in all, label 100, value 255, unit 20, title 100 characters, and no line breaks or `|` in any text. The service stores it trimmed, without empty rows or groups, and NULL when nothing is left. Two plans of the same product can have different tables. It is returned by the catalog transformers, in each plan of the public website payload (`plans[].specifications`, same list, `null` when empty) and as the `specifications` column of the products CSV (one `Label | Value | Unit` line per row, `# Title` before a named group). DDL: `schemas/2026_12_24_product_catalog_specifications.sql` then `schemas/2026_12_24_product_catalog_specifications_json.sql`.

## Stock Status and Movements

A catalog row also carries `stock_status` (`in_stock`, `out_of_stock`, `in_transit`, `at_customs`, `on_order`, or empty when not tracked) and `expected_arrival_at`. `quantity_in_inventory` is the running total; `-1` means unlimited.

`StockMovements` (`marketplace_stock_movements`) is the stock history of a catalog row: `incoming`, `sale`, `rental_out`, `rental_return`, `adjustment`, with a signed `quantity`, the resulting `quantity_after`, `moved_at`, notes and an optional `crm_opportunity_id` / `crm_quote_id`. `POST /marketplace/stock-movements` updates the row's `quantity_in_inventory` in the same transaction (never below 0; an unlimited row starts counting from 0) and moves an explicit status along (`StockLedger::statusAfter`). The ledger is append-only: a mistake is corrected with an `adjustment`. `GET /marketplace/stock-movements/summary` returns units per catalog row and movement type, optionally per `interval` (`day`, `week`, `month`). Direct edits of `quantity_in_inventory` (the panel field, Shopify / Ideasoft sync) do not write a movement.

## Product Families

`ProductRelations` (`marketplace_product_relations`) links a main product (`marketplace_product_id`, e.g. a robot) to an item of its family (`related_marketplace_product_id`) with a `relation_type`: `accessory`, `spare_part` or `bundle`. It is many-to-many: the same battery can be an accessory of several robots. Only the account that owns the main product can change its family; the item only has to be visible to that account. One live link per (main product, item, type). `GET /marketplace/product-relations?marketplace_product_id=<uuid>` lists a product's family; `?related_marketplace_product_id=<uuid>` lists the families an item belongs to. Each row carries both products' names and kinds.

## Offering Types and Billing Periods

A catalog row says what it sells in `offering_type` (`sale`, `short_term_rental`, `long_term_rental` = Robot-as-a-Service, `service`) and how often its price is charged in `billing_period` (`one_time`, `day`, `week`, `month`, `year`). Rentals can set `min_rental_duration` / `max_rental_duration`, counted in billing periods. An offering type saved without a period gets a default (sale = one_time, short term rental = day, long term rental = month, service = day). A sale is always one_time and a rental never is (`ProductOfferings::planErrors`, checked on save). These are recorded only: quotes and invoices do not multiply by the period yet.

## Policies: market defaults and product overrides

After-sales introduction, support content, refund policy and EULA are written once per market and used by every product in it (leo4#1567). Each is a text and/or one PDF. A product that has its own text **or** its own PDF for a policy uses its own version of that policy, whole; otherwise the market's applies, whole.

- **Which version applies is decided in one place**: `ProductPoliciesService::effective()` (rule: `MarketPolicies::resolve()`). Every buyer surface must read from it. The four text columns on `marketplace_products` hold only the product's own version, and so do the product transformers.
- Products that already had these texts keep them: they count as the product's own version until they are cleared.
- `GET /marketplace/products/{id}/policies` returns the four policies with `source` (`product`, `market` or null), `text` and `document`; the product's owner also gets `override` and `market_default`. `GET .../policies/{policy}/document` streams the PDF to anyone who can see the product. `DELETE .../policies/{policy}` drops the product's own text and PDF.
- An override is written as before: the text with the product, the PDF with `POST /marketplace/products/{id}/documents` and the policy as `type`.
- `GET|PUT /marketplace/markets/{id}/policies` and `POST|GET|DELETE /marketplace/markets/{id}/policies/{policy}/document` manage the market's. Only the account that owns the market can change them.
- Policy names: `after_sales`, `support`, `refund_policy`, `eula`.
- Market texts need `schemas/2026_12_21_market_policies.sql`; until it is run they are refused (503) and only PDFs can be attached.

## Mapping External Products

`ProductMappings` and `ProductCatalogMappings` link an internal Product/ProductCatalog to its `external_product_id`/`external_catalog_id` on a specific Provider. This is the reconciliation table sync jobs read and write: when a Shopify webhook arrives for a product, the mapping table is how the module finds (or creates) the matching internal record, and vice versa when pushing a local price change out to Shopify. `MappingExternalProduct` (a helper, not a model) provides the lookup functions (`mapProductCatalog`, `mapMainProduct`, `mapOrderStatus`) used across the sync pipeline, logging a warning whenever an external ID can't be resolved to an internal record instead of failing the whole sync run.

## Extending the Catalog from Other Modules

`Productable` and `Catalogable` (traits) and `Common\Products`/`Common\ProductCatalog` (abstract base classes) are the intended extension point for other platform modules to auto-generate a marketplace listing when their own resource is created — for example, a Hotels module turning a "hotel room" into a catalog entry automatically. **As of this writing these are scaffolding only** — the `create()`/`addCatalog()` method bodies are empty stubs, not implemented behavior. Treat this as a documented but not-yet-active extension mechanism.

## API Examples

**Create a Product**

```
POST /marketplace/products
```
```json
{
  "name": "Pro Plan Add-on",
  "marketplace_market_id": "b1c2...-uuid",
  "product_type": "digital",
  "is_service": true
}
```

**Add a priced catalog variant**

```
POST /marketplace/product-catalogs
```
```json
{
  "marketplace_product_id": "c3d4...-uuid",
  "price": 19.99,
  "sku": "PRO-ADDON-M",
  "common_currency_id": "usd-currency-uuid"
}
```

**Map a catalog variant to its Shopify variant ID**

```
POST /marketplace/product-catalog-mappings
```
```json
{
  "marketplace_provider_id": "a1b2...-uuid",
  "marketplace_product_catalog_id": "c3d4...-uuid",
  "external_catalog_id": "gid://shopify/ProductVariant/123456789"
}
```

## Related Features

- [Sales & Marketing Integration](sales-and-marketing-integration.md) — this is why the catalog matters: CRM Quote Items already reference a `marketplace_product_id`/`marketplace_product_catalog_id` directly
- [Shopify Integration](shopify-integration.md) — how product/catalog sync and push actually happen for Shopify
- [Orders & Fulfillment](orders-and-fulfillment.md) — Order Items reference a ProductCatalog
- [Subscriptions](subscriptions.md) — a subscription is tied to a ProductCatalog
