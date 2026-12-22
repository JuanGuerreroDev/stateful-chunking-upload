<?php

declare(strict_types=1);

namespace Juanoecr\StatefulChunkingUpload\Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Juanoecr\StatefulChunkingUpload\Facades\StatefulChunking;
use Juanoecr\StatefulChunkingUpload\Tests\TestCase;

/**
 * The setup `StatefulChunking::routes()` is meant for: auto-registration off, the five
 * endpoints mounted in the consumer's own group.
 *
 * Calling the helper does not remove the auto-registered `/api/chunks` copy, so the
 * consumer has to turn it off. The limiters used to be registered only next to that copy,
 * which made `rate_limiting => true` fail in this exact setup and pushed consumers to
 * re-enable the public routes to get throttling back.
 */
class RoutesHelperRegistrationTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('stateful-chunking-upload.routes.enabled', false);
        $app['config']->set('stateful-chunking-upload.rate_limits.enabled', true);
    }

    protected function defineRoutes($router): void
    {
        $router->middleware('api')->prefix('admin/media')->name('media.chunks.')->group(function () {
            StatefulChunking::routes(['rate_limiting' => true]);
        });
    }

    public function test_disabling_auto_registration_leaves_only_the_mounted_routes(): void
    {
        $this->postJson('/api/chunks/initiate', [])->assertNotFound();

        $this->postJson('/admin/media/initiate', [])->assertUnprocessable();

        foreach (['initiate', 'upload', 'status', 'complete', 'cancel'] as $op) {
            $this->assertTrue(Route::has("media.chunks.{$op}"), "media.chunks.{$op} must be registered.");
        }
    }

    public function test_mounted_routes_are_throttled_with_auto_registration_disabled(): void
    {
        Config::set('stateful-chunking-upload.rate_limits.initiate', 2);

        $this->postJson('/admin/media/initiate', [])->assertUnprocessable();
        $this->postJson('/admin/media/initiate', [])->assertUnprocessable();

        $this->postJson('/admin/media/initiate', [])->assertTooManyRequests();
    }

    /**
     * Mounted routes always carry the throttle middleware, so the flag has to be honoured
     * by the limiters themselves: lifted limits, not missing limiters (which would be a 500).
     */
    public function test_disabling_rate_limits_lifts_every_mounted_limit(): void
    {
        Config::set('stateful-chunking-upload.rate_limits.enabled', false);

        $sessionId = (string) Str::uuid();

        $requests = [
            'initiate' => ['POST', '/admin/media/initiate', 422],
            'upload' => ['POST', '/admin/media/upload', 422],
            'status' => ['GET', "/admin/media/status/{$sessionId}", 404],
            'complete' => ['POST', '/admin/media/complete', 422],
            'cancel' => ['DELETE', "/admin/media/cancel/{$sessionId}", 200],
        ];

        foreach ($requests as $operation => [$method, $uri, $expected]) {
            Config::set("stateful-chunking-upload.rate_limits.{$operation}", 1);

            foreach (range(1, 3) as $attempt) {
                $this->assertSame(
                    $expected,
                    $this->json($method, $uri)->getStatusCode(),
                    "{$operation} attempt {$attempt} must not be throttled."
                );
            }
        }
    }

    public function test_every_mounted_operation_is_throttled_by_its_own_limit(): void
    {
        $sessionId = (string) Str::uuid();

        $requests = [
            'initiate' => ['POST', '/admin/media/initiate'],
            'upload' => ['POST', '/admin/media/upload'],
            'status' => ['GET', "/admin/media/status/{$sessionId}"],
            'complete' => ['POST', '/admin/media/complete'],
            'cancel' => ['DELETE', "/admin/media/cancel/{$sessionId}"],
        ];

        foreach ($requests as $operation => [$method, $uri]) {
            Config::set("stateful-chunking-upload.rate_limits.{$operation}", 1);

            $this->assertNotSame(429, $this->json($method, $uri)->getStatusCode(), "{$operation} first attempt.");
            $this->assertSame(429, $this->json($method, $uri)->getStatusCode(), "{$operation} second attempt.");
        }
    }
}
