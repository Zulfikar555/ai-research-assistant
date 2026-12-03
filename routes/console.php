<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Telegram bot (Fase 9): long polling. The VM has no public ports, so
// the webhook cannot reach it. Needs `php artisan schedule:work`
// running (or a cron entry calling schedule:run every minute).
Schedule::command('telegram:poll')->everyMinute()->withoutOverlapping();
