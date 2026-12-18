<?php

namespace NextDeveloper\Marketplace\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use NextDeveloper\Commons\Database\GlobalScopes\LimitScope;
use NextDeveloper\IAM\Database\Scopes\AuthorizationScope;
use NextDeveloper\IAM\Helpers\UserHelper;
use NextDeveloper\Marketplace\Database\Models\Providers;
use NextDeveloper\Marketplace\Services\Marketplaces\ShopifyProductCreateService;
use NextDeveloper\Marketplace\Services\Marketplaces\ShopifyService;

/**
 * Creates local products that are not on a Shopify shop yet, then links them.
 *
 * Gated like the catalogue push, and for the same reason: Shopify has no undo. Nothing is created until an operator
 * has reviewed a dry-run and approved it for the connection, a run is capped, and products arrive as DRAFT.
 *
 *   marketplace:create-shopify-products --provider=10 --dry-run
 *   marketplace:create-shopify-products --provider=10 --approve
 *   marketplace:create-shopify-products --provider=10 --limit=5
 *   marketplace:create-shopify-products --provider=10 --revoke
 */
class CreateShopifyProductsCommand extends Command
{
    public const DEFAULT_LIMIT = 25;

    protected $signature = 'marketplace:create-shopify-products
                            {--provider= : The Shopify provider (id or uuid). Required}
                            {--market= : Local market whose products are created. Defaults to the provider\'s market}
                            {--limit= : Most products to look at (dry-run) or create (default 25 when creating)}
                            {--publish : Create as ACTIVE (publicly visible) instead of DRAFT}
                            {--dry-run : Report what would be created without writing}
                            {--approve : Allow creating products for this provider, after reviewing a dry-run}
                            {--revoke : Disallow creating products for this provider}';

    protected $description = 'Create local products on a Shopify shop (draft by default) and link them';

    public function handle(): int
    {
        $provider = $this->provider();

        if (! $provider) {
            $this->error('Give one active Shopify provider with --provider=<id|uuid>.');

            return self::FAILURE;
        }

        if ($this->option('revoke')) {
            $config = $provider->getApiConfigArray();
            unset($config['product_create']['approved_at'], $config['product_create']['approved_by']);
            $provider->updateQuietly(['api_config' => $config]);
            $this->info("Product creation revoked for {$provider->name} (id {$provider->id}).");

            return self::SUCCESS;
        }

        if ($this->option('approve')) {
            return $this->approve($provider);
        }

        if (! $provider->canPush('products')) {
            $this->error('sync_policy.products.direction is pull-only for this provider; set it to push or two-way first.');

            return self::FAILURE;
        }

        $marketId = (int) ($this->option('market') ?: $provider->marketplace_market_id);
        $dryRun = (bool) $this->option('dry-run');
        $given = $this->option('limit');
        $limit = $given !== null && $given !== '' ? max(1, (int) $given) : null;
        $createLimit = $limit ?? self::DEFAULT_LIMIT;
        $status = $this->option('publish') ? 'ACTIVE' : 'DRAFT';

        if (! $dryRun && data_get($provider->getApiConfigArray(), 'product_create.approved_at') === null) {
            $this->error('Product creation is not approved. Run --dry-run, review it, then --approve.');

            return self::FAILURE;
        }

        UserHelper::setUserById($provider->iam_user_id);
        UserHelper::setCurrentAccountById($provider->iam_account_id);
        UserHelper::bypassRolesCheck(true);

        $creator = new ShopifyProductCreateService(new ShopifyService($provider));

        // A dry-run looks at the whole market unless --limit samples it; each product costs one SKU lookup on the shop.
        $candidates = $creator->candidates($marketId, $dryRun ? $limit : $createLimit);

        $this->line("<info>{$provider->name}</info> (id {$provider->id}) — market {$marketId}, {$candidates->count()} unmapped product(s)"
            .($dryRun ? ' [DRY-RUN]' : " — creating as {$status}, limit {$createLimit}"));

        $created = $exists = $blocked = $failed = 0;

        foreach ($candidates as $product) {
            $plan = $creator->plan($product);

            if ($plan['status'] === ShopifyProductCreateService::STATUS_BLOCKED) {
                $blocked++;
                $this->line("  <comment>blocked</comment> #{$product->id} {$product->name} — {$plan['reason']}");

                continue;
            }

            if ($plan['status'] === ShopifyProductCreateService::STATUS_EXISTS) {
                $exists++;
                $this->line("  <comment>exists </comment> #{$product->id} {$product->name} — {$plan['reason']}");

                continue;
            }

            if ($dryRun) {
                $created++;
                $this->line("  would create #{$product->id} {$product->name} [".implode(', ', $plan['skus']).']');

                continue;
            }

            try {
                $result = $creator->create($product, $status);

                if (($result['created'] ?? false) !== true) {
                    $failed++;
                    $this->line("  <error>skipped</error> #{$product->id} {$product->name} — ".($result['reason'] ?? '?'));

                    continue;
                }

                $created++;
                $this->line("  <info>created</info> #{$product->id} {$product->name} → {$result['external_id']}"
                    .(($result['linked'] ?? false) ? " ({$result['variants_linked']}/{$result['variants_expected']} variants linked)" : ' (NOT linked: '.($result['reason'] ?? '?').')'));
            } catch (\Throwable $e) {
                $failed++;
                $this->line("  <error>failed</error> #{$product->id} {$product->name} — ".$e->getMessage());
            }
        }

        $this->line(($dryRun ? 'would create' : 'created')."={$created} exists={$exists} blocked={$blocked} failed={$failed}");

        if ($dryRun) {
            $config = $provider->getApiConfigArray();
            $config['product_create']['dry_run_at'] = Carbon::now()->toIso8601String();
            $config['product_create']['dry_run_would_create'] = $created;
            $provider->updateQuietly(['api_config' => $config]);

            if ($created > 0) {
                $this->line('');
                $this->warn('Nothing was written. To allow creating these:');
                $this->line("    php artisan marketplace:create-shopify-products --provider={$provider->id} --approve");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Approval requires a dry-run within the last half hour, so nobody enables creation without having just looked
     * at what it would create.
     */
    private function approve(Providers $provider): int
    {
        $config = $provider->getApiConfigArray();
        $dryRunAt = data_get($config, 'product_create.dry_run_at');

        if ($dryRunAt === null || Carbon::parse($dryRunAt)->lt(Carbon::now()->subMinutes(30))) {
            $this->error("No recent dry-run for {$provider->name} (id {$provider->id}).");
            $this->line("    php artisan marketplace:create-shopify-products --provider={$provider->id} --dry-run");

            return self::FAILURE;
        }

        $config['product_create']['approved_at'] = Carbon::now()->toIso8601String();
        $config['product_create']['approved_by'] = optional(UserHelper::me())->uuid ?? 'console';
        $provider->updateQuietly(['api_config' => $config]);

        $this->info("Product creation APPROVED for {$provider->name} (id {$provider->id}).");
        $this->line('  Reviewed dry-run covered '.data_get($config, 'product_create.dry_run_would_create', '?').' product(s) at '.$dryRunAt);

        return self::SUCCESS;
    }

    private function provider(): ?Providers
    {
        $ref = $this->option('provider');

        if (! $ref) {
            return null;
        }

        $query = Providers::withoutGlobalScope(AuthorizationScope::class)->withoutGlobalScope(LimitScope::class)
            ->whereRaw("lower(trim(adapter)) = 'shopify'")
            ->where('is_active', true);

        is_numeric($ref) ? $query->where('id', (int) $ref) : $query->where('uuid', $ref);

        return $query->first();
    }
}
