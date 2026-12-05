<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Finance housekeeping: expire open payments, retry refunds, release expired offline budgets.
Schedule::command('eventos:finance:maintain')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('eventos:finance:maintain --reconcile')->dailyAt('04:30')->withoutOverlapping();

// SaaS: end expired trials and record yesterday's usage per customer (docs/SAAS.md).
Schedule::command('eventos:billing:expire-trials')->hourly()->withoutOverlapping();
Schedule::command('eventos:usage:snapshot')->dailyAt('00:20')->withoutOverlapping();

// Operations: proves the scheduler runs (a stale heartbeat makes /health fail, docs/OPERATIONS.md).
Schedule::command('eventos:ops:heartbeat scheduler')->everyMinute();

// GDPR retention (docs/GDPR.md §3): personal data that is no longer needed.
Schedule::command('eventos:privacy:prune')->dailyAt('03:40')->withoutOverlapping();
