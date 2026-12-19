<?php

use App\Jobs\SyncOnlineSession;
use App\Models\OnlineSession;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(function (): void {
    OnlineSession::query()
        ->where('starts_at', '<=', now()->addDay())->where('ends_at', '>=', now()->subDays(7))
        ->each(fn ($session) => SyncOnlineSession::dispatch($session->id));
})->everyFiveMinutes()->name('zoom.sync')->withoutOverlapping();
