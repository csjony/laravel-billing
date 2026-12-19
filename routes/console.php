<?php

use Illuminate\Support\Facades\Schedule;

// Run the scheduler every minute (cron or a worker); renewal itself runs every 15 minutes.
Schedule::command('billing:renew')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
