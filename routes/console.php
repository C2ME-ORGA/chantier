<?php

use App\Domains\Documents\Data\DocumentAlertLeasePolicy;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('documents:alerts:dispatch')
    ->dailyAt('08:00')
    ->withoutOverlapping(DocumentAlertLeasePolicy::SCHEDULER_OVERLAP_TTL_MINUTES)
    ->onOneServer();
