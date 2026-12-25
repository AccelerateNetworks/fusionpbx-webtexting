#!/usr/bin/env php
<?php
declare(strict_types=1);

// CLI-only dispatcher for unanswered incoming SMS email alerts (#54).
// Deploy as a 1-minute (or 5-minute) cron job or systemd timer on the FusionPBX host:
//   */2 * * * * www-data /usr/bin/php /var/www/fusionpbx/app/webtexting/scripts/process-unanswered-email-alerts.php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "Forbidden";
    exit(1);
}

$appRoot = dirname(__DIR__);
$fusionRoot = dirname(__DIR__, 3); // /var/www/fusionpbx

$_SERVER['DOCUMENT_ROOT'] = $fusionRoot;
set_include_path(get_include_path() . PATH_SEPARATOR . $fusionRoot);
chdir($fusionRoot);

require_once $appRoot . '/vendor/autoload.php';
require_once $fusionRoot . '/resources/require.php';
require_once $appRoot . '/src/Canonical.php';
require_once $appRoot . '/src/VoicemailAutoProvisioner.php';
require_once $appRoot . '/src/UnansweredAlertHelper.php';

$db = new database;

$lockKey = UnansweredAlertHelper::WORKER_ADVISORY_LOCK_KEY;
$lockAcquired = $db->select("SELECT pg_try_advisory_lock({$lockKey}) AS locked", [], 'column');
if ($lockAcquired === false) {
    $msg = is_array($db->message ?? null) ? json_encode($db->message) : (string)($db->message ?? 'unknown');
    error_log("webtexting unanswered-alerts worker: failed to acquire advisory lock: " . $msg);
    fwrite(STDERR, "webtexting unanswered-alerts worker: advisory lock error: {$msg}\n");
    exit(1);
}
$isLocked = ($lockAcquired === true || $lockAcquired === 't' || $lockAcquired === 'true' || $lockAcquired === 1 || $lockAcquired === '1');
if (!$isLocked) {
    exit(0);
}
register_shutdown_function(static function () use ($db, $lockKey): void {
    try {
        $db->select("SELECT pg_advisory_unlock({$lockKey})", [], 'column');
    } catch (\Throwable $ignored) {
        // Released automatically when DB connection closes.
    }
});

if ($db->execute(UnansweredAlertHelper::markStuckProcessingFailedSql(), []) === false) {
    $msg = is_array($db->message ?? null) ? json_encode($db->message) : (string)($db->message ?? 'unknown');
    error_log("webtexting unanswered-alerts worker: stuck-processing sweep failed: " . $msg);
}
if ($db->execute(UnansweredAlertHelper::pruneOldLogRowsSql(), []) === false) {
    $msg = is_array($db->message ?? null) ? json_encode($db->message) : (string)($db->message ?? 'unknown');
    error_log("webtexting unanswered-alerts worker: log pruning failed: " . $msg);
}

// Record worker heartbeat so the UI can detect if the cron/systemd timer is not yet scheduled (#54)
try {
    $hbNow = gmdate('Y-m-d\TH:i:s\Z');
    $hbKey = UnansweredAlertHelper::WORKER_HEARTBEAT_SETTING;
    $updatedHb = $db->select(
        "UPDATE webtexting_settings SET value = :val WHERE setting = :key RETURNING setting",
        ['val' => $hbNow, 'key' => $hbKey],
        'row'
    );
    if (!is_array($updatedHb) || empty($updatedHb['setting'])) {
        $db->execute(
            "INSERT INTO webtexting_settings (setting, value) VALUES (:key, :val)",
            ['key' => $hbKey, 'val' => $hbNow]
        );
    }
} catch (\Throwable $ignored) {
    // Heartbeat is best-effort
}

$candidates = $db->select(UnansweredAlertHelper::findUnansweredInboundMessagesSql(), [], 'all');
if ($candidates === false) {
    $msg = is_array($db->message ?? null) ? json_encode($db->message) : (string)($db->message ?? 'unknown');
    error_log("webtexting unanswered-alerts worker: candidate query failed: " . $msg);
    fwrite(STDERR, "webtexting unanswered-alerts worker: query failed: {$msg}\n");
    exit(1);
}
if (!is_array($candidates) || empty($candidates)) {
    exit(0);
}

$sentCount = 0;
$skippedCount = 0;
$failedCount = 0;
$exitCode = 0;

$claimFn = static function (string $msgUuid, string $dom, string $ext, string $local, string $remote, string $email) use ($db): bool {
    $row = $db->select(UnansweredAlertHelper::claimAlertLogSql(), [
        'message_uuid' => $msgUuid,
        'domain_uuid' => $dom,
        'extension_uuid' => $ext,
        'local_number' => $local,
        'remote_number' => $remote,
        'recipient_email' => $email,
    ], 'row');
    return is_array($row) && !empty($row['message_uuid']);
};

$cooldownHitFn = static function (string $dom, string $ext, string $local, string $remote, int $mins, string $msgUuid) use ($db): bool {
    $hit = $db->select(UnansweredAlertHelper::cooldownCheckSql($mins), [
        'domain_uuid' => $dom,
        'extension_uuid' => $ext,
        'local_number' => $local,
        'remote_number' => $remote,
        'message_uuid' => $msgUuid,
    ], 'column');
    return !empty($hit);
};

$sendEmailFn = static function (string $domUuid, string $recipient, string $subject, string $html) {
    if (!class_exists('email')) {
        return false;
    }
    $mail = new email(['domain_uuid' => $domUuid]);
    $mail->recipients = $recipient;
    $mail->subject = $subject;
    $mail->body = $html;
    return $mail->send();
};

foreach ($candidates as $row) {
    $msgUuid = is_string($row['message_uuid'] ?? null) ? trim($row['message_uuid']) : '';
    $result = UnansweredAlertHelper::processCandidateMessage(
        $row,
        $sendEmailFn,
        $claimFn,
        $cooldownHitFn
    );

    if (!$result['claimed']) {
        continue;
    }

    if ($result['status'] === 'sent') {
        $sentCount++;
    } elseif ($result['status'] === 'skipped') {
        $skippedCount++;
    } else {
        $failedCount++;
    }

    $updated = $db->execute(
        "UPDATE webtexting_unanswered_alert_log
         SET status = :status,
             error_message = :error_message,
             updated_at = NOW()
         WHERE message_uuid = :message_uuid
           AND status = 'processing'",
        [
            'status' => $result['status'],
            'error_message' => $result['error_message'],
            'message_uuid' => $msgUuid,
        ]
    );
    if ($updated === false) {
        $msg = is_array($db->message ?? null) ? json_encode($db->message) : (string)($db->message ?? 'unknown');
        error_log("webtexting unanswered-alerts worker: failed to finalize log row {$msgUuid}: " . $msg);
        $exitCode = 1;
    }
}

if (($sentCount + $skippedCount + $failedCount) > 0) {
    fwrite(STDOUT, sprintf("webtexting unanswered-alerts worker: sent=%d skipped=%d failed=%d\n", $sentCount, $skippedCount, $failedCount));
}
exit($exitCode);
