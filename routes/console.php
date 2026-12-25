<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// Step and Hamkor bonuses on the 1st, 8th, 16th and 24th; the gift bonus is added on the 8th.
Schedule::command('bonuses:settle')->cron('0 0 1,8,16,24 * *')->timezone('Asia/Tashkent')->withoutOverlapping()->onOneServer();
// The pool bonus depends on the whole network, so its forecast is not refreshed with each purchase like the other bonuses.
Schedule::command('bonuses:refresh-pool')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('reports:sales daily')->dailyAt('00:00')->timezone('Asia/Tashkent')->withoutOverlapping()->onOneServer();
Schedule::command('reports:sales monthly')->monthlyOn(1, '00:05')->timezone('Asia/Tashkent')->withoutOverlapping()->onOneServer();
Schedule::command('outbox:process')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('miti:sync-videos')->everyTenMinutes()->withoutOverlapping()->onOneServer();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
