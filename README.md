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

Tested with UserSpice 6.2.1. [Pause jobs before upgrading from 1.0.0 or an earlier beta](#upgrading-from-100).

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

Report the exact lowercase string `ok` (the default) or `fail`. Earlier builds
accepted custom statuses that could hide a failure and leave its alert set.
Map those callers to the actual outcome and put extra detail in the note or
metadata. Only `cronGuard()` opens a run. Passing `started` or any unknown status
to `cronBeat()` returns `false` without changing history, the job or its alerts.
You can correct the result on the same guard in the same request. The guard
still uses `blocked` to record a separate denial.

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

Use these steps for earlier betas too. Pause all jobs and both scheduled and
manual stale checks. Stop new requests to cron endpoints and let in-flight
work finish. Back up the three plugin tables, the plugin registration and the
installed widget. Update the active plugin through UserSpice as a master
administrator.

### Verify the update before resuming

Earlier betas already recorded `00001`. The update can add `BlockedRunId` and
then fail during a row repair or widget replacement. Check for migration errors
and run these read-only queries in the site database while jobs remain paused.

```sql
SELECT status, updates FROM us_plugins WHERE plugin = 'cronheartbeat';

SELECT LatestRunId, LastOutcomeId, BlockedRunId, LastCompletedAt,
       LastOutcome, AlertRetryAt, AlertClaim
FROM cron_heartbeat LIMIT 0;

SELECT COUNT(*) AS pending_repairs FROM cron_heartbeat
WHERE (LastOutcomeId IS NOT NULL AND (LastOutcome = 'blocked' OR LastOutcome IS NULL))
   OR (LastStatus = 'fail' AND LastOutcome IS NULL);
```

Expect one active registration with the string `"00001"` in the updates array,
a successful column check (zero rows by design) and zero pending repairs.
Compare affected rows with the backup.

- For beta denials, `BlockedRunId` should hold the old outcome ID if the block
  was active or be null if the block had cleared. The denial should be gone
  from `LastOutcomeId` and `LastOutcome`. Only a matching `LatestRunId` should
  be cleared, preserving a newer start.
- Old failures missing an outcome should now have `LastOutcome = 'fail'` and
  `LastCompletedAt = LastRun`. Settings, history and alert flags should be intact.

For a stock widget, verify the plugin files against the new package, then
compare the installed widget with the shipped copy from the site root.

```sh
cmp usersc/plugins/cronheartbeat/assets/widget/widget.php usersc/widgets/cronheartbeat/widget.php
```

Expect exit code 0. Investigate a missing, unreadable or different file.
The migration replaces only recognized old stock files. Preserve custom files
and symlinks. Review their differences and merge the display changes so
unfinished runs and outstanding failures or blocks remain visible.

If a check fails, keep jobs and checks paused. Review the updater errors,
correct database or widget directory permissions as needed and make sure PHP
has reloaded the new files. Reapply the update as a master administrator and
repeat all checks. The repairs run even with `00001` present. Do not remove the
marker. Resolve any remaining discrepancies against the backup before resuming.

Review outstanding failures and mail logs. Version 1.0.0 recorded starts as
successes and could mark a refused alert as sent. Resume jobs, confirm an
expected result in **Tracked jobs**, then resume checks.

## Returning to 1.0.0

Version 1.0.0 ignores `AlertClaim` and `AlertRetryAt`. Even a failed run,
restart or denied request can reset `Alerted` and cause a duplicate message.

1. Pause all jobs, including standalone beats, and block new requests to cron
   endpoints. Pause scheduled checks and **Run stale check**. Drain running
   jobs and mail handoffs. Back up the current tables, registration, code and
   widget. Preserve any local refusal markers and their timestamps.
2. While still on 1.0.1, review each open outage against run history and mail
   logs. This read-only query lists jobs with alert state.

   ```sql
   SELECT CronSlug, Alerted, AlertClaim IS NOT NULL AS claimed,
          AlertRetryAt, UTC_TIMESTAMP() AS now_utc
   FROM cron_heartbeat
   WHERE Alerted = 1 OR AlertClaim IS NOT NULL OR AlertRetryAt IS NOT NULL;
   ```

   Record the outcome per job outside the plugin. A claim can mean mail was
   accepted before the result was saved. If acceptance is uncertain, keep jobs
   and checks paused pending confirmation. Suppress further mail for an accepted
   outage until verified recovery, even if `Alerted` is still 0. For a confirmed
   refusal, wait at least five minutes from the latest confirmed refusal for
   the current claim. An expired `AlertRetryAt` can belong to an earlier
   attempt. Check the mail log and the timestamp of any refusal marker for
   this claim even when a database deadline exists. Wait until both the
   stored UTC deadline and the latest refusal delay have passed. If the time
   or outcome is uncertain, keep jobs and checks paused. Keep that
   outage eligible for retry if still stale. Do not clear claims or flags in bulk.
3. Roll back only the plugin files and matching stock widget. Preserve local
   customizations, newer columns, data and update history. Do not uninstall,
   delete the plugin or restore an older database over newer runs. Reload PHP.
4. Resume jobs only after reconciling all handoffs and waiting out refusal
   deadlines. Keep scheduled and manual checks off while any outage that
   already triggered an accepted alert persists. Monitor jobs and outstanding
   retries separately. Version 1.0.0 records starts as successes and sets
   `Alerted` even on mail refusal. If you need one alert per outage, keep
   checks off throughout 1.0.0.
5. Before returning to 1.0.1, pause and drain again. Back up the latest state,
   reapply the update and repeat the [upgrade checks](#verify-the-update-before-resuming).
   Version 1.0.0 leaves the newer outcome, denial, claim and retry fields
   untouched. The migration cannot reconstruct intervening runs. Compare those
   fields and `Alerted` with the saved record, real job results and mail logs.
   Preserve suppression only for the same open outages. Resolve stale claims
   and deadlines so a later outage can alert. Keep jobs and checks paused for
   per-job review if any state is still uncertain.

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
