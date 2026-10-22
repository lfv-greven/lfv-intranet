<?php

use App\Console\Commands\Mattermost\SyncVereinsfliegerUsers;
use App\Console\Commands\TrainingFund\CalculateTrainingFundReports;
use App\Console\Commands\Vf\CheckMotortimes;
use App\Jobs\Vf\RefreshFuelPrices;
use Illuminate\Support\Facades\Schedule;

Schedule::command('model:prune')->dailyAt('06:00');

Schedule::job(RefreshFuelPrices::class)
    ->onOneServer()
    ->everySixHours();

Schedule::command(CheckMotortimes::class)
    ->between('08:00', '22:00')
    ->onOneServer()
    ->hourly();

Schedule::command(SyncVereinsfliegerUsers::class)
    ->onOneServer()
    ->twiceDaily();

Schedule::command(CalculateTrainingFundReports::class)
    ->onOneServer()
    ->monthlyOn(1, '07:00');
