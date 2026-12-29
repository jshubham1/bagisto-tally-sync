<?php

namespace OpenTally\BagistoTallySync\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use OpenTally\BagistoTallySync\Console\Commands\CheckHeartbeatsCommand;
use OpenTally\BagistoTallySync\Console\Commands\DispatchRemindersCommand;
use OpenTally\BagistoTallySync\Console\Commands\GenerateMonthlyReportCommand;
use OpenTally\BagistoTallySync\Console\Commands\PruneBackupsCommand;
use OpenTally\BagistoTallySync\Console\Commands\PruneSyncLogsCommand;
use OpenTally\BagistoTallySync\Console\Commands\ScheduleBackupsCommand;
use OpenTally\BagistoTallySync\Console\Commands\SeedDemoCompanyCommand;
use OpenTally\BagistoTallySync\Console\Commands\SendDailyDigestCommand;
use OpenTally\BagistoTallySync\Console\Commands\VerifyBackupsCommand;
use OpenTally\BagistoTallySync\Contracts\GstRateFormatterContract;
use OpenTally\BagistoTallySync\Contracts\TallyCatalogBridgeContract;
use OpenTally\BagistoTallySync\Contracts\TallyNotifierContract;
use OpenTally\BagistoTallySync\Http\Middleware\AuthenticateTallyAgent;
use OpenTally\BagistoTallySync\Http\Middleware\CheckCompanyPermission;
use OpenTally\BagistoTallySync\Http\Middleware\DecompressTallyPayload;
use OpenTally\BagistoTallySync\Http\Middleware\SetTallyAdminLocale;
use OpenTally\BagistoTallySync\Http\Middleware\VerifyTallyHmac;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Support\DefaultGstRateFormatter;
use OpenTally\BagistoTallySync\Support\NullTallyCatalogBridge;
use OpenTally\BagistoTallySync\Support\NullTallyNotifier;
use Webkul\Core\Http\Middleware\NoCacheMiddleware;

class TallySyncServiceProvider extends ServiceProvider
{
    /**
     * Register package bindings, configuration, and helper functions.
     */
    public function register(): void
    {
        include_once __DIR__.'/../Support/helpers.php';

        $this->registerConfig();

        $this->registerDefaultAdapters();
    }

    /**
     * Bootstrap package migrations, translations, views, rate limiters, routes, and schedules.
     */
    public function boot(Router $router): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');

        $this->loadTranslationsFrom(__DIR__.'/../Resources/lang', 'tally_sync');

        $viewsPath = __DIR__.'/../Resources/views';

        if (is_dir($viewsPath)) {
            $this->loadViewsFrom($viewsPath, 'tally_sync');
        }

        $this->registerMiddlewareAliases($router);

        $this->registerBladeDirectives();

        $this->registerRateLimiters();

        $this->registerRoutes();

        $this->registerCommands();

        $this->registerSchedules();
    }

    /**
     * Merge package configuration files into the application config repository.
     */
    protected function registerConfig(): void
    {
        $this->mergeConfigFrom(
            dirname(__DIR__).'/Config/tally-sync.php',
            'tally-sync'
        );

        $this->mergeConfigFrom(
            dirname(__DIR__).'/Config/acl.php',
            'acl'
        );

        $this->mergeConfigFrom(
            dirname(__DIR__).'/Config/admin-menu.php',
            'menu.admin'
        );

        $this->mergeConfigFrom(
            dirname(__DIR__).'/Config/system.php',
            'core'
        );
    }

    /**
     * Bind default vendor-neutral implementations for host integration adapter contracts.
     */
    protected function registerDefaultAdapters(): void
    {
        $this->app->bindIf(GstRateFormatterContract::class, DefaultGstRateFormatter::class);

        $this->app->bindIf(TallyNotifierContract::class, NullTallyNotifier::class);

        $this->app->bindIf(TallyCatalogBridgeContract::class, NullTallyCatalogBridge::class);
    }

    /**
     * Register route middleware aliases owned by the package.
     */
    protected function registerMiddlewareAliases(Router $router): void
    {
        $router->aliasMiddleware('tally.agent.auth', AuthenticateTallyAgent::class);
        $router->aliasMiddleware('tally.agent.hmac', VerifyTallyHmac::class);
        $router->aliasMiddleware('tally.agent.decompress', DecompressTallyPayload::class);
        $router->aliasMiddleware('tally.admin.locale', SetTallyAdminLocale::class);
        $router->aliasMiddleware('tally.company.permission', CheckCompanyPermission::class);
    }

    /**
     * Register package Blade directives for scoped Hinglish-safe translations.
     */
    protected function registerBladeDirectives(): void
    {
        Blade::directive('tallyLang', static function (string $expression): string {
            return "<?php echo e(tally_t({$expression})); ?>";
        });
    }

    /**
     * Register named rate limiters for pairing, sync API, and backup chunk uploads.
     */
    protected function registerRateLimiters(): void
    {
        RateLimiter::for('tally-pair', static function (Request $request): Limit {
            $limit = (int) config('tally-sync.rate_limits.pair_per_minute', 5);

            return Limit::perMinute($limit)->by((string) ($request->ip() ?? 'unknown'));
        });

        RateLimiter::for('tally-agent', static function (Request $request): Limit {
            $limit = (int) config('tally-sync.rate_limits.agent_per_minute', 120);

            return Limit::perMinute($limit)->by(self::resolveAgentRateLimitKey($request));
        });

        RateLimiter::for('tally-backup-chunk', static function (Request $request): Limit {
            $limit = (int) config('tally-sync.rate_limits.backup_chunk_per_minute', 240);

            return Limit::perMinute($limit)->by(self::resolveAgentRateLimitKey($request));
        });
    }

    /**
     * Register stateless Wire API v1.1 routes and scoped admin routes.
     */
    protected function registerRoutes(): void
    {
        Route::prefix('api/tally-sync/v1')
            ->middleware(['api', NoCacheMiddleware::class])
            ->group(__DIR__.'/../Routes/api.php');

        Route::prefix(trim((string) config('app.admin_url', 'admin'), '/').'/tally-sync')
            ->middleware(['web', 'admin', NoCacheMiddleware::class, SetTallyAdminLocale::class])
            ->group(__DIR__.'/../Routes/admin.php');
    }

    /**
     * Register all package Artisan maintenance and automation commands.
     */
    protected function registerCommands(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->commands([
            CheckHeartbeatsCommand::class,
            DispatchRemindersCommand::class,
            SendDailyDigestCommand::class,
            GenerateMonthlyReportCommand::class,
            PruneSyncLogsCommand::class,
            PruneBackupsCommand::class,
            ScheduleBackupsCommand::class,
            SeedDemoCompanyCommand::class,
            VerifyBackupsCommand::class,
        ]);
    }

    /**
     * Wire scheduled maintenance hooks when the console scheduler resolves.
     */
    protected function registerSchedules(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('tally-sync:check-heartbeats')
                ->everyFiveMinutes()
                ->withoutOverlapping();

            $schedule->command('tally-sync:dispatch-reminders')
                ->everyFifteenMinutes()
                ->withoutOverlapping();

            $schedule->command('tally-sync:send-daily-digest')
                ->dailyAt('20:30')
                ->timezone('Asia/Kolkata')
                ->withoutOverlapping();

            $schedule->command('tally-sync:generate-monthly-report')
                ->monthlyOn(1, '08:00')
                ->timezone('Asia/Kolkata')
                ->withoutOverlapping();

            $schedule->command('tally-sync:prune-logs')
                ->dailyAt('03:45')
                ->timezone('Asia/Kolkata')
                ->withoutOverlapping();

            $schedule->command('tally-sync:prune-backups')
                ->dailyAt('04:00')
                ->timezone('Asia/Kolkata')
                ->withoutOverlapping();

            $schedule->command('tally-sync:verify-backups')
                ->weeklyOn(0, '04:30')
                ->timezone('Asia/Kolkata')
                ->withoutOverlapping();

            $schedule->command('tally-sync:schedule-backups')
                ->hourly()
                ->withoutOverlapping();
        });
    }

    /**
     * Resolve a deterministic per-agent rate-limiting bucket key.
     */
    protected static function resolveAgentRateLimitKey(Request $request): string
    {
        $agent = $request->attributes->get('tally_agent');

        if ($agent instanceof TallyAgent) {
            return 'agent:'.$agent->id;
        }

        $bearer = $request->bearerToken();

        if (
            is_string($bearer)
            && $bearer !== ''
        ) {
            return 'token:'.hash('sha256', $bearer);
        }

        return 'ip:'.($request->ip() ?? 'unknown');
    }
}
