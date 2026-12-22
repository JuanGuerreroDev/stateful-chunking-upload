<?php

declare(strict_types=1);

namespace Juanoecr\StatefulChunkingUpload\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Juanoecr\StatefulChunkingUpload\Console\Commands\ClearStaleSessionsCommand;
use Juanoecr\StatefulChunkingUpload\Core\Contracts\FileStorageInterface;
use Juanoecr\StatefulChunkingUpload\Core\Contracts\StateRepositoryInterface;
use Juanoecr\StatefulChunkingUpload\Core\Services\StatefulChunkingService;
use Juanoecr\StatefulChunkingUpload\Modules\Chunking\Domain\Events\ChunkSessionExpired;
use Juanoecr\StatefulChunkingUpload\Modules\Chunking\Infrastructure\Http\Contracts\ResolvesCallerIdentity;
use Juanoecr\StatefulChunkingUpload\Modules\Chunking\Infrastructure\Http\RequestCallerIdentity;
use Juanoecr\StatefulChunkingUpload\Modules\Chunking\Infrastructure\Listeners\PurgeExpiredSessionChunks;
use Juanoecr\StatefulChunkingUpload\Modules\Chunking\Infrastructure\Repositories\CacheStateRepository;
use Juanoecr\StatefulChunkingUpload\Modules\Chunking\Infrastructure\Storage\LocalStorageAdapter;

final class StatefulChunkingServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__.'/../../config/stateful-chunking-upload.php',
            'stateful-chunking-upload'
        );

        $this->app->bind(StateRepositoryInterface::class, CacheStateRepository::class);
        $this->app->bind(FileStorageInterface::class, LocalStorageAdapter::class);
        // Identity is an extension point: a multi-tenant or API-key deployment rebinds
        // this and both the ownership check and the rate-limit bucket follow.
        $this->app->bind(ResolvesCallerIdentity::class, RequestCallerIdentity::class);

        $this->app->singleton(
            StatefulChunkingService::class,
            fn () => new StatefulChunkingService
        );
        $this->app->alias(
            StatefulChunkingService::class,
            'stateful-chunking-upload.service'
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Expiry is detected lazily, on read, by whichever request happens to touch a
        // dead session. Wiring the purge here means that request also frees the disk,
        // instead of leaving it for a sweep that may be hours away or unscheduled.
        Event::listen(ChunkSessionExpired::class, PurgeExpiredSessionChunks::class);

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../../config/stateful-chunking-upload.php' => config_path('stateful-chunking-upload.php'),
            ], 'stateful-chunking-upload-config');

            $this->commands([
                ClearStaleSessionsCommand::class,
            ]);
        }

        // Limiters are registered even with auto-registration off. A consumer mounting the
        // routes through StatefulChunking::routes() has to set routes.enabled=false to drop
        // the public /api/chunks copy, and their throttle must not depend on keeping it.
        $this->configureRateLimiting();

        if (config('stateful-chunking-upload.routes.enabled', true)) {
            $this->loadRoutesFrom(__DIR__.'/../../routes/api.php');
        }
    }

    /**
     * Configure rate limiting for the chunking API endpoints.
     */
    protected function configureRateLimiting(): void
    {
        // Resolved from the container per request, not captured at boot, so a consumer
        // that rebinds ResolvesCallerIdentity changes the rate-limit buckets too — not
        // only session ownership. One answer to "who is calling?", for both readers.
        $resolveKey = static fn (Request $request): string => app(ResolvesCallerIdentity::class)->resolve($request);

        $getConfigLimit = static function (string $key, int $default): int {
            $val = config("stateful-chunking-upload.rate_limits.{$key}", $default);

            return is_numeric($val) ? (int) $val : $default;
        };

        // rate_limits.enabled=false lifts the limits; it does not remove the limiters.
        // Routes mounted with `rate_limiting => true` always carry the throttle middleware,
        // and a throttle naming an unregistered limiter fails with a 500.
        $defaults = ['initiate' => 10, 'upload' => 120, 'status' => 60, 'complete' => 20, 'cancel' => 20];

        foreach ($defaults as $operation => $default) {
            RateLimiter::for(
                "stateful-chunking-upload.{$operation}",
                static fn (Request $request): Limit => config('stateful-chunking-upload.rate_limits.enabled', true)
                    ? Limit::perMinute($getConfigLimit($operation, $default))->by($resolveKey($request))
                    : Limit::none()
            );
        }
    }
}
