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
    public static function getClientIp() { return '127.0.0.1'; }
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

function email($to, $subject, $body)
{
    global $accept;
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

if ($worker && in_array($argv[2], ['pause', 'check'], true)) {
    $accept = $argv[2] === 'pause' ? 'pause' : true;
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
cronGuard(['slug' => 'delivery']);
cronBeat('delivery', 'ok');
$job = heartbeatJob('delivery');
check(!$job->stale && !(int) $job->Alerted, 'Confirmed recovery clears the alert');
cronGuard(['slug' => 'delivery']);
cronBeat('delivery', 'fail');
check(cronHeartbeatRunAlerts() === 1 && mailAttempts() === 3, 'A new outage receives a new alert');
check(cronHeartbeatRunAlerts() === 0 && mailAttempts() === 3, 'Repeated scans do not repeat accepted alerts');

// Stale detection must not drift forward when an outcome-reporting job keeps crashing.
cronBeat('delivery', 'ok');
sql("UPDATE cron_heartbeat SET ExpectedMins = 1, LastCompletedAt = ? WHERE CronSlug = 'delivery'",
    [date('Y-m-d H:i:s', time() - 300)]);
cronGuard(['slug' => 'delivery']);
check(heartbeatJob('delivery')->stale, 'An uncompleted restart cannot hide a missed deadline');
cronBeat('delivery', 'ok');

// A separate request can be denied while a job is reporting its very first result.
foreach (['fail', 'ok'] as $result) {
    $slug = cronGuard(['slug' => 'first-result-' . $result]);
    $running = $GLOBALS['__cronRun'][$slug];
    unset($GLOBALS['__cronRun'][$slug]);
    cronBeat($slug, 'blocked');
    sql('UPDATE cron_heartbeat SET Alerted = 1 WHERE CronSlug = ?', [$slug]);
    $GLOBALS['__cronRun'][$slug] = $running;
    check(cronBeat($slug, $result) && heartbeatJob($slug)->LastStatus === 'blocked',
        'An older result cannot erase a newer denial');
    cronGuard(['slug' => $slug]);
    $job = heartbeatJob($slug);
    check($job->stale && (int) $job->Alerted === 1 && $job->LastCompletedAt !== null,
        'A denial overlapping the first result cannot turn a reporting job into a signal-only job');
    check(cronBeat($slug, 'ok') && !heartbeatJob($slug)->stale, 'A newer completed run resolves the denial');
}

// Reverse the order: an allowed start clears the denial before the first result arrives.
foreach (['ok', 'fail'] as $result) {
    $slug = cronGuard(['slug' => 'cleared-denial-' . $result]);
    $first = $GLOBALS['__cronRun'][$slug];
    unset($GLOBALS['__cronRun'][$slug]);
    $prior = mailAttempts();
    check(cronBeat($slug, 'blocked') && cronHeartbeatRunAlerts() === 1 && mailAttempts() === $prior + 1,
        'The denial triggers one accepted alert');
    $denied = heartbeatJob($slug)->LastOutcomeId;
    cronGuard(['slug' => $slug]);
    $latest = $GLOBALS['__cronRun'][$slug];
    $GLOBALS['__cronRun'][$slug] = $first;
    check(cronBeat($slug, $result), 'The first run reports its late result');
    $job = heartbeatJob($slug);
    check(cronHeartbeatRunAlerts() === 0 && mailAttempts() === $prior + 1,
        "A late $result cannot alert again for a cleared denial");
    check(!$job->stale && !(int) $job->Alerted && $job->LastCompletedAt !== null && $job->LastOutcome === null &&
        $job->LastOutcomeId === $denied && (int) $job->LatestRunId === $latest && $job->LastStatus === 'started',
        'Completion tracking begins without reviving the denial or replacing the newer start');
    $GLOBALS['__cronRun'][$slug] = $latest;
    check(cronBeat($slug, 'fail') && cronHeartbeatRunAlerts() === 1 && mailAttempts() === $prior + 2,
        'A failure from the newer run triggers its own alert');
    check(cronBeat($slug, 'ok') && !heartbeatJob($slug)->stale, 'A subsequent success recovers the job');
}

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

// Simulate the old schema and an already alerted failure. Preserve history and custom widgets.
$widget = $abs_us_root . '/usersc/widgets/cronheartbeat/widget.php';
file_put_contents($widget, '<?php // Custom dashboard');
sql("ALTER TABLE cron_heartbeat DROP LatestRunId, DROP LastOutcomeId, DROP LastOutcome, DROP LastCompletedAt, DROP AlertRetryAt, DROP AlertClaim");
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
