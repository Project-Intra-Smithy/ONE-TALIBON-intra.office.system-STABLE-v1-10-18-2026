<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('about:portal', function (): void {
    $this->info('Talibon Intra-Office Portal');
});

Schedule::command('work-requests:send-due-reminders')
    ->hourly()
    ->timezone((string) config('app.timezone', 'Asia/Manila'))
    ->withoutOverlapping();

Schedule::command('work-requests:reconcile-calendar-projections')
    ->everyFifteenMinutes()
    ->timezone((string) config('app.timezone', 'Asia/Manila'))
    ->withoutOverlapping();
