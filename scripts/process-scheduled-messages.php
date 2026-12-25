#!/usr/bin/env php
<?php
declare(strict_types=1);

// CLI-only dispatcher for scheduled SMS messages (#57).
// Deploy as a 1-minute cron job or systemd timer on the FusionPBX host:
//   * * * * * www-data /usr/bin/php /var/www/fusionpbx/app/webtexting/scripts/process-scheduled-messages.php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "Forbidden";
    exit(1);
}

$appRoot = dirname(__DIR__);
$fusionRoot = dirname(__DIR__, 3); // /var/www/fusionpbx

// Under CLI, FusionPBX's root.php derives DOCUMENT_ROOT from PHP_SELF if unset/wrong.
// Point DOCUMENT_ROOT and include_path explicitly at the FusionPBX root before requiring resources/require.php.
$_SERVER['DOCUMENT_ROOT'] = $fusionRoot;
set_include_path(get_include_path() . PATH_SEPARATOR . $fusionRoot);
chdir($fusionRoot);

require_once $appRoot . '/vendor/autoload.php';
require_once $fusionRoot . '/resources/require.php';
require_once $appRoot . '/src/Canonical.php';
require_once $appRoot . '/src/OutboundDeliveryHelper.php';
require_once $appRoot . '/src/Messages.php';
require_once $appRoot . '/src/ScheduledMessageHelper.php';
require_once $appRoot . '/providers/accelerate-networks.php';

$db = new database;

// Mark any crashed/orphaned 'processing' rows older than 15 minutes as failed (never re-queue to avoid double sends).
$db->execute(ScheduledMessageHelper::markStuckProcessingFailedSql());

$processedCount = 0;
$sentCount = 0;
$failedCount = 0;

// Claim ONE due row per iteration (`LIMIT 1 FOR UPDATE SKIP LOCKED`) so a crash or slow gateway
// timeout on one message never strands remaining due rows in 'processing' (#57 MF-2).
for ($i = 0; $i < ScheduledMessageHelper::MAX_BATCH_ITERATIONS; $i++) {
    $row = $db->select(ScheduledMessageHelper::claimNextDueMessageSql(), [], 'row');
    if (!is_array($row) || empty($row['scheduled_message_uuid'])) {
        break;
    }

    $processedCount++;
    $schedUuid = (string)$row['scheduled_message_uuid'];
    $result = ScheduledMessageHelper::processClaimedRow(
        $row,
        static function (string $from, string $to, string $body): string {
            return (string)outgoing_sms($from, $to, $body);
        },
        null,
        null,
        $db
    );

    if ($result['status'] === ScheduledMessageHelper::STATUS_SENT) {
        $sentCount++;
        $db->execute(
            "UPDATE webtexting_scheduled_messages
             SET status = 'sent',
                 sent_message_uuid = :sent_message_uuid,
                 error_message = NULL,
                 sent_at = NOW(),
                 updated_at = NOW()
             WHERE scheduled_message_uuid = :scheduled_message_uuid
               AND status = 'processing'",
            [
                'sent_message_uuid' => $result['sent_message_uuid'],
                'scheduled_message_uuid' => $schedUuid,
            ]
        );
    } else {
        $failedCount++;
        $db->execute(
            "UPDATE webtexting_scheduled_messages
             SET status = 'failed',
                 sent_message_uuid = :sent_message_uuid,
                 error_message = :error_message,
                 updated_at = NOW()
             WHERE scheduled_message_uuid = :scheduled_message_uuid
               AND status = 'processing'",
            [
                'sent_message_uuid' => $result['sent_message_uuid'],
                'error_message' => $result['error_message'] ?? 'Delivery failed.',
                'scheduled_message_uuid' => $schedUuid,
            ]
        );
    }
}

if ($processedCount > 0) {
    fwrite(STDOUT, sprintf("webtexting scheduled worker: processed=%d sent=%d failed=%d\n", $processedCount, $sentCount, $failedCount));
}
