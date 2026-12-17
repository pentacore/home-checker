<?php

declare(strict_types=1);

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function (): void {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// A month opens by itself in the small hours; it can also be opened by hand.
Schedule::command('homechecker:open-months')->dailyAt('02:30')->onOneServer();
