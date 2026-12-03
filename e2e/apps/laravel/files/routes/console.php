<?php

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Schedule::call(fn () => Log::info('e2e scheduled task ran'))
    ->everyMinute()
    ->name('e2e-task')
    ->tasalioMonitor(env('E2E_HEARTBEAT'));
