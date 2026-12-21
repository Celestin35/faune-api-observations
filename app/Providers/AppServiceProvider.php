<?php

namespace App\Providers;

use App\Services\Biodiversity\SourceRegistry;
use App\Services\Biodiversity\VpnSettings;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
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
        RateLimiter::for('login', function (Request $request): array {
            $username = $request->input('username');
            $key = is_string($username) ? strtolower(trim(substr($username, 0, 100))) : '';

            return [
                Limit::perMinute(15)->by((string) $request->ip()),
                Limit::perMinute(5)->by($request->ip().'|'.$key),
                Limit::perHour(25)->by('account:'.$key),
            ];
        });
        RateLimiter::for('registration', fn (Request $request) => Limit::perMinute(3)->by((string) $request->ip()));
        RateLimiter::for('account-password', fn (Request $request) => Limit::perMinute(5)->by((string) $request->user()->id));

        Event::listen(function (RequestHandled $event): void {
            if ($event->request->is('api/*')) {
                $event->response->headers->set('Cache-Control', 'private, no-store');
            }
        });
    }
}
