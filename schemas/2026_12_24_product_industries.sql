-- PostgreSQL
-- leo4#1586: industries of a product (ids of the shared crm_industries list).
--
-- NOT APPLIED. Run by hand, once, on the shared DB BEFORE deploying the package version that ships this file
-- (the product model lists industries as fillable, and the product payload and the website feed read it).
-- Safe to re-run: ADD COLUMN / CREATE INDEX IF NOT EXISTS. Nothing to backfill: existing products start with none (NULL).
--
-- No foreign key is possible on an array: the API refuses unknown or deleted industries on save, and skips industries
-- deleted later when it reads a product.

BEGIN;

ALTER TABLE marketplace_products
    ADD COLUMN IF NOT EXISTS industries bigint[];

COMMENT ON COLUMN marketplace_products.industries IS
    'crm_industries ids (no FK: checked on save, deleted industries are skipped on read). NULL = none.';

-- The industry filter uses the array overlap operator (industries && ARRAY[...]).
CREATE INDEX IF NOT EXISTS idx_marketplace_products_industries
    ON marketplace_products USING gin (industries) WHERE deleted_at IS NULL;

COMMIT;
