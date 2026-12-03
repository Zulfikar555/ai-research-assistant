<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Telegram bot (Fase 9): long polling, 'poll' mode only. In 'webhook'
// mode Telegram pushes updates to /telegram/webhook and getUpdates
// returns 409, so the poller is not scheduled at all. Needs
// `php artisan schedule:work` running (or a cron entry calling
// schedule:run every minute).
if (config('telegram.mode', 'poll') === 'poll') {
    Schedule::command('telegram:poll')->everyMinute()->withoutOverlapping();
}
