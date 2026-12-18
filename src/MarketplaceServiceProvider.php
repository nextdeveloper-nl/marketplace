<?php

namespace NextDeveloper\Marketplace;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;
use NextDeveloper\Commons\AbstractServiceProvider;
use NextDeveloper\Marketplace\Console\Commands\EbaySearchCommand;
use NextDeveloper\Marketplace\Console\Commands\FetchProviderOrdersCommand;
use NextDeveloper\Marketplace\Console\Commands\IdeasoftProbeCommand;
use NextDeveloper\Marketplace\Console\Commands\CreateShopifyProductsCommand;
use NextDeveloper\Marketplace\Console\Commands\PushShopifyCommand;
use NextDeveloper\Marketplace\Console\Commands\ShopifyStatusCommand;
use NextDeveloper\Marketplace\Console\Commands\SyncEbayCommand;
use NextDeveloper\Marketplace\Console\Commands\SyncIdeasoftCommand;
use NextDeveloper\Marketplace\Console\Commands\ShopifyWebhooksCommand;
use NextDeveloper\Marketplace\Console\Commands\SyncShopifyCommand;

/**
 * Class MarketplaceServiceProvider
 */
class MarketplaceServiceProvider extends AbstractServiceProvider
{
    /**
     * @var bool
     */
    protected $defer = false;

    /**
     * @return void
     *
     * @throws \Exception
     */
    public function boot()
    {
        $this->publishes([
            __DIR__.'/../config/marketplace.php' => config_path('marketplace.php'),
        ], 'config');

        $this->loadViewsFrom($this->dir.'/../resources/views', 'Marketplace');

        //        $this->bootErrorHandler();
        $this->bootChannelRoutes();
        $this->bootModelBindings();
        $this->bootLogger();
        $this->bootSchedule();
    }

    /**
     * @return void
     */
    public function register()
    {
        $this->registerHelpers();
        $this->registerMiddlewares('generator');
        $this->registerRoutes();
        $this->registerCommands();

        $this->mergeConfigFrom(__DIR__.'/../config/marketplace.php', 'marketplace');
        $this->customMergeConfigFrom(__DIR__.'/../config/relation.php', 'relation');
    }

    /**
     * @return void
     */
    public function bootLogger()
    {
        //        $monolog = Log::getMonolog();
        //        $monolog->pushProcessor(new \Monolog\Processor\WebProcessor());
        //        $monolog->pushProcessor(new \Monolog\Processor\MemoryUsageProcessor());
        //        $monolog->pushProcessor(new \Monolog\Processor\MemoryPeakUsageProcessor());
    }

    /**
     * @return array
     */
    public function provides()
    {
        return ['generator'];
    }

    //    public function bootErrorHandler() {
    //        $this->app->singleton(
    //            ExceptionHandler::class,
    //            Handler::class
    //        );
    //    }

    /**
     * @return void
     */
    private function bootChannelRoutes()
    {
        if (file_exists(($file = $this->dir.'/../config/channel.routes.php'))) {
            require_once $file;
        }
    }

    /**
     * Register module routes
     *
     * @return void
     */
    protected function registerRoutes()
    {
        if (! $this->app->routesAreCached() && config('leo.allowed_routes.marketplace', true)) {
            $this->app['router']
                ->namespace('NextDeveloper\Marketplace\Http\Controllers')
                ->group(__DIR__.DIRECTORY_SEPARATOR.'Http'.DIRECTORY_SEPARATOR.'api.routes.php');
        }
    }

    /**
     * Registers module based commands
     *
     * @return void
     */
    protected function registerCommands()
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                FetchProviderOrdersCommand::class,
                SyncShopifyCommand::class,
                ShopifyWebhooksCommand::class,
                PushShopifyCommand::class,
                CreateShopifyProductsCommand::class,
                ShopifyStatusCommand::class,
                EbaySearchCommand::class,
                IdeasoftProbeCommand::class,
                SyncIdeasoftCommand::class,
                SyncEbayCommand::class,
            ]);
        }
    }

    /**
     * This is here, in case of shit happens!
     *
     * @return void
     */
    private function checkDatabaseConnection()
    {
        $isSuccessfull = false;

        try {
            \DB::connection()->getPdo();

            $isSuccessfull = true;
        } catch (\Exception $e) {
            exit('Could not connect to the database. Please check your configuration. error:'.$e);
        }

        return $isSuccessfull;
    }
    // EDIT AFTER HERE - WARNING: ABOVE THIS LINE MAY BE REGENERATED AND YOU MAY LOSE CODE

    protected function bootSchedule(): void
    {
        $this->app->booted(function () {
            //            $schedule = $this->app->make(Schedule::class);

            //            $schedule->command('nextdeveloper:fetch-provider-orders')
            //                ->everyTenSeconds()
            //                ->when(config('marketplace.schedule.enabled'));
        });
    }
}
