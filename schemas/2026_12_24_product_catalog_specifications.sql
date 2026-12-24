-- PostgreSQL
-- leo4#1582: specifications text on each product catalog (plan / variant).
--
-- Applied to the shared DB on 2026-12-24. SUPERSEDED: specifications became a label / value / unit table, see
-- 2026_12_24_product_catalog_specifications_json.sql, which turns this text column into json. A new installation
-- runs both, in this order.
-- Nullable, no default, no data change: existing plans simply have no specifications.
-- The perspective view gets the column at the END (CREATE OR REPLACE VIEW cannot insert or reorder columns).
-- Safe to re-run: ADD COLUMN IF NOT EXISTS + CREATE OR REPLACE VIEW.

BEGIN;

ALTER TABLE marketplace_product_catalogs
    ADD COLUMN IF NOT EXISTS specifications text;

COMMENT ON COLUMN marketplace_product_catalogs.specifications IS
    'Specifications of this catalog item as plain text (technical details, dimensions, what is in the box). Line breaks are kept. Shown on the product page and the seller''s website.';

CREATE OR REPLACE VIEW marketplace_product_catalogs_perspective AS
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
