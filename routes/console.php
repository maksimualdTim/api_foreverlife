<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('bonuses:settle-period')->monthlyOn(8, '00:00')->timezone('Asia/Tashkent')->withoutOverlapping()->onOneServer();
Schedule::command('reports:sales daily')->dailyAt('00:00')->timezone('Asia/Tashkent')->withoutOverlapping()->onOneServer();
Schedule::command('reports:sales monthly')->monthlyOn(1, '00:05')->timezone('Asia/Tashkent')->withoutOverlapping()->onOneServer();
Schedule::command('outbox:process')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('miti:sync-videos')->everyTenMinutes()->withoutOverlapping()->onOneServer();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
