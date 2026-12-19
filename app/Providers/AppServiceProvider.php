<?php

namespace App\Providers;

use App\Services\Biodiversity\SourceRegistry;
use App\Services\Biodiversity\VpnSettings;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SourceRegistry::class);
        $this->app->scoped(VpnSettings::class);
    }

    public function boot(): void
    {
        // Intentionally empty.
    }
}
