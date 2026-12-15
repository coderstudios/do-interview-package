<?php

namespace Workbench\App\Providers;

use CoderStudios\DoInterview\Contracts\SessionGate;
use CoderStudios\DoInterview\Sessions\DevelopmentGate;
use Illuminate\Support\ServiceProvider;

/**
 * Local development only: the bare app that `composer serve` runs (see testbench.yaml). A host
 * never gets this. It binds the development gate, which lets the local test user have an
 * interview; without a gate the package refuses everyone.
 */
final class WorkbenchServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(SessionGate::class, DevelopmentGate::class);
    }
}
