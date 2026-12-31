<?php

return [
    'scopes'    =>  [
        'global' => [
            '\NextDeveloper\IAM\Database\Scopes\AuthorizationScope',
            '\NextDeveloper\Commons\Database\GlobalScopes\LimitScope',
        ]
    ],
    // Exact redirect URI registered in the Ideasoft app. Defaults to the production API callback;
    // override with IDEASOFT_REDIRECT_URI (e.g. http://localhost:8000/... for local testing).
    'ideasoft_redirect_uri' => env('IDEASOFT_REDIRECT_URI', 'https://apiv4.plusclouds.com/public/marketplace/ideasoft/callback'),
    // Product documents (catalog / user manual PDFs, leo4#1398). Stored as private objects on this filesystem disk
    // of config/filesystems.php (for example the self-hosted S3 one) and only read back through the authorised
    // download endpoint. Uploads are refused until it is set. Not 'local' or 'publitio': Commons media treats those
    // names as the public local disk / public CDN. max_kb is the largest PDF accepted.
    'documents' => [
        'disk' => env('MARKETPLACE_DOCUMENTS_DISK'),
        'max_kb' => (int) env('MARKETPLACE_DOCUMENTS_MAX_KB', 20480),
    ],
    // Uploaded product images (leo4#1641) go to a bucket of the account that owns the product; max_kb is the largest
    // image accepted. disk is an S3 disk of config/filesystems.php whose credentials may write to the buckets of
    // `server` (uuid of an S3 module server); its own bucket name is replaced. fallback_disk takes the uploads of an
    // account whose bucket is not ready. auto_bucket creates the bucket with the account's first market; the bucket is
    // billed to the account, so switch it on only where the create-market form shows the price.
    'images' => [
        'max_kb' => (int) env('MARKETPLACE_IMAGES_MAX_KB', 10240),
        'disk' => env('MARKETPLACE_IMAGES_DISK', 's3-marketplace'),
        'server' => env('MARKETPLACE_IMAGES_SERVER'),
        'fallback_disk' => env('MARKETPLACE_IMAGES_FALLBACK_DISK', 's3-public'),
        'auto_bucket' => (bool) env('MARKETPLACE_IMAGES_AUTO_BUCKET', false),
    ],
    // Product downloads (leo4#1583): files of these extensions (comma separated), stored as private objects on the
    // documents disk above. A download marked public is served without sign-in at public_url/{product}/downloads/{id}
    // (default: APP_URL/public/marketplace/products). Pages, scripts and SVG are never accepted.
    'downloads' => [
        'extensions' => env('MARKETPLACE_DOWNLOADS_EXTENSIONS'),
        'max_kb' => (int) env('MARKETPLACE_DOWNLOADS_MAX_KB', 20480),
        'public_url' => env('MARKETPLACE_DOWNLOADS_PUBLIC_URL'),
    ],
    // Market <-> seller website connection (leo4#1480). public_url is the address the website endpoints are served
    // at (the panel shows the feed / widget links built from it); cache_seconds is how long a page of a market's
    // products is cached, so a price change reaches the website within that time. The XML feed (up to 5000 products
    // a page, read by feed crawlers a few times a day) is cached for feed_cache_seconds.
    'website' => [
        'public_url' => env('MARKETPLACE_WEBSITE_PUBLIC_URL'),
        'cache_seconds' => (int) env('MARKETPLACE_WEBSITE_CACHE_SECONDS', 60),
        'feed_cache_seconds' => (int) env('MARKETPLACE_WEBSITE_FEED_CACHE_SECONDS', 900),
    ],
    'schedule' => [
        'enabled' => env('MARKETPLACE_SCHEDULE_ENABLED', false),
        'cron' => env('MARKETPLACE_SCHEDULE_CRON', '*/30 * * * * *'),
    ],
    // Application-level eBay keyset. Used for the Browse API, which needs no
    // seller login. Per-seller connections live on marketplace_providers
    // (adapter = 'ebay'): the seller's tokens are stored on the provider row,
    // while this keyset stays platform-wide.
    'ebay' => [
        'client_id' => env('EBAY_CLIENT_ID'),
        'client_secret' => env('EBAY_CLIENT_SECRET'),
        'environment' => env('EBAY_ENVIRONMENT', 'production'),
        'marketplace_id' => env('EBAY_MARKETPLACE_ID', 'EBAY_US'),
        'timeout' => env('EBAY_TIMEOUT', 30),
        // RuName: eBay's stand-in for redirect_uri in the seller consent flow. Created in the
        // eBay developer portal (User Tokens); its accept URL must point at
        // /public/marketplace/ebay/callback. The sandbox keyset has its own RuName.
        'ru_name' => env('EBAY_RU_NAME'),
        'ru_name_sandbox' => env('EBAY_RU_NAME_SANDBOX'),
        // Space-separated OAuth scopes requested from the seller.
        'oauth_scopes' => env('EBAY_OAUTH_SCOPES', implode(' ', [
            'https://api.ebay.com/oauth/api_scope/sell.inventory',
            'https://api.ebay.com/oauth/api_scope/sell.account',
            'https://api.ebay.com/oauth/api_scope/commerce.identity.readonly',
        ])),
        // Retry policy for 429 / 5xx answers from eBay (exponential backoff from the base delay).
        'retry_max' => env('EBAY_RETRY_MAX', 3),
        'retry_base_ms' => env('EBAY_RETRY_BASE_MS', 500),
        // Page size for the (later) inventory scan; eBay allows up to 200 on getInventoryItems.
        'scan_page_size' => env('EBAY_SCAN_PAGE_SIZE', 100),
    ],
];
