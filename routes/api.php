<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AddressAutocompleteController;
use App\Http\Controllers\AdminUserController;
use App\Http\Controllers\CollectionController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ExternalFetchJobController;
use App\Http\Controllers\ExternalFetchJobResultController;
use App\Http\Controllers\FauneFranceOccurrenceController;
use App\Http\Controllers\GeographicAreaController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\MonitoringRuleController;
use App\Http\Controllers\ObservationController;
use App\Http\Controllers\PanelFeedController;
use App\Http\Controllers\ScopedObservationController;
use App\Http\Controllers\SearchEstimateController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\TaxonController;
use App\Http\Controllers\VpnSettingsController;
use App\Http\Middleware\AccountSession;
use App\Http\Middleware\RequireAdministrator;
use App\Http\Middleware\RequirePermanentPassword;
use Illuminate\Support\Facades\Route;

Route::pattern('observation', '[0-9]{1,18}');
Route::pattern('user', '[0-9]{1,18}');

Route::middleware(['web', AccountSession::class])->group(function (): void {
    Route::get('/auth/session', [SessionController::class, 'show']);
    Route::post('/auth/login', [SessionController::class, 'login'])->middleware('throttle:login');
    Route::post('/auth/register', [SessionController::class, 'register'])->middleware('throttle:registration');

    Route::middleware('auth:web')->group(function (): void {
        Route::post('/auth/logout', [SessionController::class, 'logout']);
        Route::patch('/account/password', [AccountController::class, 'changePassword'])->middleware('throttle:account-password');
        Route::delete('/account/other-sessions', [AccountController::class, 'revokeOthers'])->middleware('throttle:account-password');

        Route::middleware(RequirePermanentPassword::class)->group(function (): void {
            Route::patch('/account', [AccountController::class, 'update']);

            Route::get('/dashboard', DashboardController::class);
            Route::get('/geographic-areas', GeographicAreaController::class);
            Route::get('/geocoding/addresses', AddressAutocompleteController::class);
            Route::get('/taxa/search', [TaxonController::class, 'search']);
            Route::get('/taxa/{taxon}', [TaxonController::class, 'show']);
            Route::post('/searches/estimate', SearchEstimateController::class);
            Route::get('/imports', [ImportController::class, 'index']);
            Route::post('/imports', [ImportController::class, 'store']);
            Route::get('/imports/{import}', [ImportController::class, 'show']);
            Route::patch('/imports/{import}/cancel', [ImportController::class, 'cancel']);
            Route::apiResource('/observations', ObservationController::class)->only(['index', 'show']);
            Route::get('/collections/{collection}/observations', [ScopedObservationController::class, 'collection']);
            Route::get('/collections/{collection}/observations/map', [ScopedObservationController::class, 'collectionMap']);
            Route::apiResource('/collections', CollectionController::class)->only(['index', 'store', 'show', 'destroy']);
            Route::get('/monitoring/{monitoring}/observations', [ScopedObservationController::class, 'monitoring']);
            Route::get('/monitoring/{monitoring}/observations/map', [ScopedObservationController::class, 'monitoringMap']);
            Route::post('/monitoring/{monitoring}/sync', [MonitoringRuleController::class, 'sync']);
            Route::apiResource('/monitoring', MonitoringRuleController::class)->parameters(['monitoring' => 'monitoring']);
            Route::get('/panels/feed', PanelFeedController::class);

            Route::prefix('/admin')->middleware(RequireAdministrator::class)->group(function (): void {
                Route::get('/vpn', [VpnSettingsController::class, 'show']);
                Route::patch('/vpn', [VpnSettingsController::class, 'update']);
                Route::post('/vpn/test', [VpnSettingsController::class, 'test']);
                Route::apiResource('/users', AdminUserController::class)->except('show');
                Route::post('/users/{user}/password', [AdminUserController::class, 'resetPassword']);
                Route::delete('/users/{user}/sessions', [AdminUserController::class, 'revoke']);
            });
        });
    });
});

Route::post('/biodiversity/faune-france/occurrences', FauneFranceOccurrenceController::class);

Route::prefix('/bot')->middleware('faune-france.bot')->group(function (): void {
    Route::get('/jobs/next', [ExternalFetchJobController::class, 'next']);
    Route::post('/jobs/{job}/claim', [ExternalFetchJobController::class, 'claim']);
    Route::post('/jobs/{job}/results', ExternalFetchJobResultController::class);
    Route::post('/jobs/{job}/complete', [ExternalFetchJobController::class, 'complete']);
    Route::post('/jobs/{job}/fail', [ExternalFetchJobController::class, 'fail']);
    Route::post('/heartbeat', [ExternalFetchJobController::class, 'heartbeat']);
});
