<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('email-outbox:dispatch')->everyMinute();
Schedule::command('email-outbox:recover')->everyMinute();
Schedule::command('employee-invitation-outbox:dispatch')->everyMinute();
Schedule::command('employee-invitation-outbox:recover')->everyMinute();
Schedule::command('attendance-photos:recover')->everyMinute();
