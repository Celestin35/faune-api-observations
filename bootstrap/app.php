<?php

use App\Http\Middleware\AccountSession;
use App\Http\Middleware\EnsureFauneFranceBotToken;
use App\Http\Middleware\RequireAdministrator;
use App\Http\Middleware\RequirePermanentPassword;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands([
        __DIR__.'/../app/Console/Commands',
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn () => null);
        $middleware->trustProxies(at: '*', headers: Request::HEADER_X_FORWARDED_FOR);
        $middleware->prependToPriorityList(AuthenticatesRequests::class, AccountSession::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, RequirePermanentPassword::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, RequireAdministrator::class);
        $middleware->alias([
            'faune-france.bot' => EnsureFauneFranceBotToken::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
    })->create();
