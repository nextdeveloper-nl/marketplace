-- PostgreSQL
-- Marketplace panel redesign: product archive.
--
-- NOT APPLIED. Run by hand, once, on the shared DB BEFORE deploying the package version that ships this file
-- (the product model lists archived_at as fillable and the market stats query reads it).
-- Afterwards re-run schemas/marketplace_products_perspective.sql so the product list returns archived_at
-- (it adds archived_at as the view's last column).
-- Safe to re-run: ADD COLUMN IF NOT EXISTS.

BEGIN;

ALTER TABLE marketplace_products
    ADD COLUMN IF NOT EXISTS archived_at timestamp with time zone;

COMMENT ON COLUMN marketplace_products.archived_at IS
    'Set when the product is archived: hidden from every listing (is_active is cleared too), kept with its plans, orders and store links.';

CREATE INDEX IF NOT EXISTS idx_marketplace_products_archived_at
    ON marketplace_products (marketplace_market_id) WHERE archived_at IS NOT NULL AND deleted_at IS NULL;

COMMIT;
