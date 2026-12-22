<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
| Retention of visitor conversations: every day it reports and removes what has passed each company's retention date.
| The report is appended to storage/logs/assistant-retention.log, which in production is a persistent volume, so it
| survives container replacement. With config assistant.retention_deletion_enabled off it only reports.
*/
Schedule::command('assistant:purge', config('assistant.retention_deletion_enabled') ? ['--execute'] : [])
    ->dailyAt('06:30')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/assistant-retention.log'));

/*
| Reminders of upcoming appointments to their customers, with the link to confirm or cancel. Each appointment is
| reminded once per start, so overlapping or repeated runs never send twice.
*/
Schedule::command('appointments:remind')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/appointment-reminders.log'));

/*
| Verified custom domains are checked again once a day: a domain whose TXT record disappeared stops serving the site
| after a few failed checks in a row, and its owners are told.
*/
Schedule::command('domains:recheck')
    ->dailyAt('04:10')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/domain-recheck.log'));

/*
| Billing: trial end, renewal charges, grace period, financial suspension and reconciliation with Efí. Every step is
| idempotent, so a missed day is caught up on the next run.
*/
Schedule::command('billing:run')
    ->dailyAt('05:30')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/billing.log'));

/*
| Data of companies cancelled past the retention period: warns the owners and then erases it. Only reports while
| config platform.company_erasure.enabled is off. Runs after billing:run, so a payment confirmed today counts first.
*/
Schedule::command('companies:erase-cancelled', config('platform.company_erasure.enabled') ? ['--execute'] : [])
    ->dailyAt('07:00')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/company-erasure.log'));

/*
| Landing page contacts that did not reach the CRM (VetorLeads) are sent again, for up to seven days.
*/
Schedule::command('sales:send-contacts')
    ->hourly()
    ->withoutOverlapping();

/*
| Landing page contacts past their retention period. Only reports while platform.sales_contacts.retention_deletion_enabled
| is off.
*/
Schedule::command('sales:purge-contacts', config('platform.sales_contacts.retention_deletion_enabled') ? ['--execute'] : [])
    ->dailyAt('06:45')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/sales-contact-retention.log'));
