<?php

Route::prefix('marketplace')->group(
    function () {
        Route::prefix('accounts')->group(
            function () {
                Route::get('/', 'Accounts\AccountsController@index');
                Route::get('/actions', 'Accounts\AccountsController@getActions');

                Route::get('{marketplace_accounts}/tags ', 'Accounts\AccountsController@tags');
                Route::post('{marketplace_accounts}/tags ', 'Accounts\AccountsController@saveTags');
                Route::get('{marketplace_accounts}/addresses ', 'Accounts\AccountsController@addresses');
                Route::post('{marketplace_accounts}/addresses ', 'Accounts\AccountsController@saveAddresses');

                Route::get('/{marketplace_accounts}/{subObjects}', 'Accounts\AccountsController@relatedObjects');
                Route::get('/{marketplace_accounts}', 'Accounts\AccountsController@show');

                Route::post('/', 'Accounts\AccountsController@store');
                Route::post('/{marketplace_accounts}/do/{action}', 'Accounts\AccountsController@doAction');

                Route::patch('/{marketplace_accounts}', 'Accounts\AccountsController@update');
                Route::delete('/{marketplace_accounts}', 'Accounts\AccountsController@destroy');
            }
        );

        Route::prefix('markets')->group(
            function () {
                Route::get('/', 'Markets\MarketsController@index');
                Route::get('/actions', 'Markets\MarketsController@getActions');

                // Market management for the panel. Before the {marketplace_markets} routes.
                Route::get('/stats', 'Markets\MarketsController@stats');
                Route::get('/storage-info', 'Markets\MarketsController@storageInfo');
                Route::get('/{marketplace_markets}/impact', 'Markets\MarketsController@impact');
                Route::post('/{marketplace_markets}/move-products', 'Markets\MarketsController@moveProducts');

                // Website connection (leo4#1480). The public side is served by the app under /public, by key only.
                Route::get('/{marketplace_markets}/website', 'Markets\MarketsController@website');
                Route::match(['put', 'patch'], '/{marketplace_markets}/website', 'Markets\MarketsController@saveWebsite');
                Route::post('/{marketplace_markets}/website/rotate-key', 'Markets\MarketsController@rotateWebsiteKey');
                Route::delete('/{marketplace_markets}/website', 'Markets\MarketsController@disconnectWebsite');

                // Default policies of the market's products (leo4#1567). Before the {subObjects} catch-all.
                Route::get('/{marketplace_markets}/policies', 'Policies\MarketPoliciesController@index');
                Route::match(['put', 'patch'], '/{marketplace_markets}/policies', 'Policies\MarketPoliciesController@update');
                Route::get('/{marketplace_markets}/policies/{policy}/document', 'Policies\MarketPoliciesController@document');
                Route::post('/{marketplace_markets}/policies/{policy}/document', 'Policies\MarketPoliciesController@storeDocument');
                Route::delete('/{marketplace_markets}/policies/{policy}/document', 'Policies\MarketPoliciesController@destroyDocument');

                Route::get('{marketplace_markets}/tags ', 'Markets\MarketsController@tags');
                Route::post('{marketplace_markets}/tags ', 'Markets\MarketsController@saveTags');
                Route::get('{marketplace_markets}/addresses ', 'Markets\MarketsController@addresses');
                Route::post('{marketplace_markets}/addresses ', 'Markets\MarketsController@saveAddresses');

                Route::get('/{marketplace_markets}/{subObjects}', 'Markets\MarketsController@relatedObjects');
                Route::get('/{marketplace_markets}', 'Markets\MarketsController@show');

                Route::post('/', 'Markets\MarketsController@store');
                Route::post('/{marketplace_markets}/do/{action}', 'Markets\MarketsController@doAction');

                Route::patch('/{marketplace_markets}', 'Markets\MarketsController@update');
                Route::delete('/{marketplace_markets}', 'Markets\MarketsController@destroy');
            }
        );

        Route::prefix('product-catalogs')->group(
            function () {
                Route::get('/', 'ProductCatalogs\ProductCatalogsController@index');
                Route::get('/actions', 'ProductCatalogs\ProductCatalogsController@getActions');

                Route::get('{marketplace_product_catalogs}/tags ', 'ProductCatalogs\ProductCatalogsController@tags');
                Route::post('{marketplace_product_catalogs}/tags ', 'ProductCatalogs\ProductCatalogsController@saveTags');
                Route::get('{marketplace_product_catalogs}/addresses ', 'ProductCatalogs\ProductCatalogsController@addresses');
                Route::post('{marketplace_product_catalogs}/addresses ', 'ProductCatalogs\ProductCatalogsController@saveAddresses');

                Route::get('/{marketplace_product_catalogs}/{subObjects}', 'ProductCatalogs\ProductCatalogsController@relatedObjects');
                Route::get('/{marketplace_product_catalogs}', 'ProductCatalogs\ProductCatalogsController@show');

                Route::post('/', 'ProductCatalogs\ProductCatalogsController@store');
                Route::post('/{marketplace_product_catalogs}/do/{action}', 'ProductCatalogs\ProductCatalogsController@doAction');

                Route::patch('/{marketplace_product_catalogs}', 'ProductCatalogs\ProductCatalogsController@update');
                Route::delete('/{marketplace_product_catalogs}', 'ProductCatalogs\ProductCatalogsController@destroy');
            }
        );

        Route::prefix('products')->group(
            function () {
                Route::get('/', 'Products\ProductsController@index');
                Route::get('/actions', 'Products\ProductsController@getActions');

                // CSV import / export of a market's products (leo4#1479). Before the {marketplace_products} routes.
                Route::get('/csv/template', 'ProductsCsv\ProductsCsvController@template');
                Route::get('/csv/columns', 'ProductsCsv\ProductsCsvController@columns');
                Route::get('/csv/export', 'ProductsCsv\ProductsCsvController@export');
                Route::post('/csv/import', 'ProductsCsv\ProductsCsvController@import');
                Route::get('/csv/imports/{importId}', 'ProductsCsv\ProductsCsvController@status');

                // Lifecycle for the panel (archive / restore / impact / stats). Before the {marketplace_products} routes.
                Route::get('/stats','Products\ProductsController@stats');
                Route::get('/trash', 'Products\ProductsController@trash');
                Route::get('/{marketplace_products}/impact', 'Products\ProductsController@impact');
                Route::post('/{marketplace_products}/lifecycle', 'Products\ProductsController@lifecycle');
                Route::post('/{marketplace_products}/archive', 'Products\ProductsController@archive');
                Route::post('/{marketplace_products}/unarchive', 'Products\ProductsController@unarchive');
                Route::post('/{marketplace_products}/restore', 'Products\ProductsController@restore');

                Route::get('{marketplace_products}/tags ', 'Products\ProductsController@tags');
                Route::post('{marketplace_products}/tags ', 'Products\ProductsController@saveTags');
                Route::get('{marketplace_products}/addresses ', 'Products\ProductsController@addresses');
                Route::post('{marketplace_products}/addresses ', 'Products\ProductsController@saveAddresses');

                // Added: product images (URL / own S3 bucket references). Declared before the {subObjects} catch-all.
                Route::get('/{marketplace_products}/images', 'ProductImages\ProductImagesController@index');
                Route::post('/{marketplace_products}/images', 'ProductImages\ProductImagesController@store');
                Route::post('/{marketplace_products}/images/upload', 'ProductImages\ProductImagesController@upload');
                Route::post('/{marketplace_products}/images/import', 'ProductImages\ProductImagesController@import');
                Route::put('/{marketplace_products}/images/order', 'ProductImages\ProductImagesController@reorder');
                Route::post('/{marketplace_products}/images/push-shopify', 'ProductImages\\ProductImagesController@pushShopify');
                Route::post('/{marketplace_products}/images/{image}/cover', 'ProductImages\ProductImagesController@cover');
                Route::patch('/{marketplace_products}/images/{image}', 'ProductImages\ProductImagesController@update');
                Route::delete('/{marketplace_products}/images/{image}', 'ProductImages\ProductImagesController@destroy');

                // Added (leo4#1583): product videos (YouTube / Vimeo links) and downloads. Before the {subObjects} catch-all.
                Route::get('/{marketplace_products}/videos', 'ProductMedia\ProductMediaController@videos');
                Route::post('/{marketplace_products}/videos', 'ProductMedia\ProductMediaController@storeVideo');
                Route::put('/{marketplace_products}/videos/order', 'ProductMedia\ProductMediaController@reorderVideos');
                Route::patch('/{marketplace_products}/videos/{video}', 'ProductMedia\ProductMediaController@updateVideo');
                Route::delete('/{marketplace_products}/videos/{video}', 'ProductMedia\ProductMediaController@destroyVideo');
                Route::get('/{marketplace_products}/downloads', 'ProductMedia\ProductMediaController@downloads');
                Route::post('/{marketplace_products}/downloads', 'ProductMedia\ProductMediaController@storeDownload');
                Route::put('/{marketplace_products}/downloads/order', 'ProductMedia\ProductMediaController@reorderDownloads');
                Route::get('/{marketplace_products}/downloads/{download}/download', 'ProductMedia\ProductMediaController@streamDownload');
                Route::patch('/{marketplace_products}/downloads/{download}', 'ProductMedia\ProductMediaController@updateDownload');
                Route::delete('/{marketplace_products}/downloads/{download}', 'ProductMedia\ProductMediaController@destroyDownload');

                // Added (leo4#1398): product documents (catalog / user-manual PDFs). Before the {subObjects} catch-all.
                Route::get('/{marketplace_products}/documents', 'ProductDocuments\ProductDocumentsController@index');
                Route::post('/{marketplace_products}/documents', 'ProductDocuments\ProductDocumentsController@store');
                Route::get('/{marketplace_products}/documents/{document}/download', 'ProductDocuments\ProductDocumentsController@download');
                Route::delete('/{marketplace_products}/documents/{document}', 'ProductDocuments\ProductDocumentsController@destroy');

                // Added (leo4#1567): the policies that apply to a product. Before the {subObjects} catch-all.
                Route::get('/{marketplace_products}/policies', 'Policies\ProductPoliciesController@index');
                Route::get('/{marketplace_products}/policies/{policy}/document', 'Policies\ProductPoliciesController@document');
                Route::delete('/{marketplace_products}/policies/{policy}', 'Policies\ProductPoliciesController@destroy');

                Route::get('/{marketplace_products}/{subObjects}', 'Products\ProductsController@relatedObjects');
                Route::get('/{marketplace_products}', 'Products\ProductsController@show');

                Route::post('/', 'Products\ProductsController@store');
                Route::post('/{marketplace_products}/do/{action}', 'Products\ProductsController@doAction');

                Route::patch('/{marketplace_products}', 'Products\ProductsController@update');
                Route::delete('/{marketplace_products}', 'Products\ProductsController@destroy');
            }
        );

        Route::prefix('subscriptions')->group(
            function () {
                Route::get('/', 'Subscriptions\SubscriptionsController@index');
                Route::get('/actions', 'Subscriptions\SubscriptionsController@getActions');

                Route::get('{marketplace_subscriptions}/tags ', 'Subscriptions\SubscriptionsController@tags');
                Route::post('{marketplace_subscriptions}/tags ', 'Subscriptions\SubscriptionsController@saveTags');
                Route::get('{marketplace_subscriptions}/addresses ', 'Subscriptions\SubscriptionsController@addresses');
                Route::post('{marketplace_subscriptions}/addresses ', 'Subscriptions\SubscriptionsController@saveAddresses');

                Route::get('/{marketplace_subscriptions}/{subObjects}', 'Subscriptions\SubscriptionsController@relatedObjects');
                Route::get('/{marketplace_subscriptions}', 'Subscriptions\SubscriptionsController@show');

                Route::post('/', 'Subscriptions\SubscriptionsController@store');
                Route::post('/{marketplace_subscriptions}/do/{action}', 'Subscriptions\SubscriptionsController@doAction');

                Route::patch('/{marketplace_subscriptions}', 'Subscriptions\SubscriptionsController@update');
                Route::delete('/{marketplace_subscriptions}', 'Subscriptions\SubscriptionsController@destroy');
            }
        );

        Route::prefix('providers')->group(
            function () {
                Route::get('/', 'Providers\ProvidersController@index');
                Route::get('/actions', 'Providers\ProvidersController@getActions');

                Route::get('{marketplace_providers}/tags ', 'Providers\ProvidersController@tags');
                Route::post('{marketplace_providers}/tags ', 'Providers\ProvidersController@saveTags');
                Route::get('{marketplace_providers}/addresses ', 'Providers\ProvidersController@addresses');
                Route::post('{marketplace_providers}/addresses ', 'Providers\ProvidersController@saveAddresses');

                Route::get('/{marketplace_providers}/{subObjects}', 'Providers\ProvidersController@relatedObjects');
                Route::get('/{marketplace_providers}', 'Providers\ProvidersController@show');

                Route::post('/', 'Providers\ProvidersController@store');
                Route::post('/{marketplace_providers}/do/{action}', 'Providers\ProvidersController@doAction');
                // Queues an Ideasoft sync (products/inventory) for the provider on demand.
                Route::post('/{marketplace_providers}/sync', 'Providers\ProvidersController@sync');
                // Resumes a provider paused after repeated sync failures and queues a sync.
                Route::post('/{marketplace_providers}/resume', 'Providers\ProvidersController@resume');

                Route::patch('/{marketplace_providers}', 'Providers\ProvidersController@update');
                Route::delete('/{marketplace_providers}', 'Providers\ProvidersController@destroy');
            }
        );

        Route::prefix('orders')->group(
            function () {
                Route::get('/', 'Orders\OrdersController@index');
                Route::get('/actions', 'Orders\OrdersController@getActions');

                // Order stages for the panel. Before the {marketplace_orders} routes.
                Route::get('/{marketplace_orders}/timeline', 'Orders\OrdersController@timeline');
                Route::post('/{marketplace_orders}/transition', 'Orders\OrdersController@transition');

                Route::get('{marketplace_orders}/tags ', 'Orders\OrdersController@tags');
                Route::post('{marketplace_orders}/tags ', 'Orders\OrdersController@saveTags');
                Route::get('{marketplace_orders}/addresses ', 'Orders\OrdersController@addresses');
                Route::post('{marketplace_orders}/addresses ', 'Orders\OrdersController@saveAddresses');

                Route::get('/{marketplace_orders}/{subObjects}', 'Orders\OrdersController@relatedObjects');
                Route::get('/{marketplace_orders}', 'Orders\OrdersController@show');

                Route::post('/', 'Orders\OrdersController@store');
                Route::post('/{marketplace_orders}/do/{action}', 'Orders\OrdersController@doAction');

                Route::patch('/{marketplace_orders}', 'Orders\OrdersController@update');
                Route::delete('/{marketplace_orders}', 'Orders\OrdersController@destroy');
            }
        );

        Route::prefix('product-mappings')->group(
            function () {
                Route::get('/', 'ProductMappings\ProductMappingsController@index');
                Route::get('/actions', 'ProductMappings\ProductMappingsController@getActions');

                Route::get('{marketplace_product_mappings}/tags ', 'ProductMappings\ProductMappingsController@tags');
                Route::post('{marketplace_product_mappings}/tags ', 'ProductMappings\ProductMappingsController@saveTags');
                Route::get('{marketplace_product_mappings}/addresses ', 'ProductMappings\ProductMappingsController@addresses');
                Route::post('{marketplace_product_mappings}/addresses ', 'ProductMappings\ProductMappingsController@saveAddresses');

                Route::get('/{marketplace_product_mappings}/{subObjects}', 'ProductMappings\ProductMappingsController@relatedObjects');
                Route::get('/{marketplace_product_mappings}', 'ProductMappings\ProductMappingsController@show');

                Route::post('/', 'ProductMappings\ProductMappingsController@store');
                Route::post('/{marketplace_product_mappings}/do/{action}', 'ProductMappings\ProductMappingsController@doAction');

                Route::patch('/{marketplace_product_mappings}', 'ProductMappings\ProductMappingsController@update');
                Route::delete('/{marketplace_product_mappings}', 'ProductMappings\ProductMappingsController@destroy');
            }
        );

        Route::prefix('order-items')->group(
            function () {
                Route::get('/', 'OrderItems\OrderItemsController@index');
                Route::get('/actions', 'OrderItems\OrderItemsController@getActions');

                Route::get('{marketplace_order_items}/tags ', 'OrderItems\OrderItemsController@tags');
                Route::post('{marketplace_order_items}/tags ', 'OrderItems\OrderItemsController@saveTags');
                Route::get('{marketplace_order_items}/addresses ', 'OrderItems\OrderItemsController@addresses');
                Route::post('{marketplace_order_items}/addresses ', 'OrderItems\OrderItemsController@saveAddresses');

                Route::get('/{marketplace_order_items}/{subObjects}', 'OrderItems\OrderItemsController@relatedObjects');
                Route::get('/{marketplace_order_items}', 'OrderItems\OrderItemsController@show');

                Route::post('/', 'OrderItems\OrderItemsController@store');
                Route::post('/{marketplace_order_items}/do/{action}', 'OrderItems\OrderItemsController@doAction');

                Route::patch('/{marketplace_order_items}', 'OrderItems\OrderItemsController@update');
                Route::delete('/{marketplace_order_items}', 'OrderItems\OrderItemsController@destroy');
            }
        );

        Route::prefix('product-catalog-mappings')->group(
            function () {
                Route::get('/', 'ProductCatalogMappings\ProductCatalogMappingsController@index');
                Route::get('/actions', 'ProductCatalogMappings\ProductCatalogMappingsController@getActions');

                Route::get('{mpcm}/tags ', 'ProductCatalogMappings\ProductCatalogMappingsController@tags');
                Route::post('{mpcm}/tags ', 'ProductCatalogMappings\ProductCatalogMappingsController@saveTags');
                Route::get('{mpcm}/addresses ', 'ProductCatalogMappings\ProductCatalogMappingsController@addresses');
                Route::post('{mpcm}/addresses ', 'ProductCatalogMappings\ProductCatalogMappingsController@saveAddresses');

                Route::get('/{mpcm}/{subObjects}', 'ProductCatalogMappings\ProductCatalogMappingsController@relatedObjects');
                Route::get('/{mpcm}', 'ProductCatalogMappings\ProductCatalogMappingsController@show');

                Route::post('/', 'ProductCatalogMappings\ProductCatalogMappingsController@store');
                Route::post('/{mpcm}/do/{action}', 'ProductCatalogMappings\ProductCatalogMappingsController@doAction');

                Route::patch('/{mpcm}', 'ProductCatalogMappings\ProductCatalogMappingsController@update');
                Route::delete('/{mpcm}', 'ProductCatalogMappings\ProductCatalogMappingsController@destroy');
            }
        );

        Route::prefix('status-mappings')->group(
            function () {
                Route::get('/', 'StatusMappings\StatusMappingsController@index');
                Route::get('/actions', 'StatusMappings\StatusMappingsController@getActions');

                Route::get('{marketplace_status_mappings}/tags ', 'StatusMappings\StatusMappingsController@tags');
                Route::post('{marketplace_status_mappings}/tags ', 'StatusMappings\StatusMappingsController@saveTags');
                Route::get('{marketplace_status_mappings}/addresses ', 'StatusMappings\StatusMappingsController@addresses');
                Route::post('{marketplace_status_mappings}/addresses ', 'StatusMappings\StatusMappingsController@saveAddresses');

                Route::get('/{marketplace_status_mappings}/{subObjects}', 'StatusMappings\StatusMappingsController@relatedObjects');
                Route::get('/{marketplace_status_mappings}', 'StatusMappings\StatusMappingsController@show');

                Route::post('/', 'StatusMappings\StatusMappingsController@store');
                Route::post('/{marketplace_status_mappings}/do/{action}', 'StatusMappings\StatusMappingsController@doAction');

                Route::patch('/{marketplace_status_mappings}', 'StatusMappings\StatusMappingsController@update');
                Route::delete('/{marketplace_status_mappings}', 'StatusMappings\StatusMappingsController@destroy');
            }
        );

        Route::prefix('order-status-history')->group(
            function () {
                Route::get('/', 'OrderStatusHistories\OrderStatusHistoriesController@index');
                Route::get('/actions', 'OrderStatusHistories\OrderStatusHistoriesController@getActions');

                Route::get('{marketplace_order_status_history}/tags ', 'OrderStatusHistories\OrderStatusHistoriesController@tags');
                Route::post('{marketplace_order_status_history}/tags ', 'OrderStatusHistories\OrderStatusHistoriesController@saveTags');
                Route::get('{marketplace_order_status_history}/addresses ', 'OrderStatusHistories\OrderStatusHistoriesController@addresses');
                Route::post('{marketplace_order_status_history}/addresses ', 'OrderStatusHistories\OrderStatusHistoriesController@saveAddresses');

                Route::get('/{marketplace_order_status_history}/{subObjects}', 'OrderStatusHistories\OrderStatusHistoriesController@relatedObjects');
                Route::get('/{marketplace_order_status_history}', 'OrderStatusHistories\OrderStatusHistoriesController@show');

                Route::post('/', 'OrderStatusHistories\OrderStatusHistoriesController@store');
                Route::post('/{marketplace_order_status_history}/do/{action}', 'OrderStatusHistories\OrderStatusHistoriesController@doAction');

                Route::patch('/{marketplace_order_status_history}', 'OrderStatusHistories\OrderStatusHistoriesController@update');
                Route::delete('/{marketplace_order_status_history}', 'OrderStatusHistories\OrderStatusHistoriesController@destroy');
            }
        );

        // Product families (leo4#1397): accessories, spare parts and bundled items of a main product.
        Route::prefix('product-relations')->group(
            function () {
                Route::get('/', 'ProductRelations\ProductRelationsController@index');
                Route::get('/actions', 'ProductRelations\ProductRelationsController@getActions');

                Route::get('/{marketplace_product_relations}/{subObjects}', 'ProductRelations\ProductRelationsController@relatedObjects');
                Route::get('/{marketplace_product_relations}', 'ProductRelations\ProductRelationsController@show');

                Route::post('/', 'ProductRelations\ProductRelationsController@store');
                Route::patch('/{marketplace_product_relations}', 'ProductRelations\ProductRelationsController@update');
                Route::delete('/{marketplace_product_relations}', 'ProductRelations\ProductRelationsController@destroy');
            }
        );

        Route::prefix('stock-movements')->group(
            function () {
                Route::get('/', 'StockMovements\StockMovementsController@index');
                Route::get('/actions', 'StockMovements\StockMovementsController@getActions');
                // Units sold / rented / received per plan (and per day, week or month).
                Route::get('/summary', 'StockMovements\StockMovementsController@summary');

                Route::get('/{marketplace_stock_movements}/{subObjects}', 'StockMovements\StockMovementsController@relatedObjects');
                Route::get('/{marketplace_stock_movements}', 'StockMovements\StockMovementsController@show');

                // Append-only ledger: no PATCH / DELETE. A mistake is corrected with an adjustment movement.
                Route::post('/', 'StockMovements\StockMovementsController@store');
            }
        );

        Route::prefix('order-items-perspective')->group(
            function () {
                Route::get('/', 'OrderItemsPerspective\OrderItemsPerspectiveController@index');
                Route::get('/actions', 'OrderItemsPerspective\OrderItemsPerspectiveController@getActions');

                Route::get('{moip}/tags ', 'OrderItemsPerspective\OrderItemsPerspectiveController@tags');
                Route::post('{moip}/tags ', 'OrderItemsPerspective\OrderItemsPerspectiveController@saveTags');
                Route::get('{moip}/addresses ', 'OrderItemsPerspective\OrderItemsPerspectiveController@addresses');
                Route::post('{moip}/addresses ', 'OrderItemsPerspective\OrderItemsPerspectiveController@saveAddresses');

                Route::get('/{moip}/{subObjects}', 'OrderItemsPerspective\OrderItemsPerspectiveController@relatedObjects');
                Route::get('/{moip}', 'OrderItemsPerspective\OrderItemsPerspectiveController@show');

                Route::post('/', 'OrderItemsPerspective\OrderItemsPerspectiveController@store');
                Route::post('/{moip}/do/{action}', 'OrderItemsPerspective\OrderItemsPerspectiveController@doAction');

                Route::patch('/{moip}', 'OrderItemsPerspective\OrderItemsPerspectiveController@update');
                Route::delete('/{moip}', 'OrderItemsPerspective\OrderItemsPerspectiveController@destroy');
            }
        );

        Route::prefix('markets-perspective')->group(
            function () {
                Route::get('/', 'MarketsPerspective\MarketsPerspectiveController@index');
                Route::get('/actions', 'MarketsPerspective\MarketsPerspectiveController@getActions');

                Route::get('{marketplace_markets_perspective}/tags ', 'MarketsPerspective\MarketsPerspectiveController@tags');
                Route::post('{marketplace_markets_perspective}/tags ', 'MarketsPerspective\MarketsPerspectiveController@saveTags');
                Route::get('{marketplace_markets_perspective}/addresses ', 'MarketsPerspective\MarketsPerspectiveController@addresses');
                Route::post('{marketplace_markets_perspective}/addresses ', 'MarketsPerspective\MarketsPerspectiveController@saveAddresses');

                Route::get('/{marketplace_markets_perspective}/{subObjects}', 'MarketsPerspective\MarketsPerspectiveController@relatedObjects');
                Route::get('/{marketplace_markets_perspective}', 'MarketsPerspective\MarketsPerspectiveController@show');

                Route::post('/', 'MarketsPerspective\MarketsPerspectiveController@store');
                Route::post('/{marketplace_markets_perspective}/do/{action}', 'MarketsPerspective\MarketsPerspectiveController@doAction');

                Route::patch('/{marketplace_markets_perspective}', 'MarketsPerspective\MarketsPerspectiveController@update');
                Route::delete('/{marketplace_markets_perspective}', 'MarketsPerspective\MarketsPerspectiveController@destroy');
            }
        );

        Route::prefix('product-catalogs-perspective')->group(
            function () {
                Route::get('/', 'ProductCatalogsPerspective\ProductCatalogsPerspectiveController@index');
                Route::get('/actions', 'ProductCatalogsPerspective\ProductCatalogsPerspectiveController@getActions');

                Route::get('{mpcp}/tags ', 'ProductCatalogsPerspective\ProductCatalogsPerspectiveController@tags');
                Route::post('{mpcp}/tags ', 'ProductCatalogsPerspective\ProductCatalogsPerspectiveController@saveTags');
                Route::get('{mpcp}/addresses ', 'ProductCatalogsPerspective\ProductCatalogsPerspectiveController@addresses');
                Route::post('{mpcp}/addresses ', 'ProductCatalogsPerspective\ProductCatalogsPerspectiveController@saveAddresses');

                Route::get('/{mpcp}/{subObjects}', 'ProductCatalogsPerspective\ProductCatalogsPerspectiveController@relatedObjects');
                Route::get('/{mpcp}', 'ProductCatalogsPerspective\ProductCatalogsPerspectiveController@show');

                Route::post('/', 'ProductCatalogsPerspective\ProductCatalogsPerspectiveController@store');
                Route::post('/{mpcp}/do/{action}', 'ProductCatalogsPerspective\ProductCatalogsPerspectiveController@doAction');

                Route::patch('/{mpcp}', 'ProductCatalogsPerspective\ProductCatalogsPerspectiveController@update');
                Route::delete('/{mpcp}', 'ProductCatalogsPerspective\ProductCatalogsPerspectiveController@destroy');
            }
        );

        Route::prefix('products-perspective')->group(
            function () {
                Route::get('/', 'ProductsPerspective\ProductsPerspectiveController@index');
                Route::get('/actions', 'ProductsPerspective\ProductsPerspectiveController@getActions');

                Route::get('{marketplace_products_perspective}/tags ', 'ProductsPerspective\ProductsPerspectiveController@tags');
                Route::post('{marketplace_products_perspective}/tags ', 'ProductsPerspective\ProductsPerspectiveController@saveTags');
                Route::get('{marketplace_products_perspective}/addresses ', 'ProductsPerspective\ProductsPerspectiveController@addresses');
                Route::post('{marketplace_products_perspective}/addresses ', 'ProductsPerspective\ProductsPerspectiveController@saveAddresses');

                Route::get('/{marketplace_products_perspective}/{subObjects}', 'ProductsPerspective\ProductsPerspectiveController@relatedObjects');
                Route::get('/{marketplace_products_perspective}', 'ProductsPerspective\ProductsPerspectiveController@show');

                Route::post('/', 'ProductsPerspective\ProductsPerspectiveController@store');
                Route::post('/{marketplace_products_perspective}/do/{action}', 'ProductsPerspective\ProductsPerspectiveController@doAction');

                Route::patch('/{marketplace_products_perspective}', 'ProductsPerspective\ProductsPerspectiveController@update');
                Route::delete('/{marketplace_products_perspective}', 'ProductsPerspective\ProductsPerspectiveController@destroy');
            }
        );

        Route::prefix('provider-sync-states')->group(
            function () {
                Route::get('/', 'ProviderSyncStates\ProviderSyncStatesController@index');
                Route::get('/actions', 'ProviderSyncStates\ProviderSyncStatesController@getActions');

                Route::get('{marketplace_provider_sync_states}/tags ', 'ProviderSyncStates\ProviderSyncStatesController@tags');
                Route::post('{marketplace_provider_sync_states}/tags ', 'ProviderSyncStates\ProviderSyncStatesController@saveTags');
                Route::get('{marketplace_provider_sync_states}/addresses ', 'ProviderSyncStates\ProviderSyncStatesController@addresses');
                Route::post('{marketplace_provider_sync_states}/addresses ', 'ProviderSyncStates\ProviderSyncStatesController@saveAddresses');

                Route::get('/{marketplace_provider_sync_states}/{subObjects}', 'ProviderSyncStates\ProviderSyncStatesController@relatedObjects');
                Route::get('/{marketplace_provider_sync_states}', 'ProviderSyncStates\ProviderSyncStatesController@show');

                Route::post('/', 'ProviderSyncStates\ProviderSyncStatesController@store');
                Route::post('/{marketplace_provider_sync_states}/do/{action}', 'ProviderSyncStates\ProviderSyncStatesController@doAction');

                Route::patch('/{marketplace_provider_sync_states}', 'ProviderSyncStates\ProviderSyncStatesController@update');
                Route::delete('/{marketplace_provider_sync_states}', 'ProviderSyncStates\ProviderSyncStatesController@destroy');
            }
        );

        // EDIT AFTER HERE - WARNING: ABOVE THIS LINE MAY BE REGENERATED AND YOU MAY LOSE CODE







































































































































































































































































































































    }
);




































































