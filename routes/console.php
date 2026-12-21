<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Schedule::command('biodiversity:sync-due-monitoring')->everyMinute()->withoutOverlapping();
Schedule::command('biodiversity:enrich-observation-geography')->everyMinute()->withoutOverlapping();
Schedule::command('biodiversity:prune-monitoring-history')->dailyAt('03:15')->withoutOverlapping();
Schedule::command('biodiversity:cleanup')->dailyAt('03:30')->withoutOverlapping();

Schedule::call(fn () => DB::table('account_rate_limits')->where('expiration', '<=', now()->timestamp)->delete())
    ->name('prune-account-rate-limits')->hourly();
