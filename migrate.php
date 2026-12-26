<?php

// Called by the UserSpice updater as well as activation. The prior version of
// functions.php may already be loaded on the update request.
include __DIR__ . '/plugin_info.php';
if (!in_array($user->data()->id, $master_account) || !pluginActive($plugin_name, true)) {
    return;
}

$db = DB::getInstance();
$registration = $db->query('SELECT id, updates FROM us_plugins WHERE plugin = ?', [$plugin_name])->first();
$updates = $registration && $registration->updates != '' ? json_decode($registration->updates, true) : [];
if (!$registration || !is_array($updates)) {
    usError('Cron Heartbeat could not read its update history.');
    return;
}
$fields = [
    'LatestRunId' => 'BIGINT UNSIGNED NULL',
    'LastOutcomeId' => 'BIGINT UNSIGNED NULL',
    'BlockedRunId' => 'BIGINT UNSIGNED NULL',
    'LastCompletedAt' => 'DATETIME NULL',
    'LastOutcome' => 'VARCHAR(40) NULL',
    'AlertRetryAt' => 'DATETIME NULL',
    'AlertClaim' => 'CHAR(32) NULL',
];
$columns = $db->query('SHOW COLUMNS FROM cron_heartbeat')->results();
if ($db->error() || !$columns) {
    usError('Cron Heartbeat could not inspect the jobs table.');
    return;
}
$missing = array_diff_key($fields, array_flip(array_column($columns, 'Field')));
if ($missing) {
    $changes = [];
    foreach ($missing as $field => $type) {
        $changes[] = "ADD COLUMN $field $type";
    }
    $db->query('ALTER TABLE cron_heartbeat ' . implode(', ', $changes));
    if ($db->error()) {
        usError('Cron Heartbeat could not update the jobs table. Retry the migration.');
        return;
    }
}
// Earlier beta builds also marked 00001. They used a denied request as
// LastOutcomeId, including after a signal-only start cleared the denial.
if (in_array('00001', $updates, true)) {
    $db->query("UPDATE cron_heartbeat SET
        BlockedRunId = IF(LastOutcome = 'blocked', LastOutcomeId, NULL),
        LatestRunId = IF(LatestRunId = LastOutcomeId, NULL, LatestRunId),
        LastOutcomeId = NULL, LastOutcome = NULL
        WHERE LastOutcomeId IS NOT NULL AND (LastOutcome = 'blocked' OR LastOutcome IS NULL)");
    if ($db->error()) {
        usError('Cron Heartbeat could not separate blocked attempts. Retry the migration.');
        return;
    }
}
// Old guards recorded ok. A denial records a blocked attempt but no job completion.
$db->query("UPDATE cron_heartbeat SET LastOutcome = LastStatus, LastCompletedAt = LastRun
    WHERE LastStatus = 'fail' AND LastOutcome IS NULL");
if ($db->error()) {
    usError('Cron Heartbeat could not preserve previous failures. Retry the migration.');
    return;
}

// Refresh the separately installed widget only when it is a stock copy.
$widget = $abs_us_root . $us_url_root . 'usersc/widgets/cronheartbeat/widget.php';
$source = __DIR__ . '/assets/widget/widget.php';
if (is_file($widget) && !is_link($widget)) {
    $current = @file_get_contents($widget);
    $stock = [
        '9873b071a0c14f3c65157eef3e24960873155bd6ec30a4f991393952b3edbaa5', // 1.0.0
        'bafc45f61f6c352789b3c0b8e1936c0084871226d452de34686b8896d6ec1d3e', // Earlier beta
    ];
    if ($current !== false && in_array(hash('sha256', str_replace("\r\n", "\n", $current)), $stock, true)) {
        $temp = $widget . '.' . bin2hex(random_bytes(8)) . '.tmp';
        if (!@copy($source, $temp) || !@rename($temp, $widget)) {
            if (is_file($temp)) {
                @unlink($temp);
            }
            usError('Cron Heartbeat could not update the dashboard widget. Retry the migration.');
            return;
        }
    } elseif ($current !== @file_get_contents($source)) {
        usError('The existing Cron Heartbeat widget was preserved. Check how it displays unfinished runs.');
    }
}
if (in_array('00001', $updates, true)) {
    return;
}
$updates[] = '00001';
if (!$db->update('us_plugins', $registration->id, ['updates' => json_encode($updates), 'last_check' => date('Y-m-d H:i:s')])) {
    usError('Cron Heartbeat could not record the update. Retry the migration.');
}
