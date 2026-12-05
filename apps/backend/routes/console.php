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
