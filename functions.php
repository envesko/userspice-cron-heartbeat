<?php
/**
 * Cron Heartbeat - global helpers (Envesko).
 * Auto-loaded by UserSpice (users/helpers/helpers.php) for every active plugin.
 * Fail-silent throughout: a missing table or bad config must never break a job.
 *
 * Relationship to UserSpice core:
 *   - Core's built-in Cron Manager (the `crons` table + users/cron/cron.php) schedules and logs its
 *     OWN jobs to `crons_logs`. Cron Heartbeat is for EXTERNAL / scheduler-driven cron files
 *     (anything that calls cronBeat()), which core does not track.
 *   - Core gates those jobs with a single `settings.cron_ip` (+127.0.0.1). This plugin UNIONS that
 *     value with its own allowlist - it never overrides or rewrites settings.cron_ip.
 */

if (!defined('CRONHEARTBEAT_META_MAX')) {
    define('CRONHEARTBEAT_META_MAX', 16000); // clamp metadata JSON to bound table growth
}

if (!function_exists('cronHeartbeatConfig')) {
    function cronHeartbeatConfig()
    {
        global $db;
        static $cfg = null;
        if ($cfg !== null) {
            return $cfg ?: null;
        }
        try {
            $q = $db->query('SELECT * FROM cron_heartbeat_config WHERE id = 1');
            $cfg = $q->count() ? $q->first() : false;
        } catch (Exception $e) {
            $cfg = false;
        }
        return $cfg ?: null;
    }
}

if (!function_exists('cronGuardAllowedIps')) {
    /**
     * Effective allowlist = loopback ∪ settings.cron_ip ∪ plugin AllowedIps.
     * Returns ['ips' => [...], 'open' => bool]. 'open' is true ONLY when the admin has explicitly
     * enabled OpenAccess - otherwise the gate is CLOSED by default (loopback/cron_ip/allowlist only).
     */
    function cronGuardAllowedIps()
    {
        global $settings;
        $ips = ['127.0.0.1', '::1'];

        if (isset($settings) && !empty($settings->cron_ip)) {
            $ips[] = trim($settings->cron_ip);
        }
        $cfg = cronHeartbeatConfig();
        if ($cfg && trim((string)$cfg->AllowedIps) !== '') {
            foreach (array_filter(array_map('trim', explode(',', $cfg->AllowedIps))) as $ip) {
                $ips[] = $ip;
            }
        }
        $open = $cfg ? ((int)$cfg->OpenAccess === 1) : false;
        return ['ips' => array_values(array_unique($ips)), 'open' => $open];
    }
}

// Track the newest start separately from the newest run with a result.
// An overlapping job can report a result while its successor is still working.
if (!function_exists('cronHeartbeatRecordRun')) {
    function cronHeartbeatRecordRun($slug, $status, $note, $metadata, $openId = null, $provisional = false)
    {
        global $db;
        // A guard and its beat share a request, even if other requests prune the row.
        static $committedStarts = [];
        if ($openId !== null && (!is_int($openId) || $openId < 1)) {
            return false;
        }
        $now = date('Y-m-d H:i:s');
        $started = $status === 'started';
        $ownsTransaction = false;
        try {
            if (!$db->inTransaction()) {
                $ownsTransaction = $db->beginTransaction();
                if (!$ownsTransaction) {
                    return false;
                }
            }
            if ($openId) {
                $runId = $openId;
                $db->query("UPDATE cron_heartbeat_runs SET Status = ?, Note = ?, Metadata = ?, RunAt = ?
                    WHERE id = ? AND CronSlug = ? AND Status = 'started'", [$status, $note, $metadata, $now, $runId, $slug]);
                if ($db->error()) {
                    return false;
                }
                if ($provisional && $db->count() === 0) {
                    // Only a restored start belongs to the retry. Otherwise record a new run.
                    $openId = null;
                } elseif ($db->count() === 0) {
                    // A missed update could also be a duplicate or a different job.
                    // Only accept our own start, older than all retained history.
                    if (($committedStarts[$runId] ?? null) !== $slug || $started) {
                        return false;
                    }
                    $db->query('SELECT id FROM cron_heartbeat_runs WHERE CronSlug = ? ORDER BY id LIMIT 1 FOR UPDATE', [$slug]);
                    if ($db->error() || !$db->count() || (int)$db->first()->id <= $runId) {
                        return false;
                    }
                }
            }
            if (!$openId) {
                // Serialize starts on the unique slug before allocating a history ID.
                $db->query('INSERT INTO cron_heartbeat (CronSlug, Runs) VALUES (?, 1)
                    ON DUPLICATE KEY UPDATE Runs = Runs + 1', [$slug]);
                if ($db->error()) {
                    return false;
                }
                // DB::insert() can trace to logs on this connection before lastId().
                $db->query('INSERT INTO cron_heartbeat_runs (CronSlug, RunAt, Status, Note, Metadata)
                    VALUES (?, ?, ?, ?, ?)', [$slug, $now, $status, $note, $metadata]);
                $runId = (int)$db->lastId();
                if ($db->error() || $runId < 1) {
                    return false;
                }
            }

            if ($status === 'blocked') {
                // A denial has its own row, never an authorized start or result ID.
                // Keep an open start's time in case an older run reports first.
                $fields = "BlockedRunId = ?, LastStatus = 'blocked', LastNote = ?,
                    LastRun = IF(LatestRunId > COALESCE(LastOutcomeId, 0), LastRun, ?)";
                $params = [$runId, $note, $now];
            } elseif ($openId) {
                // A newer authorized run without a result is still in progress,
                // even if a denial was the most recent event on the dashboard.
                $fields = "LastRun = IF(LatestRunId = ?, ?, LastRun),
                    LastStatus = IF(LatestRunId = ?, ?, 'started'),
                    LastNote = IF(LatestRunId = ?, ?, '')";
                $params = [$runId, $now, $runId, $status, $runId, $note];
            } else {
                $fields = 'LastRun = ?, LastStatus = ?, LastNote = ?, LatestRunId = ?';
                $params = [$now, $status, $note, $runId];
            }
            if ($started) {
                // Until the first completion, an allowed start is a recovery signal.
                $fields .= ', BlockedRunId = IF(LastCompletedAt IS NULL, NULL, BlockedRunId),
                    Alerted = IF(LastCompletedAt IS NULL, 0, Alerted),
                    AlertClaim = IF(LastCompletedAt IS NULL, NULL, AlertClaim),
                    AlertRetryAt = IF(LastCompletedAt IS NULL, NULL, AlertRetryAt)';
            } elseif ($status !== 'blocked') {
                $fields .= ', LastOutcomeId = ?, LastOutcome = ?, LastCompletedAt = ?';
                $params[] = $runId;
                $params[] = $status;
                $params[] = $now;
                if ($status === 'ok') {
                    $fields .= ', BlockedRunId = NULL, Alerted = 0, AlertClaim = NULL, AlertRetryAt = NULL';
                }
            }
            $params[] = $slug;
            $where = 'CronSlug = ?';
            if ($openId) {
                // Only a newer authorized result can supersede this one.
                $where .= ' AND (LastOutcomeId IS NULL OR LastOutcomeId < ?)';
                $params[] = $runId;
            }
            $db->query("UPDATE cron_heartbeat SET $fields WHERE $where", $params);
            if ($db->error() || ($ownsTransaction && !$db->commit())) {
                return false;
            }
            if ($openId) {
                unset($committedStarts[$runId]);
            } else {
                // A caller-owned transaction could still roll back the start.
                if ($started && $ownsTransaction) {
                    $committedStarts[$runId] = $slug;
                }
                cronHeartbeatPrune($slug);
            }
            return $runId;
        } catch (Throwable $e) {
            return false;
        } finally {
            if ($ownsTransaction && $db->inTransaction()) {
                $db->rollBack();
            }
        }
    }
}

if (!function_exists('cronBeat')) {
    /**
     * Record that a job ran. ONE execution = ONE run-history row (cronGuard opens it, cronBeat
     * finalizes that row if still retained). $metadata: optional array/object stored as JSON (clamped), inspectable
     * in the admin UI like the UserSpice Logs metadata viewer.
     */
    function cronBeat($slug, $status = 'ok', $note = '', $metadata = null)
    {
        global $db;

        // Only cronGuard opens a start. Its blocked attempts stay separate from results.
        if (!in_array($status, ['ok', 'fail', 'blocked'], true)) {
            return false;
        }
        $slug = preg_replace('/[^A-Za-z0-9_\-.]/', '', (string)$slug);
        if ($slug === '') {
            return false;
        }
        $note = substr((string)$note, 0, 255);

        $metaJson = null;
        if ($metadata !== null) {
            $metaJson = is_string($metadata) ? $metadata : json_encode($metadata, JSON_UNESCAPED_SLASHES);
            if (strlen((string)$metaJson) > CRONHEARTBEAT_META_MAX) {
                $metaJson = json_encode(['_truncated' => true, 'original_bytes' => strlen((string)$metaJson)]);
            }
        }

        $openId = $status === 'blocked' ? null
            : ($GLOBALS['__cronRun'][$slug] ?? $GLOBALS['__cronProvisionalRun'][$slug] ?? null);
        $provisional = $openId !== null && !isset($GLOBALS['__cronRun'][$slug]);
        if (!cronHeartbeatRecordRun($slug, $status, $note, $metaJson, $openId, $provisional)) {
            return false;
        }
        if ($openId !== null) {
            unset($GLOBALS['__cronRun'][$slug]);
            // A caller rollback can restore the start even after a successful beat.
            if ($db->inTransaction()) {
                $GLOBALS['__cronProvisionalRun'][$slug] = $openId;
            } else {
                unset($GLOBALS['__cronProvisionalRun'][$slug]);
            }
        }
        return true;
    }
}

if (!function_exists('cronHeartbeatPrune')) {
    /** Keep only the most recent N run rows per slug to bound table growth. */
    function cronHeartbeatPrune($slug, $keep = 50)
    {
        global $db;
        $keep = max(1, (int)$keep);
        try {
            $db->query(
                'DELETE FROM cron_heartbeat_runs WHERE CronSlug = ? AND id NOT IN
                 (SELECT id FROM (SELECT id FROM cron_heartbeat_runs WHERE CronSlug = ? ORDER BY id DESC LIMIT ' . $keep . ') keep)',
                [$slug, $slug]
            );
        } catch (Exception $e) {
        }
    }
}

if (!function_exists('cronGuard')) {
    /**
     * Gate + heartbeat for a cron endpoint. FIRST line of a cron file:
     *
     *   require_once '../../users/init.php';
     *   $slug = cronGuard(['slug' => 'my-job']);
     *   // ... work ...
     *   cronBeat($slug, 'ok', 'done', ['processed' => 12]);
     *
     * Options:
     *   slug      string  job id (defaults to the cron file's folder name)
     *   admin_ok  bool    allow a logged-in master/perm-2 admin to run it from a browser
     *
     * Access rules (in order):
     *   1. A matching secret (config CronSecret) supplied via ?key=… (web) or CRON_KEY env / key=…
     *      argv (CLI) always passes - this is the recommended path for php-cli schedulers where the
     *      IP gate is meaningless.
     *   2. Otherwise the client IP must be in the effective allowlist
     *      (loopback ∪ settings.cron_ip ∪ plugin allowlist), UNLESS OpenAccess is enabled.
     *   3. admin_ok lets a logged-in master run it in a browser for testing.
     */
    function cronGuard($opts = [])
    {
        global $user;

        $slug = isset($opts['slug']) && $opts['slug'] !== ''
            ? $opts['slug']
            : basename(dirname((string)Server::get('SCRIPT_FILENAME')));
        $slug = preg_replace('/[^A-Za-z0-9_\-.]/', '', (string)$slug);
        if ($slug === '') {
            $slug = 'unknown';
        }

        $cfg = cronHeartbeatConfig();
        $secret = $cfg && !empty($cfg->CronSecret) ? (string)$cfg->CronSecret : '';

        // 1) secret path (works under CLI + web)
        $secretOk = false;
        if ($secret !== '') {
            $provided = '';
            if (PHP_SAPI === 'cli') {
                $provided = (string)getenv('CRON_KEY');
                if ($provided === '' && isset($GLOBALS['argv'])) {
                    foreach ($GLOBALS['argv'] as $arg) {
                        if (strpos($arg, 'key=') === 0) {
                            $provided = substr($arg, 4);
                        }
                    }
                }
            } else {
                $provided = (string)Input::get('key');
            }
            if ($provided !== '' && hash_equals($secret, $provided)) {
                $secretOk = true;
            }
        }

        // 2) IP path
        $ipOk = false;
        if (!$secretOk) {
            $allow = cronGuardAllowedIps();
            $ip = Server::getClientIp();
            $ipOk = $allow['open'] ? true : in_array($ip, $allow['ips'], true);
        }

        // 3) admin path
        $adminOk = !empty($opts['admin_ok'])
            && isset($user) && $user->isLoggedIn()
            && hasPerm([2], $user->data()->id);

        if (!$secretOk && !$ipOk && !$adminOk) {
            $ip = Server::getClientIp();
            cronBeat($slug, 'blocked', 'IP ' . $ip . ' not allowed', ['ip' => $ip]);
            if (function_exists('logger')) {
                logger(1, 'CronHeartbeat', "Blocked cron '$slug' from $ip");
            }
            http_response_code(403);
            exit('Forbidden');
        }

        // A new authorized execution supersedes any retry, even if its start write fails.
        unset($GLOBALS['__cronRun'][$slug], $GLOBALS['__cronProvisionalRun'][$slug]);
        $runId = cronHeartbeatRecordRun($slug, 'started', '', null);
        if ($runId) {
            $GLOBALS['__cronRun'][$slug] = $runId;
        }
        return $slug;
    }
}

if (!function_exists('cronHeartbeatStaleHours')) {
    function cronHeartbeatStaleHours()
    {
        $cfg = cronHeartbeatConfig();
        $h = $cfg ? (int)$cfg->StaleHours : 25;
        return $h > 0 ? $h : 25;
    }
}

if (!function_exists('cronHeartbeatJobIsStale')) {
    /** Stale if: never run, failed/blocked, or past its threshold. Per-job ExpectedMins wins over the global StaleHours. */
    function cronHeartbeatJobIsStale($row)
    {
        if (empty($row->LastRun) || !empty($row->BlockedRunId)) {
            return true;
        }
        $outcome = $row->LastStatus === 'started' ? ($row->LastOutcome ?? null) : $row->LastStatus;
        if (in_array($outcome, ['fail', 'blocked'], true)) {
            return true;
        }
        $signal = $row->LastStatus === 'started' ? ($row->LastCompletedAt ?? $row->LastRun) : $row->LastRun;
        $ageMin = (time() - strtotime($signal)) / 60;
        if (!empty($row->ExpectedMins) && (int)$row->ExpectedMins > 0) {
            return $ageMin > (int)$row->ExpectedMins * 2; // missed two expected intervals
        }
        return $ageMin > cronHeartbeatStaleHours() * 60;
    }
}

if (!function_exists('cronHeartbeatJobs')) {
    function cronHeartbeatJobs()
    {
        global $db;
        $out = [];
        try {
            $rows = $db->query('SELECT * FROM cron_heartbeat ORDER BY CronSlug ASC')->results();
            foreach ($rows as $r) {
                $r->stale = cronHeartbeatJobIsStale($r);
                $r->ageHours = $r->LastRun ? (time() - strtotime($r->LastRun)) / 3600 : null;
                $out[] = $r;
            }
        } catch (Exception $e) {
        }
        return $out;
    }
}

if (!function_exists('cronHeartbeatRuns')) {
    function cronHeartbeatRuns($slug, $limit = 50)
    {
        global $db;
        $limit = max(1, min(200, (int)$limit));
        try {
            return $db->query('SELECT * FROM cron_heartbeat_runs WHERE CronSlug = ? ORDER BY id DESC LIMIT ' . $limit, [$slug])->results();
        } catch (Exception $e) {
            return [];
        }
    }
}

// Own the handoff before calling email(). No transaction spans a transport call.
// Recovery invalidates the claim, so a late result cannot mark a new outage sent.
if (!function_exists('cronHeartbeatClaimAlert')) {
    function cronHeartbeatClaimAlert($job)
    {
        global $db;
        $claim = bin2hex(random_bytes(16));
        $db->query('UPDATE cron_heartbeat SET AlertClaim = ?
            WHERE id = ? AND Alerted = 0 AND AlertClaim IS NULL
              AND (AlertRetryAt IS NULL OR AlertRetryAt <= UTC_TIMESTAMP())
              AND LatestRunId <=> ? AND LastOutcomeId <=> ? AND BlockedRunId <=> ? AND LastStatus <=> ?
              AND ExpectedMins <=> ? AND LastRun <=> ? AND LastCompletedAt <=> ?',
            [$claim, $job->id, $job->LatestRunId, $job->LastOutcomeId, $job->BlockedRunId, $job->LastStatus,
                $job->ExpectedMins, $job->LastRun, $job->LastCompletedAt]);
        return !$db->error() && $db->count() === 1 ? $claim : null;
    }
}

if (!function_exists('cronHeartbeatRefusalPath')) {
    function cronHeartbeatRefusalPath($claim)
    {
        return sys_get_temp_dir() . '/cronheartbeat-refused-' . hash('sha256', $claim);
    }
}

if (!function_exists('cronHeartbeatSaveRefusal')) {
    // True if saved, false if superseded, null if the database could not confirm the write.
    function cronHeartbeatSaveRefusal($id, $claim, $refusedAt = null)
    {
        global $db;
        try {
            // Store the deadline in UTC so a session clock change cannot alter the five-minute wait.
            $db->query("UPDATE cron_heartbeat SET AlertClaim = NULL,
                AlertRetryAt = TIMESTAMPADD(SECOND, COALESCE(?, UNIX_TIMESTAMP()) + 300, '1970-01-01 00:00:00')
                WHERE id = ? AND AlertClaim = ? AND Alerted = 0", [$refusedAt, $id, $claim]);
            if (!$db->error()) {
                return $db->count() === 1;
            }
        } catch (Throwable $e) {
            // A connection failure can throw instead of setting DB::error().
        }
        return null;
    }
}

if (!function_exists('cronHeartbeatDeferRefusal')) {
    function cronHeartbeatDeferRefusal($id, $claim)
    {
        $refusedAt = time();
        // Retry only the conditional write, never the handoff.
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $saved = cronHeartbeatSaveRefusal($id, $claim, $refusedAt);
            if ($saved !== null) {
                return $saved ? 'refused' : 'superseded';
            }
        }
        // Set the empty marker's mtime before publishing it. A hard link cannot replace an existing marker.
        $staged = @tempnam(sys_get_temp_dir(), 'cronheartbeat-');
        if ($staged === false) {
            return 'refused, retry could not be saved';
        }
        try {
            $published = @touch($staged, $refusedAt) && function_exists('link')
                && @link($staged, cronHeartbeatRefusalPath($claim));
        } finally {
            @unlink($staged);
        }
        return $published ? 'refused, retry pending locally' : 'refused, retry could not be saved';
    }
}

if (!function_exists('cronHeartbeatRecoverRefusal')) {
    function cronHeartbeatRecoverRefusal($job)
    {
        $path = cronHeartbeatRefusalPath($job->AlertClaim);
        clearstatcache(true, $path);
        $refusedAt = @filemtime($path);
        if ($refusedAt === false || is_link($path) || !is_file($path)) {
            return false;
        }
        $saved = cronHeartbeatSaveRefusal($job->id, $job->AlertClaim, $refusedAt);
        if ($saved !== null) {
            @unlink($path);
        }
        // The normal claim checks both the database deadline and the stale snapshot.
        return $saved === true;
    }
}

if (!function_exists('cronHeartbeatRunAlerts')) {
    /** Count accepted alerts only. A transport refusal is eligible again in five minutes. */
    function cronHeartbeatRunAlerts()
    {
        global $db, $settings;
        $cfg = cronHeartbeatConfig();
        if (!$cfg || (int)$cfg->AlertEnabled !== 1 || empty($cfg->AlertEmail) || $db->inTransaction()) {
            return 0;
        }
        $sent = 0;
        foreach (cronHeartbeatJobs() as $j) {
            if (!$j->stale || !empty($j->Alerted)) {
                continue;
            }
            try {
                if (!empty($j->AlertClaim) && !cronHeartbeatRecoverRefusal($j)) {
                    continue;
                }
                $claim = cronHeartbeatClaimAlert($j);
                if (!$claim) {
                    continue;
                }
                $site = $settings->site_name ?? 'UserSpice';
                $subject = "[$site] Cron job '{$j->CronSlug}' is stale";
                $body = "<p>The cron job <strong>" . htmlspecialchars($j->CronSlug) . "</strong> has not checked in as expected.</p>"
                    . "<ul><li>Last run: " . htmlspecialchars((string)$j->LastRun) . "</li>"
                    . "<li>Last status: " . htmlspecialchars((string)$j->LastStatus) . "</li>"
                    . ($j->LastStatus !== 'fail' && $j->LastOutcome === 'fail' ? "<li>Last result: fail</li>" : "")
                    . ($j->LastStatus === 'started' && !empty($j->BlockedRunId) ? "<li>Blocked request</li>" : "")
                    . "<li>Total runs: " . (int)$j->Runs . "</li></ul>"
                    . "<p>Check your scheduler.</p>";
                $ok = function_exists('email') ? email($cfg->AlertEmail, $subject, $body) : false;
                if (!is_bool($ok)) {
                    throw new UnexpectedValueException('Unconfirmed mail result.');
                }
                if ($ok) {
                    ++$sent;
                    $db->query('UPDATE cron_heartbeat SET Alerted = 1, AlertClaim = NULL, AlertRetryAt = NULL
                        WHERE id = ? AND AlertClaim = ?', [$j->id, $claim]);
                    $outcome = $db->error() ? 'result not saved' : 'sent';
                } else {
                    $outcome = cronHeartbeatDeferRefusal($j->id, $claim);
                }
            } catch (Throwable $e) {
                // If handoff may have occurred, retain the claim instead of sending twice.
                $outcome = 'unconfirmed';
            }
            if (function_exists('logger')) {
                logger(0, 'CronHeartbeat', "Stale alert for '{$j->CronSlug}': $outcome");
            }
        }
        return $sent;
    }
}
