#!/usr/bin/env php
<?php
declare(strict_types=1);

// CLI-only dispatcher for automatic missed-call SMS responses (#35).
// Deploy as a 1-minute cron job or systemd timer on the FusionPBX host:
//   * * * * * www-data /usr/bin/php /var/www/fusionpbx/app/webtexting/scripts/process-missed-call-responses.php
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
require_once $appRoot . '/src/OutboundDeliveryHelper.php';
require_once $appRoot . '/src/Messages.php';
require_once $appRoot . '/src/MissedCallResponderHelper.php';
require_once $appRoot . '/providers/accelerate-networks.php';

$db = new database;

// Single-instance advisory lock so overlapping 1-minute ticks never race on cooldown/caps
$lockKey = MissedCallResponderHelper::WORKER_ADVISORY_LOCK_KEY;
$lockAcquired = $db->select("SELECT pg_try_advisory_lock({$lockKey}) AS locked", [], 'column');
if ($lockAcquired === false) {
    $msg = is_array($db->message ?? null) ? json_encode($db->message) : (string)($db->message ?? 'unknown');
    error_log("webtexting missed-call worker: failed to acquire advisory lock: " . $msg);
    fwrite(STDERR, "webtexting missed-call worker: advisory lock error: {$msg}\n");
    exit(1);
}
$isLocked = ($lockAcquired === true || $lockAcquired === 't' || $lockAcquired === 'true' || $lockAcquired === 1 || $lockAcquired === '1');
if (!$isLocked) {
    // Another worker instance is currently active; exit cleanly without racing.
    exit(0);
}
register_shutdown_function(static function () use ($db, $lockKey): void {
    try {
        $db->select("SELECT pg_advisory_unlock({$lockKey})", [], 'column');
    } catch (\Throwable $ignored) {
        // Advisory lock is also automatically released when the DB session closes.
    }
});

// Sweep stale `processing` rows (worker crash mid-send) to `failed` and prune >90d logs
if ($db->execute(MissedCallResponderHelper::markStuckProcessingFailedSql(), []) === false) {
    $msg = is_array($db->message ?? null) ? json_encode($db->message) : (string)($db->message ?? 'unknown');
    error_log("webtexting missed-call worker: stuck-processing sweep failed: " . $msg);
}
if ($db->execute(MissedCallResponderHelper::pruneOldLogRowsSql(), []) === false) {
    $msg = is_array($db->message ?? null) ? json_encode($db->message) : (string)($db->message ?? 'unknown');
    error_log("webtexting missed-call worker: log pruning failed: " . $msg);
}

$candidates = $db->select(MissedCallResponderHelper::findUnprocessedMissedCdrsSql(), [], 'all');
if ($candidates === false) {
    $msg = is_array($db->message ?? null) ? json_encode($db->message) : (string)($db->message ?? 'unknown');
    error_log("webtexting missed-call worker: candidate CDR query failed: " . $msg);
    fwrite(STDERR, "webtexting missed-call worker: query failed: {$msg}\n");
    exit(1);
}
if (!is_array($candidates) || empty($candidates)) {
    exit(0);
}

$sentCount = 0;
$skippedCount = 0;
$failedCount = 0;
$exitCode = 0;

$claimFn = static function (string $cdrUuid, string $dom, string $ext, string $local, string $caller) use ($db): bool {
    $row = $db->select(MissedCallResponderHelper::claimCdrLogSql(), [
        'xml_cdr_uuid' => $cdrUuid,
        'domain_uuid' => $dom,
        'extension_uuid' => $ext,
        'local_number' => $local,
        'caller_number' => $caller,
    ], 'row');
    return is_array($row) && !empty($row['xml_cdr_uuid']);
};

$cooldownHitFn = static function (string $dom, string $local, string $caller, int $mins, string $cdrUuid) use ($db): bool {
    $hit = $db->select(MissedCallResponderHelper::cooldownCheckSql($mins), [
        'domain_uuid' => $dom,
        'local_number' => $local,
        'caller_number' => $caller,
        'xml_cdr_uuid' => $cdrUuid,
    ], 'column');
    return !empty($hit);
};

$rateLimitedFn = static function (string $dom, string $local, string $cdrUuid) use ($db): bool {
    $hit = $db->select(MissedCallResponderHelper::numberRateLimitCheckSql(), [
        'domain_uuid' => $dom,
        'local_number' => $local,
        'xml_cdr_uuid' => $cdrUuid,
    ], 'column');
    return !empty($hit);
};

$verifyOwnerFn = static function (string $dom, string $ext, string $local) use ($db): bool {
    $ok = $db->select(MissedCallResponderHelper::verifyOwnershipSql(), [
        'domain_uuid' => $dom,
        'extension_uuid' => $ext,
        'local_number' => $local,
    ], 'column');
    return !empty($ok);
};

foreach ($candidates as $row) {
    $cdrUuid = is_string($row['xml_cdr_uuid'] ?? null) ? trim($row['xml_cdr_uuid']) : '';
    $result = MissedCallResponderHelper::processCandidateCdr(
        $row,
        static function (string $from, string $to, string $body): string {
            return (string)outgoing_sms($from, $to, $body);
        },
        $claimFn,
        $cooldownHitFn,
        $verifyOwnerFn,
        null,
        null,
        $db,
        $rateLimitedFn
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
        "UPDATE webtexting_missed_call_log
         SET status = :status,
             sent_message_uuid = :sent_message_uuid,
             error_message = :error_message,
             updated_at = NOW()
         WHERE xml_cdr_uuid = :xml_cdr_uuid
           AND status = 'processing'",
        [
            'status' => $result['status'],
            'sent_message_uuid' => $result['sent_message_uuid'],
            'error_message' => $result['error_message'],
            'xml_cdr_uuid' => $cdrUuid,
        ]
    );
    if ($updated === false) {
        $msg = is_array($db->message ?? null) ? json_encode($db->message) : (string)($db->message ?? 'unknown');
        error_log("webtexting missed-call worker: failed to finalize log row {$cdrUuid}: " . $msg);
        $exitCode = 1;
    }
}

if (($sentCount + $skippedCount + $failedCount) > 0) {
    fwrite(STDOUT, sprintf("webtexting missed-call worker: sent=%d skipped=%d failed=%d\n", $sentCount, $skippedCount, $failedCount));
}
exit($exitCode);
