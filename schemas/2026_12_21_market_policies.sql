-- PostgreSQL
-- leo4#1567: policies written once per market and inherited by its products.
--
-- Applied to the shared production DB (leo_v4) on 2026-12-21; run by hand on any other installation. The package works without it: policy PDFs can be attached to a
-- market and are inherited, only policy TEXTS on a market are refused (503) until these columns exist.
-- No data change: the texts already on products stay where they are and count as that product's own version.
-- No view changes: the market views do not return these columns.
-- Safe to re-run: ADD COLUMN IF NOT EXISTS.

BEGIN;

ALTER TABLE marketplace_markets
    ADD COLUMN IF NOT EXISTS after_sales_introduction text,
    ADD COLUMN IF NOT EXISTS support_content text,
    ADD COLUMN IF NOT EXISTS refund_policy text,
    ADD COLUMN IF NOT EXISTS eula text;

COMMENT ON COLUMN marketplace_markets.after_sales_introduction IS
    'Default after-sales introduction of the market''s products. A product with its own text or PDF does not use it.';
COMMENT ON COLUMN marketplace_markets.support_content IS
    'Default support content of the market''s products. A product with its own text or PDF does not use it.';
COMMENT ON COLUMN marketplace_markets.refund_policy IS
    'Default refund policy of the market''s products. A product with its own text or PDF does not use it.';
COMMENT ON COLUMN marketplace_markets.eula IS
    'Default end user licence agreement of the market''s products. A product with its own text or PDF does not use it.';

COMMIT;
