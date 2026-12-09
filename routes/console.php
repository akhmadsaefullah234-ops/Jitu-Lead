<?php

use App\Jobs\QueueCanary;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('followups:run')->everyFiveMinutes()->withoutOverlapping();
// Form welcomes: each has its own delayed job; this catches any whose job was lost or that waited for 05:00.
Schedule::command('welcome:send')->everyMinute()->withoutOverlapping();
Schedule::command('shipping:notices')->everyMinute()->withoutOverlapping();
Schedule::command('shipping:parcel-follow-ups')->everyTenMinutes()->withoutOverlapping();
Schedule::command('shipping:track')->everyTwoHours()->withoutOverlapping();
// Print runs are kept 30 days to download again, each parcel's label 90 days (config/carriers.php).
Schedule::command('shipping:labels-prune')->hourly()->withoutOverlapping();
// "Resi otomatis": leads whose wait is over are booked; each agency's admins get a morning summary.
Schedule::command('shipping:auto-resi')->everyMinute()->withoutOverlapping();
// Parcels still waiting for a tracking number are matched with Everpro's order list again (its TRD… order numbers).
Schedule::command('shipping:fix-everpro-orders --waiting --apply')->everyTenMinutes()->withoutOverlapping();
// "Menunggu saldo": the balance is read and the parcels it now covers are sent again (no second order).
Schedule::command('shipping:balance-wait')->everyTenMinutes()->withoutOverlapping();
// Daily/weekly/monthly reports to owners and admins at the time each agency (or person) picked, in its time zone.
Schedule::command('reports:daily')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('leads:reassign')->everyFiveMinutes()->withoutOverlapping();
// Shops: delivered, silent and unpaid leads move by themselves (Pengaturan > Otomatisasi tahap).
Schedule::command('stages:automate')->hourly()->withoutOverlapping();
// Store affiliates (Prompt AY): commissions approved after delivery + holding days, void on cancel/failed delivery/return.
Schedule::command('affiliates:settle')->hourlyAt(20)->withoutOverlapping();
// Affiliate offer to buyers whose parcel arrived (Prompt BA): one message per run, Mon-Sat 08-20 agency time, off by default.
Schedule::command('affiliates:offer-buyers')->everyFiveMinutes()->withoutOverlapping();
// Kesehatan AI: property agencies with "Uji otomatis" are evaluated after a knowledge change and every night.
Schedule::command('ai:health')->everyFifteenMinutes()->withoutOverlapping()->runInBackground();
Schedule::command('plan:check')->dailyAt('01:00')->withoutOverlapping();
// After plan:check, so trials that just ended are already read-only.
Schedule::command('trial-emails:send')->dailyAt('09:00')->timezone('Asia/Jakarta')->withoutOverlapping();
// Promo campaigns start at the hour the owner picks, so they are checked often; the daily cap is shared with the trial emails.
Schedule::command('campaigns:send')->everyTenMinutes()->withoutOverlapping();
// Backups (docs/deploy.md): the nightly full run, the database on its own every few hours, and an hourly check that a
// valid dump is not older than BACKUP_STALE_HOURS.
Schedule::command('backup:run')->dailyAt('02:00')->timezone('Asia/Jakarta')->withoutOverlapping();
Schedule::command('backup:database')->cron(sprintf('0 */%d * * *', max(1, min(24, (int) config('jitu.backup.database.every_hours', 6)))))
    ->timezone('Asia/Jakarta')->withoutOverlapping();
Schedule::command('backup:monitor')->hourlyAt(30)->withoutOverlapping();
// QR gateway numbers: admins are emailed when one has been down 5 minutes, and when it is back (App\WhatsApp\ChannelAlerts).
Schedule::command('whatsapp:watch')->everyFiveMinutes()->withoutOverlapping();
// WhatsApp Business labels waiting for the label to exist on the account (tried for 7 days).
Schedule::command('whatsapp:labels-retry')->everyTenMinutes()->withoutOverlapping();
// Operator heartbeat (docs/ops-monitoring.md): the canary proves the queue worker runs; ops:heartbeat pings the outside
// monitor only while every check passes. In the background, so a slow monitor never holds up the other commands.
Schedule::job(new QueueCanary)->everyMinute()->name('ops-queue-canary')->skip(fn () => app()->environment('local', 'testing'));
Schedule::command('ops:heartbeat')->everyMinute()->withoutOverlapping()->runInBackground();
