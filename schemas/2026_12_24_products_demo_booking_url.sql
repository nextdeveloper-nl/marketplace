-- PostgreSQL
-- leo4#1584: calendar link per product for the "Book a demo" button.
--
-- NOT APPLIED. Run by hand, once, on the shared DB BEFORE deploying the package version that ships this file
-- (the product model lists demo_booking_url as fillable and the website connection selects it).
-- Safe to re-run: ADD COLUMN IF NOT EXISTS / DROP CONSTRAINT IF EXISTS.

BEGIN;

ALTER TABLE marketplace_products
    ADD COLUMN IF NOT EXISTS demo_booking_url text;

COMMENT ON COLUMN marketplace_products.demo_booking_url IS
    'https calendar page (Google Calendar appointments, Calendly, Microsoft Bookings, ...) the product page''s "Book a demo" button opens in a new tab. Null hides the button.';

-- Defence in depth: the API already refuses anything but https (Helpers/DemoBookingUrl).
ALTER TABLE marketplace_products
    DROP CONSTRAINT IF EXISTS marketplace_products_demo_booking_url_https;
ALTER TABLE marketplace_products
    ADD CONSTRAINT marketplace_products_demo_booking_url_https
        CHECK (demo_booking_url IS NULL OR (demo_booking_url ~* '^https://' AND length(demo_booking_url) <= 2048));

COMMIT;
