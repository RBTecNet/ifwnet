<?php

use Illuminate\Support\Facades\Schedule;

if (config('fiscal.nsu_schedule')) {
    Schedule::command('fiscal:sincronizar-nsu')->hourly()->withoutOverlapping();
}
Schedule::command('sanctum:prune-expired --hours=24')->daily();
