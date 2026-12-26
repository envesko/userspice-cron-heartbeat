# Cron Heartbeat (UserSpice plugin)

Track when scheduled jobs start, finish or miss a deadline. UserSpice Cron Manager
schedules jobs. Cron Heartbeat checks the results your jobs report.

## Changes in 1.0.1 (beta)

- A guarded run now shows **Started** until it reports a result. The result updates
  the same history row while it is retained. Restarting a failed job leaves the outage open.
- A denied request has its own history row. It cannot replace a job's result.
  The dashboard shows a failure even while a newer run is still in progress.
- Overlapping checks share one alert per outage. A successful result clears the
  alert so the next outage can trigger another message.
- The dashboard distinguishes unfinished runs from successful ones. The settings
  page shows when an alert is waiting for a retry or needs a mail log check.

Tested with UserSpice 6.2.1. [Pause jobs before upgrading from 1.0.0](#upgrading-from-100).

## Install
1. Copy this folder to `usersc/plugins/cronheartbeat/`.
2. Admin → Plugin Manager → activate **Cron Heartbeat**.
3. Open its config page and set the IP your scheduler runs from.

## Use
At the top of any cron file:

```php
require_once '../../users/init.php';
$slug = cronGuard(['slug' => 'my-job']);    // enforces IP allowlist + records a heartbeat
// ... work ...
cronBeat($slug, 'ok', 'processed 12 rows', ['processed' => 12]); // outcome + optional metadata
```

The dashboard widget flags stale jobs and shows the latest activity. On the
configuration page, expand **Runs** to see recent results and select the magnifying
glass to inspect metadata. The fourth `cronBeat()` argument accepts details such
as row counts. Keep sensitive data out of notes and metadata. A working example
ships in `files/example_cron.php`.

If a guarded `cronBeat()` returns `false` after a database rollback, retry it in
the same request before calling `cronGuard()` again. The retry also works if
`cronBeat()` returns `true` inside your transaction and you later roll it back.
It reuses the original run ID while that start remains in history. After a
commit, another beat without a guard records a separate execution.

## Access control

By default, the guard accepts requests from loopback, the core `settings.cron_ip`
or an IP you add on the configuration page. The plugin never changes
`settings.cron_ip`. Enabling **Allow all IPs** lets anyone run guarded jobs.
Jobs that opt into `admin_ok` also allow signed-in administrators with permission 2.

A matching secret also grants access. For CLI schedulers, pass the secret from the
configuration page through the `CRON_KEY` environment variable. The guard also
accepts a `key=` argument or HTTP query parameter, which may appear in logs.

## Stale alerts

Enable **Email me when a job goes stale**, set an address and schedule
`files/check_stale.php` every 15 minutes or at your preferred interval. The
**Run stale check** button runs the same alert check immediately.

A failure or blocked attempt makes a job stale immediately. Otherwise the global
threshold applies unless you set an expected interval for that job. For example,
a 10-minute interval makes the job stale after more than 20 minutes without a signal.

- For jobs that only call `cronGuard()`, each allowed start counts as a signal and
  clears any previous alert. These jobs cannot report whether the work succeeded.
- For jobs that also call `cronBeat($slug, 'ok')` or `cronBeat($slug, 'fail')`,
  the last completion sets the deadline. Starting again cannot hide a missed
  completion. Only a successful result clears a failure. When runs overlap, the
  latest run with a result takes precedence over earlier runs that finish late.
  If 50 newer starts push a run out of history, its result can still update the
  job summary without adding another history row. Call `cronGuard()` before
  opening a database transaction so it can commit the start independently.

When a request is blocked while a job is running, the job can still report
success and clear the alert. A failure keeps the same outage open. If a newer
allowed start already cleared the denial before the first result arrived, a
late failure opens a new outage. A late success leaves the denial cleared.
In both cases the newer start stays visible until it finishes.

An accepted alert suppresses further messages for that outage. Recovery resets
the alert without sending a separate email. If UserSpice's mailer returns
`false`, the next check at least five minutes later can retry. If a check stops
mid-send or the mailer throws an exception, the alert stays unconfirmed until
recovery. Check the mail log before acting. A mailer can return `false` after a
timeout even if the server received the message, so a retry could duplicate it.
Acceptance alone cannot confirm inbox delivery.

The five minutes start when the mailer refuses the alert. Cron Heartbeat stores
and displays the retry deadline in UTC so daylight saving changes do not
shorten or extend the wait. Run times keep their usual time zone.

If the database cannot save the refusal, the checker retries the write once. If both writes
fail, it creates an empty file in PHP's temporary directory. The filename
contains a hash of the random claim. The file's timestamp lets the next
check restore the original deadline for that exact claim. Checkers need
the same temporary directory with hard link support for this fallback.
If the file cannot be created or is lost, the claim stays unconfirmed until recovery.
Check the mail log. An old file cannot release a newer claim.

## Upgrading from 1.0.0

1. Pause guarded jobs and stale checks. Let running jobs finish. Back up the
   three plugin tables and any customized dashboard widget.
2. Update the active plugin through UserSpice as a master administrator.
   Migration `00001` adds tracking fields and keeps your settings, run history
   and existing alert flags. It refreshes the stock 1.0.0 widget. If you have a
   customized widget, review how it displays started and unfinished runs.
3. Before resuming jobs, confirm that `us_plugins.updates` for `cronheartbeat`
   contains `"00001"` and `cron_heartbeat` includes `BlockedRunId`. Earlier beta
   builds used the same marker. Reapply the update if the column is missing.
   Extraction alone can succeed while PHP still has the old
   migration cached. If the marker is missing, check the migration errors,
   ensure PHP has reloaded the new files, then reapply the update and verify again.
4. Resume jobs and checks. Confirm an expected result in **Tracked jobs**.
   Version 1.0.0 recorded starts as successes, so old successes alone cannot
   establish which jobs report completion. A preserved alert flag also cannot
   prove the old mailer accepted a message. Review outstanding failures.

## Running the regression suite from source

Run `php .github/tests/heartbeat.php` on an isolated MySQL instance with PHP CLI,
PDO MySQL and `proc_open`. Set `US_TEST_SOURCE` to the UserSpice root, point
`US_TEST_PORT` at a nonstandard loopback port and provide `US_TEST_USER` and
`US_TEST_PASSWORD` for an account scoped to disposable `us_plugin_test_*` schemas.
Set `US_TEST_CAMPAIGNS` to the updated Campaigns root for the integration check.
The test uses simulated mail and a simulated queue with the real cron entry point.

## Relationship to the built-in Cron Manager
Core's Cron Manager (the `crons` table + `users/cron/cron.php`) schedules its own jobs and logs them
to `crons_logs`. Cron Heartbeat is for **external / scheduler-driven** cron files (anything that
calls `cronBeat()`) that core does not track. Use both: Cron Manager to run jobs, Cron Heartbeat to
confirm external jobs ran.

## Tables
- `cron_heartbeat` - one row per job slug (LastRun, Runs, LastStatus, LastNote, ExpectedMins, Alerted)
- `cron_heartbeat_config` - allowlist IPs, stale-hours, OpenAccess, AlertEnabled/AlertEmail, CronSecret
- `cron_heartbeat_runs` - per-run history (RunAt, Status, Note, Metadata JSON); pruned to the last 50 per job

Deactivation retains the tables but removes the installed widget. Deleting the
plugin drops all three tables, including job history.

---

© 2026 **Envesko** - released under the MIT License (see `LICENSE`). Author, maintainer, and code owner: Envesko.
