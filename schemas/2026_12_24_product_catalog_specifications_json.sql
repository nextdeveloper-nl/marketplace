-- PostgreSQL
-- leo4#1582: specifications of a product catalog become a table of label / value / unit rows, in optional groups.
--
-- NOT applied anywhere yet: run by hand before deploying the package version that writes the structured form.
-- Follows 2026_12_24_product_catalog_specifications.sql, which added specifications as text. That column was empty
-- when this was written, so the conversion keeps no data (USING NULL). The script refuses to run, and changes
-- nothing, if any plan has text specifications by then.
--
-- Stored shape (checked by the package, ProductSpecifications), NULL when a plan has none:
--   [{"title": null, "items": [{"label": "Height", "value": "173", "unit": "cm"}]},
--    {"title": "Manufacturer specifications", "items": [{"label": "Battery", "value": "1152 Wh", "unit": null}]}]
--
-- The perspective view selects the column, and Postgres cannot change the type of a column a view uses, nor
-- CREATE OR REPLACE a view with a column of another type: the view is dropped and created again, same columns.
-- Safe to re-run: a column that is already json is left alone; a missing column is added as json.

BEGIN;

DROP VIEW IF EXISTS marketplace_product_catalogs_perspective;

DO $$
DECLARE
    current_type text;
BEGIN
    SELECT data_type INTO current_type
      FROM information_schema.columns
     WHERE table_schema = current_schema()
       AND table_name = 'marketplace_product_catalogs'
       AND column_name = 'specifications';

    IF current_type IS NULL THEN
        ALTER TABLE marketplace_product_catalogs ADD COLUMN specifications json;
    ELSIF current_type <> 'json' THEN
        IF EXISTS (SELECT 1 FROM marketplace_product_catalogs WHERE specifications IS NOT NULL) THEN
            RAISE EXCEPTION 'marketplace_product_catalogs.specifications holds text on some plans: convert or clear it first';
        END IF;

        ALTER TABLE marketplace_product_catalogs ALTER COLUMN specifications TYPE json USING NULL;
    END IF;
END
$$;

COMMENT ON COLUMN marketplace_product_catalogs.specifications IS
    'Specifications table of this catalog item: a list of groups {title, items: [{label, value, unit}]}; title NULL for the main group, unit optional. NULL when there are none. Shown on the product page and the seller''s website.';

CREATE VIEW marketplace_product_catalogs_perspective AS
SELECT id,
    uuid,
    name,
    price,
    args,
    tags,
    quantity_in_inventory,
    trial_date,
    sku,
    is_public,
    features,
    marketplace_product_id,
    ( SELECT n_mp.name
           FROM marketplace_products n_mp
          WHERE n_mp.id = c.marketplace_product_id) AS product,
    iam_account_id,
    iam_user_id,
    created_at,
    updated_at,
    deleted_at,
    stock_status,
    expected_arrival_at,
    offering_type,
    billing_period,
    min_rental_duration,
    max_rental_duration,
    specifications
   FROM marketplace_product_catalogs c;

COMMIT;
