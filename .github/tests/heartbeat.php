<?php

// CLI only. bootstrap.php supplies a temporary site, schema and UserSpice DB class.
if (PHP_SAPI !== 'cli') {
    exit;
}
// UserSpice loads site helpers before plugin functions. Some sites already
// use this one-argument helper to track their own scheduler.
function cronHeartbeatRecord($slug)
{
    throw new LogicException('The plugin must not use the site heartbeat helper');
}

require __DIR__ . '/bootstrap.php';
require $pluginDir . '/functions.php'; // Repeated includes must remain safe.

class Server
{
    public static function getClientIp() { return ($GLOBALS['argv'][2] ?? '') === 'deny' ? '192.0.2.1' : '127.0.0.1'; }
}

function hasPerm($permissions, $userId = null) { return false; }

function heartbeatJob($slug)
{
    foreach (cronHeartbeatJobs() as $job) {
        if ($job->CronSlug === $slug) {
            return $job;
        }
    }
    throw new RuntimeException("Missing heartbeat for $slug");
}

function mailAttempts()
{
    return (int) sql('SELECT COUNT(*) AS n FROM fixture_mail')->first()->n;
}

function storedJob($slug)
{
    return sql('SELECT * FROM cron_heartbeat WHERE CronSlug = ?', [$slug])->first();
}

function heartbeatWorker($action, $slug = '')
{
    $process = proc_open([PHP_BINARY, __FILE__, 'worker', $action, $slug], [1 => ['pipe', 'w']], $pipes);
    check($process !== false, "Launch $action worker");
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    check(proc_close($process) === 0, "Complete $action worker");
    return $output;
}

function email($to, $subject, $body)
{
    global $accept, $lastMessage;
    $lastMessage = $body;
    sql('INSERT INTO fixture_mail (recipient, subject) VALUES (?, ?)', [$to, $subject]);
    if ($accept === 'pause') {
        // Hold the mail handoff until the other process has checked the same outage.
        fwrite(STDOUT, "sending\n");
        $read = [STDIN];
        $write = $except = null;
        check(stream_select($read, $write, $except, 10) === 1 && fgets(STDIN) === "accept\n", 'Mail acknowledgement');
        return true;
    }
    if ($accept === 'timeout') {
        throw new RuntimeException('Transport did not confirm whether it accepted mail');
    }
    return $accept;
}

if ($worker && $argv[2] === 'deny') {
    cronGuard(['slug' => $argv[3]]);
    throw new RuntimeException('An unauthorized request reached the job');
}
if ($worker && in_array($argv[2], ['pause', 'check', 'refuse'], true)) {
    $accept = ['pause' => 'pause', 'check' => true, 'refuse' => false][$argv[2]];
    require $pluginDir . '/files/check_stale.php';
    exit(0);
}

// Run the actual Campaigns entry point on a fresh connection. Only its queue is simulated.
if ($worker) {
    function campaignDeliveryQuery($query) { return sql('SELECT 1 AS id'); }
    function campaignSendBatch($id)
    {
        $fail = $GLOBALS['argv'][2] === 'fail';
        return [
            'status' => $fail ? 'failed' : 'sent', 'error' => null,
            'sent' => (int) !$fail, 'failed' => (int) $fail, 'uncertain' => 0, 'suppressed' => 0,
        ];
    }
    require $abs_us_root . '/usersc/plugins/campaigns/files/cron_send.php';
    exit(0);
}

sql("UPDATE cron_heartbeat_config SET AlertEnabled = 1, AlertEmail = 'ops@example.invalid', StaleHours = 25 WHERE id = 1");
sql('CREATE TABLE fixture_mail (recipient VARCHAR(190), subject VARCHAR(255))');
$accept = false;

$slug = cronGuard(['slug' => 'guarded']);
$run = cronHeartbeatRuns($slug)[0];
check($slug === 'guarded' && $run->Status === 'started' && heartbeatJob($slug)->LastStatus === 'started',
    'A guard records a start before any outcome');
check(cronBeat($slug, 'ok', 'processed', ['processed' => 12]), 'Guarded job completed');
$history = cronHeartbeatRuns($slug);
$job = heartbeatJob($slug);
check(count($history) === 1 && $history[0]->id === $run->id && (int) $job->Runs === 1 &&
    $history[0]->Status === 'ok' && $job->LastStatus === 'ok' && !$job->stale &&
    $history[0]->Note === 'processed' && json_decode($history[0]->Metadata, true) === ['processed' => 12],
    'Completion finalizes one execution and retains its note and metadata');

check(cronBeat('standalone') && !heartbeatJob('standalone')->stale, 'A standalone beat needs no guard');
check(cronBeat('standalone', 'blocked') && heartbeatJob('standalone')->stale, 'Blocked is immediately stale');
check(cronBeat('standalone', 'ok') && !heartbeatJob('standalone')->stale, 'A successful beat recovers');

// Reject the summary after the history UPDATE. The whole guarded beat must roll back.
foreach ([false, true] as $superseded) {
    $slug = cronGuard(['slug' => $superseded ? 'retry-older' : 'retry-current']);
    $id = $GLOBALS['__cronRun'][$slug];
    sql("CREATE TRIGGER reject_summary BEFORE UPDATE ON cron_heartbeat FOR EACH ROW
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'summary temporarily unavailable'");
    check(!cronBeat($slug, 'ok') && !$db->inTransaction() && cronHeartbeatRuns($slug)[0]->Status === 'started',
        'The failed summary write rolls back the history change');
    sql('DROP TRIGGER reject_summary');
    if ($superseded) {
        $newer = cronHeartbeatRecordRun($slug, 'fail', 'newer', null);
        check($newer > $id && heartbeatJob($slug)->stale, 'Another request fails before the retry');
    }
    check(cronBeat($slug, 'ok', 'retry') && !isset($GLOBALS['__cronRun'][$slug]), 'The retry commits');
    $job = heartbeatJob($slug);
    $history = cronHeartbeatRuns($slug);
    $retried = end($history);
    check(count($history) === 1 + (int) $superseded && (int) $job->Runs === count($history) &&
        (int) $retried->id === $id && $retried->Status === 'ok' && $retried->Note === 'retry',
        'A retry completes the same guarded run exactly once');
    check((int) $job->LastOutcomeId === ($superseded ? $newer : $id) && $job->stale === $superseded &&
        $job->LastStatus === ($superseded ? 'fail' : 'ok'), 'A retry cannot replace a newer result');
    check(cronBeat($slug, 'ok'), 'Resolve the retry fixture');
}
echo "PASS Guarded retries after an atomic rollback with and without a newer completion\n";

// The guard is durable before the caller starts its transaction.
foreach (['commit', 'rollback'] as $decision) {
    $slug = cronGuard(['slug' => 'caller-' . $decision]);
    $start = cronHeartbeatRuns($slug)[0];
    check(!$db->inTransaction() && $start->Status === 'started' && $db->beginTransaction(),
        'Start a caller transaction after the guard');
    check(cronBeat($slug, 'fail', 'first result') && $db->inTransaction() &&
        cronHeartbeatRuns($slug)[0]->Status === 'fail', 'The caller still owns the provisional result');
    if ($decision === 'commit') {
        check($db->commit(), 'Commit the guarded result');
    } else {
        check($db->rollBack() && cronHeartbeatRuns($slug) == [$start], 'Rollback restores the original start');
    }
    check(cronBeat($slug, 'ok', 'next result'), "Report again after caller $decision");
    $history = cronHeartbeatRuns($slug);
    $job = heartbeatJob($slug);
    if ($decision === 'commit') {
        check(count($history) === 2 && (int) $job->Runs === 2 && $history[1]->id === $start->id &&
            $history[1]->Status === 'fail' && $history[1]->Note === 'first result',
            'A standalone beat preserves the committed guarded result');
    } else {
        check(count($history) === 1 && (int) $job->Runs === 1 && $history[0]->id === $start->id,
            'Retry must finish the rolled-back guard once. Runs=' . $job->Runs .
            ', history=' . json_encode(array_column($history, 'Status', 'id')));
    }
    check($history[0]->Status === 'ok' && $history[0]->Note === 'next result' &&
        $job->LastOutcomeId === $history[0]->id && $job->LatestRunId === $history[0]->id && !$job->stale,
        "The summary matches the next result after caller $decision");
    echo "PASS Guarded completion followed by caller $decision and another beat\n";
}

// A new authorized execution ends the retry window even if its start cannot be saved.
$slug = cronGuard(['slug' => 'refused-start']);
$start = cronHeartbeatRuns($slug)[0];
check($db->beginTransaction() && cronBeat($slug, 'ok') && $db->rollBack() && cronHeartbeatRuns($slug) == [$start],
    'Roll back the first guarded result');
$newer = cronHeartbeatRecordRun($slug, 'ok', 'another execution', null);
check($newer > $start->id && !heartbeatJob($slug)->stale, 'Another execution succeeds before the next guard');
sql("CREATE TRIGGER reject_start BEFORE INSERT ON cron_heartbeat_runs FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'start temporarily unavailable'");
check(cronGuard(['slug' => $slug]) === $slug && !$db->inTransaction() && (int) heartbeatJob($slug)->Runs === 2,
    'The guard allows the job despite the refused start');
sql('DROP TRIGGER reject_start');
check(cronBeat($slug, 'fail', 'new failure'), 'Report the new failure after writes resume');
$history = cronHeartbeatRuns($slug);
$job = heartbeatJob($slug);
check($job->stale && $job->LastStatus === 'fail' && $job->LastOutcomeId === $history[0]->id &&
    (int) $job->Runs === 3 && $history[0]->id > $newer && $history[0]->Status === 'fail' &&
    (int) $history[1]->id === $newer && $history[1]->Status === 'ok' && $history[2] == $start,
    'The new failure must stand alone. LastStatus=' . $job->LastStatus .
    ', history=' . json_encode(array_column($history, 'Status', 'id')));
check(cronBeat($slug, 'ok'), 'Resolve the new failure');
echo "PASS A refused guard start cannot reuse a rolled-back completion\n";

cronBeat('signal-only', 'blocked');
check(heartbeatJob('signal-only')->stale, 'A denied start makes a signal-only job stale');
sql("UPDATE cron_heartbeat SET Alerted = 1 WHERE CronSlug = 'signal-only'");
$signal = cronGuard(['slug' => 'signal-only']);
check(!heartbeatJob($signal)->stale && !(int) heartbeatJob($signal)->Alerted,
    'An allowed guard recovers a signal-only job after a denial');
sql('UPDATE cron_heartbeat SET LastRun = ?, ExpectedMins = 5 WHERE CronSlug = ?',
    [date('Y-m-d H:i:s', time() - 15 * 60), $signal]);
check(heartbeatJob($signal)->stale, 'Unfinished start misses two expected intervals before the global threshold');
cronBeat($signal, 'ok');

cronBeat('delivery', 'fail');
check(heartbeatJob('delivery')->stale, 'Failure is immediately stale');
check(cronHeartbeatRunAlerts() === 0 && mailAttempts() === 1, 'Rejected mail does not count as sent');
$job = heartbeatJob('delivery');
check(!(int) $job->Alerted && !empty($job->AlertRetryAt), 'A known failure schedules a retry');
check(cronHeartbeatRunAlerts() === 0 && mailAttempts() === 1, 'A second scan respects the retry delay');
sql("UPDATE cron_heartbeat SET AlertRetryAt = NULL WHERE CronSlug = 'delivery'");
$accept = true;
// Run two real checker processes and independent connections against the same outage.
$firstCheck = proc_open([PHP_BINARY, __FILE__, 'worker', 'pause'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
check($firstCheck !== false, 'Start first scheduled checker');
try {
    $read = [$pipes[1]];
    $write = $except = null;
    check(stream_select($read, $write, $except, 10) === 1 && fgets($pipes[1]) === "sending\n", 'First checker reached mail');
    $secondCheck = proc_open([PHP_BINARY, __FILE__, 'worker', 'check'], [1 => ['pipe', 'w']], $secondPipes);
    check($secondCheck !== false, 'Start overlapping checker');
    $secondOutput = stream_get_contents($secondPipes[1]);
    fclose($secondPipes[1]);
    check(proc_close($secondCheck) === 0 && strpos($secondOutput, '0 alert(s) sent') !== false, 'Second checker skipped the claim');
} finally {
    fwrite($pipes[0], "accept\n");
    fclose($pipes[0]);
    $firstOutput = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exit = proc_close($firstCheck);
}
check($exit === 0 && strpos($firstOutput, '1 alert(s) sent') !== false && mailAttempts() === 2,
    'Exactly one retry accepted across two scheduled checks');
echo "PASS Concurrent stale checks with separate PHP processes and simulated mail\n";
check((int) heartbeatJob('delivery')->Alerted === 1, 'An accepted alert is recorded');
cronBeat('delivery', 'fail');
check(cronHeartbeatRunAlerts() === 0 && mailAttempts() === 2, 'Continued failure is the same outage');
cronGuard(['slug' => 'delivery']);
check((int) heartbeatJob('delivery')->Alerted === 1, 'A restart alone is not recovery');
cronBeat('delivery', 'fail');
check(cronHeartbeatRunAlerts() === 0 && mailAttempts() === 2, 'The restarted job is still failing');

$failure = heartbeatJob('delivery');
$history = cronHeartbeatRuns('delivery');
$result = cronBeat('delivery', 'success');
$job = heartbeatJob('delivery');
check($result === false && $job == $failure && cronHeartbeatRuns('delivery') == $history,
    'An unknown result must leave the alerted failure intact. ' .
    json_encode(['returned' => $result, 'status' => $job->LastStatus, 'stale' => $job->stale, 'alerted' => $job->Alerted]));

cronGuard(['slug' => 'delivery']);
$pendingJob = heartbeatJob('delivery');
$history = cronHeartbeatRuns('delivery');
foreach (['started', 'error', 'OK', true] as $invalid) {
    check(cronBeat('delivery', $invalid, 'invalid result') === false && heartbeatJob('delivery') == $pendingJob &&
        cronHeartbeatRuns('delivery') == $history, 'Reject invalid guarded status ' . json_encode($invalid));
}
check(cronBeat('delivery', 'ok'), 'A corrected result completes the pending guard');
$job = heartbeatJob('delivery');
check($job->LastOutcomeId === $history[0]->id && $job->Runs === $pendingJob->Runs &&
    !$job->stale && !(int) $job->Alerted, 'Confirmed recovery on the original run clears the alert');
cronGuard(['slug' => 'delivery']);
cronBeat('delivery', 'fail');
check(cronHeartbeatRunAlerts() === 1 && mailAttempts() === 3, 'A new outage receives a new alert');
check(cronHeartbeatRunAlerts() === 0 && mailAttempts() === 3, 'Repeated scans do not repeat accepted alerts');
echo "PASS Invalid beats preserve failure and guarded recovery, then the next outage alerts once\n";

// Stale detection must not drift forward when an outcome-reporting job keeps crashing.
cronBeat('delivery', 'ok');
sql("UPDATE cron_heartbeat SET ExpectedMins = 1, LastCompletedAt = ? WHERE CronSlug = 'delivery'",
    [date('Y-m-d H:i:s', time() - 300)]);
cronGuard(['slug' => 'delivery']);
check(heartbeatJob('delivery')->stale, 'An uncompleted restart cannot hide a missed deadline');
cronBeat('delivery', 'ok');

// Reject only writes that finish a mail handoff. Session variables survive the failed statement.
$slug = 'mail-write-outage';
sql("CREATE TRIGGER reject_handoff BEFORE UPDATE ON cron_heartbeat FOR EACH ROW
    BEGIN
        IF OLD.AlertClaim IS NOT NULL AND NEW.AlertClaim IS NULL AND COALESCE(@reject_writes, 1) > 0 THEN
            IF @first_retry = 0 THEN
                SET @first_retry = TIMESTAMPDIFF(SECOND, '1970-01-01', NEW.AlertRetryAt);
                DO SLEEP(1);
            END IF;
            SET @reject_writes = @reject_writes - 1;
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'handoff write unavailable';
        END IF;
    END");
$prior = mailAttempts();
check(cronBeat($slug, 'fail'), 'Start the mail outage');
check(str_contains(heartbeatWorker('refuse'), '0 alert(s) sent') && mailAttempts() === ++$prior,
    'Refusal with persistent database errors does not count as sent');
$refused = heartbeatJob($slug);
check(!empty($refused->AlertClaim) && !$refused->Alerted && !$refused->AlertRetryAt,
    'The failed writes left a claim in the database');
check(cronHeartbeatRunAlerts() === 0 && mailAttempts() === $prior, 'No resend during the write outage');
sql('SET @reject_writes = 0');
check(cronHeartbeatRunAlerts() === 0 && mailAttempts() === $prior, 'Restoring writes respects the retry delay');
$retry = sql('SELECT AlertClaim, TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), AlertRetryAt) AS delay_seconds
    FROM cron_heartbeat WHERE CronSlug = ?', [$slug])->first();
check($retry->AlertClaim === null && $retry->delay_seconds > 270 && $retry->delay_seconds <= 300,
    'A fresh checker recovers the original five-minute retry after persistent write errors');
sql("UPDATE cron_heartbeat SET AlertRetryAt = UTC_TIMESTAMP() WHERE CronSlug = ?", [$slug]);
check(cronHeartbeatRunAlerts() === 1 && cronHeartbeatRunAlerts() === 0 && mailAttempts() === ++$prior,
    'Recovered refusal is retried once');
check(cronBeat($slug, 'ok'), 'Close the recovered outage');

$accept = false;
// Hold the first write across a clock tick. Compare exact deadlines regardless of how long it takes.
$drift = [];
foreach ([1, 2] as $failures) {
    sql("SET @reject_writes = $failures, @first_retry = 0");
    check(cronBeat($slug, 'fail') && cronHeartbeatRunAlerts() === 0 && mailAttempts() === ++$prior,
        'Retry the delayed write without resending mail');
    $firstRetry = (int) sql('SELECT @first_retry AS deadline')->first()->deadline;
    check($firstRetry > 0, 'The first refusal write reached the delay');
    if ($failures === 2) {
        $refused = storedJob($slug);
        $marker = cronHeartbeatRefusalPath($refused->AlertClaim);
        check(!empty($refused->AlertClaim) && is_file($marker), 'Both saves failed with a matching marker');
        $refusedAt = filemtime($marker);
        $drift['marker'] = $refusedAt + 300 - $firstRetry;
        sql('SET @reject_writes = 2');
        cronHeartbeatDeferRefusal($refused->id, $refused->AlertClaim);
        clearstatcache(true, $marker);
        check(filemtime($marker) === $refusedAt && storedJob($slug) == $refused,
            'A second writer cannot replace the original evidence or clear the pending claim');
        check(cronHeartbeatRunAlerts() === 0 && mailAttempts() === $prior && !is_file($marker),
            'Restore the delayed refusal without an early resend');
    }
    $retry = sql("SELECT AlertClaim, TIMESTAMPDIFF(SECOND, '1970-01-01', AlertRetryAt) AS deadline
        FROM cron_heartbeat WHERE CronSlug = ?", [$slug])->first();
    check($retry->AlertClaim === null && $retry->deadline !== null, 'The retry was saved for the refused claim');
    $drift[$failures === 1 ? 'second save' : 'recovery'] = (int) $retry->deadline - $firstRetry;
    check(cronBeat($slug, 'ok'), 'Resolve the delayed refusal');
}
check($drift === ['second save' => 0, 'marker' => 0, 'recovery' => 0],
    'Database waits must not extend the refusal deadline. Drift in seconds ' . json_encode($drift));
echo "PASS Original deadline after delayed refusal writes and marker recovery\n";

// A refusal recorded too late must never release a different (possibly accepted) handoff.
check(cronBeat($slug, 'fail') && str_contains(heartbeatWorker('refuse'), '0 alert(s) sent') &&
    mailAttempts() === ++$prior, 'Create an unresolved refusal');
$old = heartbeatJob($slug);
$marker = cronHeartbeatRefusalPath($old->AlertClaim);
check(is_file($marker) && filesize($marker) === 0 && touch($marker, time() - 301), 'Age only the refusal marker');
check(cronBeat($slug, 'ok'), 'Recovery invalidates the refused claim');
foreach ([true, 'timeout', null] as $handoff) {
    $accept = $handoff;
    sql('SET @reject_writes = 2');
    check(cronBeat($slug, 'fail') && cronHeartbeatRunAlerts() === (int) ($accept === true) &&
        mailAttempts() === ++$prior, 'Attempt a different handoff');
    $unknown = storedJob($slug);
    sql('SET @reject_writes = 0');
    check(!empty($unknown->AlertClaim) && $unknown->AlertClaim !== $old->AlertClaim &&
        !is_file(cronHeartbeatRefusalPath($unknown->AlertClaim)), 'Only a boolean refusal creates a retry record');
    if ($handoff === true) {
        check(!cronHeartbeatRecoverRefusal($old) && !is_file($marker) && storedJob($slug) == $unknown,
            'A checker holding the old refusal cannot change a different claim');
    }
    check(cronHeartbeatRunAlerts() === 0 && mailAttempts() === $prior && storedJob($slug) == $unknown,
        'An old refusal cannot release an accepted or uncertain claim');
    check(cronBeat($slug, 'ok'), 'Close the uncertain handoff');
}
$accept = true;
check(cronBeat($slug, 'fail') && str_contains(heartbeatWorker('refuse'), '0 alert(s) sent') &&
    mailAttempts() === ++$prior, 'Create a refusal that outlasts the retry delay');
$marker = cronHeartbeatRefusalPath(heartbeatJob($slug)->AlertClaim);
check(touch($marker, time() - 301) && cronHeartbeatRunAlerts() === 1 && cronHeartbeatRunAlerts() === 0 &&
    mailAttempts() === ++$prior && !is_file($marker), 'A due refusal retries immediately and consumes the marker');
sql('DROP TRIGGER reject_handoff');
check(cronBeat($slug, 'ok'), 'Recover the final mail fixture');
echo "PASS Refused mail after transient and persistent write errors, exact claims and uncertain handoffs\n";

// New York falls back from 01:59 EDT to 01:00 EST. Pin only this checker's SQL clock.
$refusedAt = strtotime('2026-11-01 01:58:00 -04:00');
sql('SET @original_time_zone = @@session.time_zone');
foreach (['direct', 'marker'] as $path) {
    sql("SET SESSION time_zone = '-04:00', timestamp = $refusedAt");
    $slug = 'fall-back-' . $path;
    $prior = mailAttempts();
    check(cronBeat($slug, 'fail'), 'Start the fall-back outage');
    $job = heartbeatJob($slug);
    $claim = cronHeartbeatClaimAlert($job);
    check(!empty($claim), "Claim the $path alert before fall-back");
    if ($path === 'direct') {
        check(cronHeartbeatSaveRefusal($job->id, $claim, $refusedAt), 'Save the refusal before fall-back');
    } else {
        $marker = cronHeartbeatRefusalPath($claim);
        check(touch($marker, $refusedAt) && cronHeartbeatRunAlerts() === 0 && !is_file($marker),
            'Restore the refusal from its marker before fall-back');
    }
    sql("SET SESSION time_zone = '-05:00', timestamp = " . ($refusedAt + 299));
    check(cronHeartbeatRunAlerts() === 0 && mailAttempts() === $prior, "No $path retry at 299 seconds");
    $deadline = storedJob($slug)->AlertRetryAt;
    sql('SET SESSION timestamp = ' . ($refusedAt + 300));
    check(cronHeartbeatRunAlerts() === 1 && cronHeartbeatRunAlerts() === 0 && mailAttempts() === $prior + 1,
        "Exactly one $path retry at 300 seconds across fall-back, stored deadline $deadline");
    check($deadline === '2026-11-01 06:03:00', "Store the $path deadline in UTC");
    check(cronBeat($slug, 'ok'), 'Close the fall-back outage');
}
sql('SET SESSION time_zone = @original_time_zone, timestamp = DEFAULT');
echo "PASS Direct and marker retries across fall-back at 300 seconds, suppressed at 299 seconds\n";

// A denial has its own history row. It cannot order authorized completions.
foreach (['fail', 'ok'] as $result) {
    $slug = cronGuard(['slug' => 'first-result-' . $result]);
    $running = $GLOBALS['__cronRun'][$slug];
    $prior = mailAttempts();
    check(heartbeatWorker('deny', $slug) === 'Forbidden' && cronHeartbeatRunAlerts() === 1,
        'A denied request alerts while the first run is open');
    $denied = heartbeatJob($slug);
    check($denied->stale && $denied->LastStatus === 'blocked' && $denied->LastOutcomeId === null &&
        $denied->BlockedRunId === cronHeartbeatRuns($slug)[0]->id && (int) $denied->LatestRunId === $running &&
        $denied->LastOutcome === null && $denied->LastCompletedAt === null, 'A denial is not a completion');
    check(cronBeat($slug, $result, 'actual result'), 'The allowed job reports after a denial');
    $job = heartbeatJob($slug);
    $history = cronHeartbeatRuns($slug);
    check($job->LastStatus === $result && $job->LastNote === 'actual result' && $job->LastOutcome === $result &&
        (int) $job->LastOutcomeId === $running && $job->LastCompletedAt === $job->LastRun &&
        $job->stale === ($result === 'fail') && (int) $job->Alerted === (int) $job->stale &&
        count($history) === 2 && $history[0]->Status === 'blocked' && $history[1]->Status === $result,
        'Show the authorized result and retain the denial in history');
    check(cronHeartbeatRunAlerts() === 0 && mailAttempts() === $prior + 1,
        'An uninterrupted outage gets only one alert');
    cronGuard(['slug' => $slug]);
    $job = heartbeatJob($slug);
    check($job->stale === ($result === 'fail') && (int) $job->Alerted === (int) $job->stale &&
        $job->LastCompletedAt !== null, 'An unfinished restart preserves the real result and alert');
    check(cronBeat($slug, 'ok') && !heartbeatJob($slug)->stale, 'A successful completion recovers');
}

// C has already cleared B as a signal. A can report a fresh failure, never a second denial.
foreach (['ok', 'fail'] as $result) {
    $slug = cronGuard(['slug' => 'cleared-denial-' . $result]);
    $first = $GLOBALS['__cronRun'][$slug];
    $prior = mailAttempts();
    check(heartbeatWorker('deny', $slug) === 'Forbidden' && cronHeartbeatRunAlerts() === 1 && mailAttempts() === $prior + 1,
        'The denial triggers one accepted alert');
    cronGuard(['slug' => $slug]);
    $latest = $GLOBALS['__cronRun'][$slug];
    check(!heartbeatJob($slug)->stale && !(int) heartbeatJob($slug)->Alerted && heartbeatJob($slug)->BlockedRunId === null,
        'The new signal clears the denial before the first result');
    $GLOBALS['__cronRun'][$slug] = $first;
    check(cronBeat($slug, $result), 'The first run reports its late result');
    $job = heartbeatJob($slug);
    $failed = $result === 'fail';
    check($job->stale === $failed && !(int) $job->Alerted && $job->LastCompletedAt !== null &&
        $job->LastOutcome === $result && (int) $job->LastOutcomeId === $first &&
        (int) $job->LatestRunId === $latest && $job->LastStatus === 'started' &&
        array_column(cronHeartbeatRuns($slug), 'Status') === ['started', 'blocked', $result],
        'The actual result determines health without reviving the denial or replacing the newer start');
    check(cronHeartbeatRunAlerts() === (int) $failed && cronHeartbeatRunAlerts() === 0 &&
        mailAttempts() === $prior + 1 + (int) $failed, 'Only a late failure opens a new outage');
    if ($failed) {
        check(str_contains($lastMessage, 'Last result: fail') && str_contains($lastMessage, 'Last status: started'),
            'The alert names the failure while the newer start is pending');
    }
    $GLOBALS['__cronRun'][$slug] = $latest;
    check(cronBeat($slug, 'fail') && cronHeartbeatRunAlerts() === (int) !$failed && mailAttempts() === $prior + 2,
        'The newer failure alerts only if this outage has not already alerted');
    check(cronBeat($slug, 'ok') && !heartbeatJob($slug)->stale, 'A subsequent success recovers the job');
}

$slug = 'reporting-denial';
check(cronBeat($slug, 'ok'), 'Establish a job that reports results');
$completed = heartbeatJob($slug);
cronGuard(['slug' => $slug]);
$older = $GLOBALS['__cronRun'][$slug];
check(heartbeatWorker('deny', $slug) === 'Forbidden', 'A reporting job gets a denial');
cronGuard(['slug' => $slug]);
$job = heartbeatJob($slug);
check($job->stale && $job->LastStatus === 'started' && $job->LastOutcome === 'ok' &&
    $job->LastOutcomeId === $completed->LastOutcomeId && $job->LastCompletedAt === $completed->LastCompletedAt,
    'An unfinished restart leaves the denial active and the last genuine result intact');
check(cronBeat($slug, 'fail'), 'The newer authorized run fails');
$failure = storedJob($slug);
$GLOBALS['__cronRun'][$slug] = $older;
check(cronBeat($slug, 'ok') && storedJob($slug) == $failure && heartbeatJob($slug)->stale &&
    $failure->LastStatus === 'fail', 'An older success cannot clear a newer failure across a denial');
check(cronBeat($slug, 'ok') && !heartbeatJob($slug)->stale, 'A newer success clears the outage');

// When denial follows both starts, recovering the job must restore the latest open start.
cronGuard(['slug' => $slug]);
$first = $GLOBALS['__cronRun'][$slug];
cronGuard(['slug' => $slug]);
$latest = $GLOBALS['__cronRun'][$slug];
$start = heartbeatJob($slug);
check(heartbeatWorker('deny', $slug) === 'Forbidden' && heartbeatJob($slug)->stale, 'An intervening denial is stale');
$GLOBALS['__cronRun'][$slug] = $first;
check(cronBeat($slug, 'ok'), 'The older run supplies the newest genuine result');
$job = heartbeatJob($slug);
check(!$job->stale && $job->LastStatus === 'started' && $job->LastRun === $start->LastRun &&
    $job->LastNote === '' && (int) $job->LatestRunId === $latest && (int) $job->LastOutcomeId === $first,
    'Recovery leaves the later run pending without the denial note');
$GLOBALS['__cronRun'][$slug] = $latest;
check(cronBeat($slug, 'ok'), 'Finish the later run');
echo "PASS Authorized outcomes, blocked requests, newer starts and one alert per outage\n";

// The allowed start can itself miss its deadline before the first completion arrives.
foreach (['snapshot' => null, 'accepted' => true, 'uncertain' => 'timeout', 'refused' => false] as $case => $handoff) {
    $slug = cronGuard(['slug' => 'deadline-' . $case]);
    $first = $GLOBALS['__cronRun'][$slug];
    unset($GLOBALS['__cronRun'][$slug]);
    check(cronBeat($slug, 'blocked'), 'A separate request was denied');
    cronGuard(['slug' => $slug]);
    $latest = $GLOBALS['__cronRun'][$slug];
    sql('UPDATE cron_heartbeat SET ExpectedMins = 1, LastRun = ? WHERE CronSlug = ?',
        [date('Y-m-d H:i:s', time() - 180), $slug]);
    $expired = heartbeatJob($slug);
    check($expired->stale && $expired->LastOutcome === null && $expired->LastCompletedAt === null,
        'The cleared denial leaves an overdue start');
    $prior = mailAttempts();
    if ($handoff !== null) {
        $accept = $handoff;
        check(cronHeartbeatRunAlerts() === (int) ($accept === true) && cronHeartbeatRunAlerts() === 0 &&
            mailAttempts() === $prior + 1, "The $case deadline alert is attempted once");
        ++$prior;
    }

    $GLOBALS['__cronRun'][$slug] = $first;
    check(cronBeat($slug, 'ok'), 'The first completion arrives after the deadline');
    $job = heartbeatJob($slug);
    check(!$job->stale && $job->LastCompletedAt !== null && !(int) $job->Alerted &&
        $job->AlertClaim === null && $job->AlertRetryAt === null, "Recovery clears the $case deadline state");
    if ($handoff === null) {
        // No handoff changed the row. Only the first completion can invalidate this scan.
        check(cronHeartbeatClaimAlert($expired) === null, 'A deadline snapshot cannot claim a recovered job');
    }
    $accept = true;
    $GLOBALS['__cronRun'][$slug] = $latest;
    check(cronBeat($slug, 'fail') && cronHeartbeatRunAlerts() === 1 && cronHeartbeatRunAlerts() === 0 &&
        mailAttempts() === $prior + 1, "A new failure alerts exactly once after $case deadline recovery");
    check(cronBeat($slug, 'ok'), 'Resolve the new failure');
}

// A newer start and the most recent completed result are independent signals.
cronGuard(['slug' => 'busy']);
$first = $GLOBALS['__cronRun']['busy'];
cronGuard(['slug' => 'busy']);
$second = $GLOBALS['__cronRun']['busy'];
$GLOBALS['__cronRun']['busy'] = $first;
check(cronBeat('busy', 'fail'), 'First overlapping run reports failure');
$job = heartbeatJob('busy');
check($job->stale && $job->LastStatus === 'started' && (int) $job->LatestRunId === $second &&
    $job->LastOutcome === 'fail', 'A newer unfinished run cannot mask a failure');
cronGuard(['slug' => 'busy']);
$third = $GLOBALS['__cronRun']['busy'];
$oldSnapshot = heartbeatJob('busy');
$GLOBALS['__cronRun']['busy'] = $second;
check(cronBeat('busy', 'ok'), 'Second overlapping run completes');
$job = heartbeatJob('busy');
check(!$job->stale && $job->LastStatus === 'started' && (int) $job->LatestRunId === $third &&
    $job->LastOutcome === 'ok', 'An overlapping completion can recover a job while the next run is in progress');
check(cronHeartbeatClaimAlert($oldSnapshot) === null, 'Recovery invalidates a stale scan even with the same latest start');
$GLOBALS['__cronRun']['busy'] = $third;
cronBeat('busy', 'ok');

// Two independently started runs finish out of order.
cronGuard(['slug' => 'parallel']);
$older = $GLOBALS['__cronRun']['parallel'];
cronGuard(['slug' => 'parallel']);
cronBeat('parallel', 'fail');
$GLOBALS['__cronRun']['parallel'] = $older;
check(cronBeat('parallel', 'ok') && heartbeatJob('parallel')->stale,
    'A late completion cannot clear a newer failure');
$accept = 'timeout';
$prior = mailAttempts();
check(cronHeartbeatRunAlerts() === 0 && cronHeartbeatRunAlerts() === 0 && mailAttempts() === $prior + 1,
    'An unknown mail outcome stays unconfirmed and is not blindly retried');
check(!empty(heartbeatJob('parallel')->AlertClaim) && !(int) heartbeatJob('parallel')->Alerted,
    'An uncertain handoff is distinct from a confirmed alert');
cronBeat('parallel', 'ok');
check(empty(heartbeatJob('parallel')->AlertClaim), 'Success closes an uncertain incident');

// UserSpice 6.2.1 passes the quoted table name to its insert logger.
sql('CREATE TABLE fixture_logs (id INT AUTO_INCREMENT PRIMARY KEY, note VARCHAR(255)) AUTO_INCREMENT=80000');
$db->setLogging(true, ['cron_heartbeat_runs', '`cron_heartbeat_runs`']);
check($db->insert('cron_heartbeat_runs', ['CronSlug' => 'trace-control', 'Status' => 'ok', 'RunAt' => date('Y-m-d H:i:s')])
    && sql('SELECT id FROM fixture_logs WHERE id = 80000')->count() === 1, 'History insert tracing is active');
$slug = cronGuard(['slug' => 'traced']);
$id = (int) cronHeartbeatRuns($slug)[0]->id;
check($id < 80000 && (int) heartbeatJob($slug)->LatestRunId === $id && cronBeat($slug, 'fail')
    && cronHeartbeatRuns($slug)[0]->Status === 'fail' && (int) heartbeatJob($slug)->LastOutcomeId === $id,
    'A trace log ID cannot replace the guarded run ID');
check(cronBeat($slug, 'ok') && !heartbeatJob($slug)->stale &&
    heartbeatJob($slug)->LastOutcomeId === cronHeartbeatRuns($slug)[0]->id, 'A traced standalone beat recovers the job');
$db->setLogging(false);
echo "PASS Guarded and standalone beats with offset UserSpice trace IDs\n";

// Several live requests can outlast the history window. Only their original
// starts may supply a result, and start order still decides which result wins.
$slug = 'long-running';
check($db->beginTransaction(), 'Start caller transaction');
cronGuard(['slug' => $slug]);
$rolledBack = $GLOBALS['__cronRun'][$slug];
check($db->inTransaction() && $db->rollBack(), 'The caller can roll back its own guard');
foreach (['stale', 'failure', 'recovery'] as $name) {
    cronGuard(['slug' => $slug]);
    $pending[$name] = $GLOBALS['__cronRun'][$slug];
}
$other = cronGuard(['slug' => 'other-job']);
$foreign = $GLOBALS['__cronRun'][$other];
for ($i = 0; $i < 50; ++$i) {
    cronGuard(['slug' => $slug]);
    cronGuard(['slug' => $other]);
}
$history = cronHeartbeatRuns($slug, 200);
check(count($history) === 50 && (int) end($history)->id > $foreign && count(cronHeartbeatRuns($other, 200)) === 50,
    'Even unfinished runs are pruned to the newest 50 per job');
$latest = $history[0]->id;
$before = heartbeatJob($slug);
foreach ([$foreign, $rolledBack, $latest + 100, 0] as $invalid) {
    $GLOBALS['__cronRun'][$slug] = $invalid;
    check(!cronBeat($slug, 'fail') && heartbeatJob($slug) == $before, 'Reject invalid or foreign run IDs');
}
$GLOBALS['__cronRun'][$slug] = $pending['failure'];
check(cronBeat($slug, 'fail'), 'A pruned run can report failure');
$job = heartbeatJob($slug);
check($job->stale && $job->LastStatus === 'started' && $job->LatestRunId === $latest &&
    (int) $job->LastOutcomeId === $pending['failure'] && $job->LastOutcome === 'fail' && $job->LastCompletedAt !== null,
    'An unfinished successor does not hide a pruned failure');
$accept = true;
check(cronHeartbeatRunAlerts() === 1 && (int) heartbeatJob($slug)->Alerted === 1, 'A pruned failure triggers an alert');
$failed = heartbeatJob($slug);
$GLOBALS['__cronRun'][$slug] = $pending['failure'];
check(!cronBeat($slug, 'ok') && heartbeatJob($slug) == $failed, 'A duplicate cannot undo a pruned failure');
$GLOBALS['__cronRun'][$slug] = $pending['stale'];
cronBeat($slug, 'ok');
check(heartbeatJob($slug) == $failed, 'An older pruned success cannot clear a newer failure');
$GLOBALS['__cronRun'][$slug] = $pending['recovery'];
check(cronBeat($slug, 'ok'), 'A pruned run can report recovery');
$job = heartbeatJob($slug);
check(!$job->stale && !(int) $job->Alerted && (int) $job->LastOutcomeId === $pending['recovery'] &&
    $job->LastOutcome === 'ok' && $job->LatestRunId === $latest && (int) $job->Runs === 53 &&
    cronHeartbeatRuns($slug, 200) == $history, 'Recovery preserves newer starts without recreating old history');
echo "PASS Late failure, alert, recovery and invalid completions after history pruning\n";

// Earlier beta builds already marked 00001 and put denial IDs in the result column.
cronBeat('beta-blocked', 'blocked');
cronBeat('beta-cleared', 'blocked');
sql("UPDATE cron_heartbeat SET LastOutcomeId = BlockedRunId, LatestRunId = BlockedRunId,
    LastOutcome = 'blocked', Alerted = 1 WHERE CronSlug IN ('beta-blocked', 'beta-cleared')");
cronGuard(['slug' => 'beta-cleared']);
sql("UPDATE cron_heartbeat SET LastOutcome = NULL WHERE CronSlug = 'beta-cleared'");
sql('ALTER TABLE cron_heartbeat DROP BlockedRunId');
lifecycle('migrate');
$blocked = heartbeatJob('beta-blocked');
$cleared = heartbeatJob('beta-cleared');
check($blocked->stale && $blocked->Alerted && $blocked->BlockedRunId === cronHeartbeatRuns('beta-blocked')[0]->id &&
    $blocked->LastOutcomeId === null && $blocked->LastOutcome === null && !$cleared->stale &&
    $cleared->LastOutcomeId === null && $cleared->BlockedRunId === null &&
    (int) $cleared->LatestRunId === $GLOBALS['__cronRun']['beta-cleared'],
    'Reapplying the beta keeps active and cleared denials separate from genuine outcomes');

// Simulate the old schema and an already alerted failure. Preserve history and custom widgets.
$widget = $abs_us_root . '/usersc/widgets/cronheartbeat/widget.php';
file_put_contents($widget, '<?php // Custom dashboard');
sql("ALTER TABLE cron_heartbeat DROP LatestRunId, DROP LastOutcomeId, DROP BlockedRunId, DROP LastOutcome, DROP LastCompletedAt, DROP AlertRetryAt, DROP AlertClaim");
sql("UPDATE cron_heartbeat SET LastStatus = 'fail', Alerted = 1 WHERE CronSlug = 'delivery'");
sql("UPDATE cron_heartbeat SET LastStatus = 'blocked', Alerted = 1 WHERE CronSlug = 'signal-only'");
sql("UPDATE us_plugins SET updates = '[]' WHERE plugin = 'cronheartbeat'");
$priorRuns = count(cronHeartbeatRuns('delivery'));
lifecycle('migrate');
lifecycle('migrate');
check(file_get_contents($widget) === '<?php // Custom dashboard' && count(cronHeartbeatRuns('delivery')) === $priorRuns,
    'Upgrade retains custom widget and run history');
check(heartbeatJob('signal-only')->stale, 'Migration retains old blocked attempts');
cronGuard(['slug' => 'signal-only']);
check(!heartbeatJob('signal-only')->stale && !(int) heartbeatJob('signal-only')->Alerted,
    'An old gate denial is not evidence that the job reports completion');
cronGuard(['slug' => 'delivery']);
check(heartbeatJob('delivery')->stale && (int) heartbeatJob('delivery')->Alerted === 1,
    'Upgrade retains a failed status and previously accepted alert through restart');
cronBeat('delivery', 'ok');

$campaigns = getenv('US_TEST_CAMPAIGNS');
if ($campaigns) {
    $dir = $abs_us_root . '/usersc/plugins/campaigns/files';
    check(mkdir($dir, 0700, true) && copy($campaigns . '/files/cron_send.php', $dir . '/cron_send.php'),
        'Stage the Campaigns cron entry point');
    foreach (['fail' => 1, 'ok' => 0] as $status => $exit) {
        $process = proc_open([PHP_BINARY, __FILE__, 'worker', $status], [1 => ['pipe', 'w']], $pipes);
        check($process !== false, 'Launch Campaigns worker');
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        check(proc_close($process) === $exit, "Campaigns exit for $status: $output");
        $job = heartbeatJob('campaigns-send');
        $history = cronHeartbeatRuns('campaigns-send');
        $expected = $status === 'fail' ? 1 : 2;
        check((int) $job->Runs === $expected && count($history) === $expected &&
            $job->LastStatus === $status && $history[0]->Status === $status &&
            (bool) $job->stale === ($status === 'fail') && strpos($output, $history[0]->Note) !== false,
            "Campaigns records one final $status heartbeat and summary per execution");
    }
    echo "PASS Campaigns cron integration with simulated queue\n";
} else {
    echo "SKIP Campaigns integration. Set US_TEST_CAMPAIGNS to the Campaigns plugin root.\n";
}
echo "PASS Cron Heartbeat lifecycle, outage alerts and recovery. All mail was simulated.\n";
