-- PostgreSQL
-- leo4#1480: connect a market to the seller's website.
--
-- NOT APPLIED. Run by hand, once, on the shared DB BEFORE deploying the package version that ships this file
-- (MarketWebsiteService reads and writes these columns; the rest of the package does not touch them).
-- No view changes: the market perspective and transformer do not return these columns, the panel reads them
-- from GET /marketplace/markets/{id}/website.
-- Safe to re-run: ADD COLUMN / CREATE INDEX IF NOT EXISTS.

BEGIN;

ALTER TABLE marketplace_markets
    ADD COLUMN IF NOT EXISTS website_url text,
    ADD COLUMN IF NOT EXISTS website_key varchar(64),
    ADD COLUMN IF NOT EXISTS website_product_url text,
    ADD COLUMN IF NOT EXISTS website_allowed_origins json,
    ADD COLUMN IF NOT EXISTS website_connected_at timestamp with time zone;

COMMENT ON COLUMN marketplace_markets.website_url IS
    'The seller website this market is connected to (https://shop.example.com). Null when not connected.';
COMMENT ON COLUMN marketplace_markets.website_key IS
    'Public key of the website connection (mw_ + 40 chars). The only way the public website endpoints find a market; rotating it cuts off the old one at once.';
COMMENT ON COLUMN marketplace_markets.website_product_url IS
    'Optional address of a product page on the website, with {slug} (the product slug, or its id when it has none) or {id} where the product goes (https://shop.example.com/products/{slug}). Used as the link in the XML feed.';
COMMENT ON COLUMN marketplace_markets.website_allowed_origins IS
    'Extra browser origins (https://staging.example.com) allowed to call the website endpoints besides the website itself.';
COMMENT ON COLUMN marketplace_markets.website_connected_at IS
    'When the market was connected to the website (first connect; kept on edits and key rotation).';

CREATE UNIQUE INDEX IF NOT EXISTS uq_marketplace_markets_website_key
    ON marketplace_markets (website_key) WHERE website_key IS NOT NULL;

COMMIT;
