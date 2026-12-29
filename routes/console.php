<?php

use App\Services\NewsFeedService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(fn () => \App\Support\WeeklyRentCharge::capturePortfolio())
    ->hourly()->name('accommodation-weekly-rent-charges')->withoutOverlapping();

// Warm the NZ migration news cache hourly so visitors never trigger the
// HTTP fetch on the critical render path. Cache key + TTL are managed by
// the service itself.
Schedule::call(fn () => (new NewsFeedService)->refresh())
    ->hourly()
    ->name('news-feed-refresh')
    ->withoutOverlapping();

// Fire any bulk-email campaign whose scheduled time has arrived.
Schedule::command('campaigns:dispatch-due')
    ->everyMinute()
    ->name('dispatch-due-campaigns')
    ->withoutOverlapping();

Schedule::command('campaigns:sync-email-delivery')
    ->everyTenMinutes()
    ->name('sync-bulk-mail-delivery')
    ->withoutOverlapping();

// Fire any scheduled event email whose time has arrived.
Schedule::command('events:dispatch-due-emails')
    ->everyMinute()
    ->name('dispatch-due-event-emails')
    ->withoutOverlapping();

// Fire any due booking reminder (booking_confirmation_2..5).
Schedule::command('bookings:dispatch-due-reminders')
    ->everyMinute()
    ->name('dispatch-due-booking-reminders')
    ->withoutOverlapping();

// Pull inbound email replies from the monitored mailbox into the system.
Schedule::command('email:sync-replies')
    ->everyFiveMinutes()
    ->name('sync-email-replies')
    ->withoutOverlapping();

// Warn advisers + admins before an IAA licence lapses (Build 12 §2). Daily,
// mid-morning NZ time so the email lands during the working day; exact-day
// threshold matching means once-daily sends each warning once.
Schedule::command('immigration:licence-expiry-check')
    ->dailyAt('09:00')
    ->timezone('Pacific/Auckland')
    ->name('immigration-licence-expiry-check')
    ->withoutOverlapping();

// Nightly case-findings sweep (Build 12 phase 3) so time-based rules (idle
// cases, unanswered document requests, passport expiry) refresh even on
// untouched cases. Runs before the working day; per-case work is queued.
Schedule::command('immigration:evaluate-findings')
    ->dailyAt('04:30')
    ->timezone('Pacific/Auckland')
    ->name('immigration-evaluate-findings')
    ->withoutOverlapping();

// Time-based email automations (cold leads, expired packs, overdue invoices).
// Mid-morning NZ so any client emails land during the working day; the one-day
// windows in the command dedupe so each case fires once.
Schedule::command('email:automation-sweep')
    ->dailyAt('09:30')
    ->timezone('Pacific/Auckland')
    ->name('email-automation-sweep')
    ->withoutOverlapping();

// Pull Google Business Profile reviews into the moderation queue (source=google,
// unpublished until a teammate approves). Reviews change slowly, so once daily is
// plenty; the upsert is idempotent by external_id. No-ops safely when the
// GOOGLE_BUSINESS_* env vars aren't set.
Schedule::command('google:sync-reviews')
    ->dailyAt('05:00')
    ->timezone('Pacific/Auckland')
    ->name('google-sync-reviews')
    ->withoutOverlapping();

// Daily "you have overdue tasks" digest — emails each staff member the tasks
// assigned to them that are past due and still open (ClickUp-style). Early NZ
// morning so it's waiting at the start of the working day; the mails are queued.
Schedule::command('tasks:overdue-digest')
    ->dailyAt('07:30')
    ->timezone('Pacific/Auckland')
    ->name('tasks-overdue-digest')
    ->withoutOverlapping();

Schedule::command('personal-calendar:remind')
    ->dailyAt('08:00')
    ->timezone(\App\Models\PersonalCalendarTask::TIMEZONE)
    ->withoutOverlapping();

Schedule::command('refunds:dispatch-alerts')->everyMinute()->withoutOverlapping();

Schedule::command('hr:dispatch-notifications')->everyMinute()->withoutOverlapping();

Schedule::command('hr:auto-clock-out')->everyMinute()->withoutOverlapping();

Schedule::command('hr:notify-due-work')->hourly()->withoutOverlapping();

Schedule::command('hr:expire-exports')->hourly()->withoutOverlapping();

Schedule::command('tickets:archive')->dailyAt('02:00')->timezone('Asia/Manila')->withoutOverlapping();

Schedule::command('education:dispatch-registration-outreach')->everyMinute()->withoutOverlapping();

Artisan::command('education:sync-event-email', function (\App\Services\Ghl\EducationEventEmailSync $sync) {
    $sync->run();
})->purpose('Sync confirmed Education event email subscriptions and stage exits to HighLevel');

Schedule::command('education:sync-event-email')->everyMinute()->withoutOverlapping(5);

\Illuminate\Support\Facades\Schedule::command('education:dispatch-rsvps')->everyMinute()->withoutOverlapping();

// Chase onboarding deadlines: remind clients who haven't signed the agreement
// within the sign-by window, then haven't chosen a payment option within the
// choose-by window. Once-per-window markers dedupe, so once daily is enough.
Schedule::command('immigration:onboarding-reminders')
    ->dailyAt('09:45')
    ->timezone('Pacific/Auckland')
    ->name('immigration-onboarding-reminders')
    ->withoutOverlapping();

Schedule::command('editorial:dispatch-social')->everyMinute()->withoutOverlapping(5);

Schedule::command('accommodation:send-move-out-emails')
    ->dailyAt('09:00')
    ->timezone('Pacific/Auckland')
    ->withoutOverlapping();


Schedule::command('education:course-completion-reminders')
    ->dailyAt('09:00')
    ->timezone('Pacific/Auckland')
    ->withoutOverlapping();


Schedule::call(\App\Services\Accommodation\PreTenancyDocuments::pruneExpiredUploads(...))
    ->name('accommodation:prune-pre-tenancy-uploads')->daily()->withoutOverlapping();
