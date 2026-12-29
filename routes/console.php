<?php

use App\Jobs\AutoDispatchDeliveriesJob;
use Illuminate\Support\Facades\Schedule;

Schedule::job(AutoDispatchDeliveriesJob::class)->everySecond()->onOneServer();
