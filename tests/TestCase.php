<?php

namespace CoderStudios\DoInterview\Tests;

use CoderStudios\DoInterview\Contracts\SessionGate;
use CoderStudios\DoInterview\DoInterviewServiceProvider;
use CoderStudios\DoInterview\Sessions\DevelopmentGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    /** Tests that need the spike switched off set this, then call refreshApplication(). */
    public static bool $spikeEnabled = true;

    /**
     * The spike's route middleware. Tests that let a guest in set this to ['web'], then call
     * refreshApplication().
     *
     * @var list<string>
     */
    public static array $spikeMiddleware = ['web', 'auth'];

    /**
     * The pipeline routes' middleware. Tests that take the login away set this to ['web'], then
     * call refreshApplication().
     *
     * @var list<string>
     */
    public static array $routesMiddleware = ['web', 'auth'];

    /** Whether the pipeline routes are registered. A host switches them on; the tests have them on. */
    public static bool $routesEnabled = true;

    /**
     * The gate the tests run behind: one that lets everyone in, as a host's would for a person
     * with credit. A test of the package's own default sets this to null, then calls
     * refreshApplication().
     *
     * @var class-string<SessionGate>|null
     */
    public static ?string $gate = DevelopmentGate::class;

    protected function setUp(): void
    {
        parent::setUp();

        // No test may reach a real provider: a request that isn't faked fails the test.
        Http::preventStrayRequests();
    }

    protected function getPackageProviders($app): array
    {
        return [DoInterviewServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $app['config']->set('do-interview.spike.enabled', static::$spikeEnabled);
        $app['config']->set('do-interview.spike.middleware', static::$spikeMiddleware);
        $app['config']->set('do-interview.routes.enabled', static::$routesEnabled);
        $app['config']->set('do-interview.routes.middleware', static::$routesMiddleware);
        // The package's migrations run on in-memory SQLite.
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
        $app['config']->set('do-interview.providers.openai-live.api_key', 'sk-test-not-a-real-key');

        if (static::$gate !== null) {
            $app->bind(SessionGate::class, static::$gate);
        }
    }
}
