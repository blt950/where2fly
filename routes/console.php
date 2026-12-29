<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schedule;

// Session GC lottery is disabled (config/session.php) so visitors never pay
// for the sweep — expired session files are cleaned up here instead.
Schedule::call(function () {
    $cutoff = now()->subMinutes(config('session.lifetime'))->getTimestamp();
    foreach (File::files(config('session.files')) as $file) {
        if ($file->getMTime() < $cutoff) {
            File::delete($file->getPathname());
        }
    }
})->name('session-gc')->hourlyAt(50);

// Update METARs, TAFs, events, online controllers and calculate new scores.
Schedule::command('update:data')->hourlyAt(5)->sentryMonitor();
Schedule::command('update:data')->hourlyAt(35)->sentryMonitor();

// Fetch flights
Schedule::command('fetch:flights')->everyThirtyMinutes()->sentryMonitor();

// Update if airlines have flights
Schedule::command('calc:flights')->daily()->sentryMonitor();

// Fetch Github Issues cache
Schedule::command('fetch:github')->everyTenMinutes()->sentryMonitor();

// Fetch new and updated sceneries from the providers with a catalogue (--days=3650, a full resync, is run by hand)
Schedule::command('fetch:scenery-updates')->dailyAt('03:15')->sentryMonitor();

// Cleanup sceneries without attached simulators
Schedule::command('cleanup:sceneries')->daily()->sentryMonitor();

// Backups
Schedule::command('backup:clean')->daily()->at('01:00')->sentryMonitor();
Schedule::command('backup:run')->daily()->at('01:30')->sentryMonitor();

// Delete users who haven't verified their email address
Schedule::command('account:clear-unverified')->daily()->sentryMonitor();

// Clear expired password reset tokens
Schedule::command('auth:clear-resets')->everyFifteenMinutes()->sentryMonitor();

// Clear expired efbX sign-in codes and unused tokens
Schedule::command('cleanup:efbx-tokens')->daily()->sentryMonitor();

// Fetch new disposable domains
Schedule::command('disposable:update')->daily()->sentryMonitor();
