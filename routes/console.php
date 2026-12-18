<?php

use App\Actions\Kinetik\AlertKipTokenExpiryAction;
use App\Actions\Kinetik\CreatePlansFromRtlAction;
use App\Actions\Kinetik\PushDuePlansAction;
use App\Actions\Kinetik\RemindWeeklyPlansAction;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Kinetik: pull kipApp activities daily at 05:00 (Probis item 5)
Schedule::command('kinetik:sync-kip-activities')->dailyAt('05:00');

// Kinetik: mirror kipApp structure (teams/projects/members) daily at 04:30
Schedule::command('kinetik:sync-kip-structure')->dailyAt('04:30');

// Kinetik: keep only BPS Provinsi Sulawesi Tengah staff, after the structure sync
Schedule::command('kinetik:verify-office --apply')->dailyAt('04:40');

// Kinetik: enrich RK with team + parsed IKI targets daily at 04:45
Schedule::command('kinetik:sync-kip-plans')->dailyAt('04:45');

// Every member syncs their own data with their own kipApp token, through the queue. A member whose login ran
// out waits until they sign in again. BPS SSO being down is retried every 30 minutes.
Schedule::command('kinetik:sync-members')->dailyAt('05:20');
Schedule::command('kinetik:sync-members --retry-sso')->everyThirtyMinutes();

// Each deploy leaves its zip in the app folder; the hosting disk quota ran out on 2026-12-17.
Schedule::command('kinetik:prune-release-zips')->dailyAt('03:00');

// The queue has no always-on worker on this hosting. The scheduler runs it and stops when it is empty.
Schedule::command('queue:work --stop-when-empty --max-time=240 --tries=1')->everyFiveMinutes()->withoutOverlapping(10);

// Where every SKP stands in kipApp, for the atasan's approval page. A member's own send updates its row at once.
Schedule::command('kinetik:sync-skp-statuses')->dailyAt('05:15');

// A current Mozilla CA bundle for outgoing HTTPS. The old file stays if the download or its checksum fails.
Schedule::command('kinetik:update-ca-bundle')->monthlyOn(1, '03:00');

// Angka Kredit: golongan and SKP predikat change a few times a year. About
// three kipApp calls per employee, so once a week is enough.
Schedule::command('kinetik:sync-careers')->weeklyOn(1, '05:30');

// Warn the admins before the kipApp token expires. The CheckKipTokenExpiry
// middleware does the same on page use, for servers without cron.
Schedule::call(fn () => app(AlertKipTokenExpiryAction::class)->execute())
    ->name('kinetik:alert-kip-token')
    ->everyTenMinutes();

// Monday 09:00 WITA: remind members without a plan for the week, and their PJ.
Schedule::call(fn () => app(RemindWeeklyPlansAction::class)->execute())
    ->name('kinetik:remind-plans')
    ->weeklyOn(1, '09:00');

// The 2nd of each month, 09:00 WITA: remind members whose kegiatan of last month still lack a target or capaian, and their PJ.
Schedule::command('kinetik:remind-capaian')->name('kinetik:remind-capaian')->monthlyOn(2, '09:00');

// New quarter: the RTL of the locked quarterly recap become plan items.
// Runs daily and creates each plan once, so a recap locked late is still picked up.
Schedule::call(fn () => app(CreatePlansFromRtlAction::class)->execute())
    ->name('kinetik:rtl-to-plans')
    ->dailyAt('06:00');

// Push plans whose start date has come to kipApp. Runs hourly in working hours,
// so a failed push is retried until the plan's end date.
Schedule::call(fn () => app(PushDuePlansAction::class)->execute())
    ->name('kinetik:push-plans')
    ->hourly()
    ->between('05:10', '18:10');
