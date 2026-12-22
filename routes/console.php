<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('trash:purge')->daily();
Schedule::command('subscriptions:charge-due')->hourly()->withoutOverlapping();
Schedule::command('subscriptions:reconcile-pending')->everyFifteenMinutes()->withoutOverlapping();
Schedule::call(fn () => \App\Models\AuthLog::where('created_at', '<', now()->subDays(180))->delete())->weekly()->name('auth-logs:prune');
