<?php
declare(strict_types=1);

require_once __DIR__ . '/Canonical.php';
require_once __DIR__ . '/VoicemailAutoProvisioner.php';

/**
 * Pure validation, unanswered-inbound query builders, email formatting, and worker processor
 * for unanswered incoming SMS email alerts (#54).
 *
 * Alerts only on unread, unanswered, non-archived, non-deleted 1-on-1 inbound SMS from valid
 * external 11-digit NANP callers (never short-code 2FA codes, never self-sent, never already
 * seen in Web Texting). Pairs with `email-reply-hook.php` (#69) and `EmailForwardMenu.vue`
 * (TextsMail reply-by-email).
 */
final class UnansweredAlertHelper
{
    public const MIN_DELAY_MINUTES = 5;
    public const MAX_DELAY_MINUTES = 720;
    public const DEFAULT_DELAY_MINUTES = 15;
    public const MIN_COOLDOWN_MINUTES = 15;
    public const MAX_COOLDOWN_MINUTES = 1440;
    public const DEFAULT_COOLDOWN_MINUTES = 60;
    public const MAX_LOOKBACK_HOURS = 24;
    public const MAX_BATCH_SIZE = 50;
    public const MAX_PREVIEW_LEN = 300;
    public const STALE_PROCESSING_MINUTES = 15;
    public const LOG_RETENTION_DAYS = 90;
    public const WORKER_ADVISORY_LOCK_KEY = 728391054;
    public const WORKER_HEARTBEAT_SETTING = 'unanswered_alerts_last_run_at';

    public static function isJsonContentType($contentTypeHeader): bool
    {
        if (!is_string($contentTypeHeader) || trim($contentTypeHeader) === '') {
            return false;
        }
        $mediaType = strtolower(trim(explode(';', $contentTypeHeader, 2)[0]));
        return $mediaType === 'application/json';
    }

    /**
     * FusionPBX `email::send()` returns `true` (direct SMTP) or `'Added to queue'` (email_queue)
     * on success, and `false` or an error string (e.g. SQL error) on failure.
     */
    public static function isEmailSendSuccess($result): bool
    {
        return $result === true || $result === 'Added to queue';
    }

    public static function utcIsoColumnExpr(string $column): string
    {
        return "to_char({$column} AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"')";
    }

    /**
     * Validate an unanswered-alert settings payload.
     *
     * @param array<string, mixed> $payload
     * @return array{ok: bool, local_number?: string, enabled?: bool, email_address?: string, delay_minutes?: int, cooldown_minutes?: int, error?: string}
     */
    public static function validateSettingsPayload(array $payload, string $rawLocalNumber): array
    {
        $localNumber = Canonical::wire($rawLocalNumber);
        if (!is_string($localNumber) || $localNumber === '' || preg_match('/\A\d{5,15}\z/', $localNumber) !== 1) {
            return ['ok' => false, 'error' => 'This extension does not have a texting number configured.'];
        }

        $rawEnabled = $payload['enabled'] ?? false;
        if (is_bool($rawEnabled)) {
            $enabled = $rawEnabled;
        } elseif (is_string($rawEnabled)) {
            $l = strtolower(trim($rawEnabled));
            $enabled = !in_array($l, ['false', '0', 'no', 'f', 'off', ''], true);
        } else {
            $enabled = (bool)$rawEnabled;
        }

        $rawEmail = isset($payload['email_address']) && is_string($payload['email_address'])
            ? trim($payload['email_address'])
            : '';
        if (preg_match('/[\r\n\0]/', $rawEmail) === 1 || strlen($rawEmail) > 254) {
            return ['ok' => false, 'error' => 'Please enter a valid email address.'];
        }
        if ($enabled && ($rawEmail === '' || filter_var($rawEmail, FILTER_VALIDATE_EMAIL) === false)) {
            return ['ok' => false, 'error' => 'Enter a valid email address before enabling unanswered message alerts.'];
        }
        if ($rawEmail !== '' && filter_var($rawEmail, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => false, 'error' => 'Please enter a valid email address.'];
        }

        $delayRaw = $payload['delay_minutes'] ?? self::DEFAULT_DELAY_MINUTES;
        if (!is_numeric($delayRaw)) {
            return ['ok' => false, 'error' => 'Alert delay must be between ' . self::MIN_DELAY_MINUTES . ' and ' . self::MAX_DELAY_MINUTES . ' minutes.'];
        }
        $delay = (int)$delayRaw;
        if ($delay < self::MIN_DELAY_MINUTES || $delay > self::MAX_DELAY_MINUTES) {
            return ['ok' => false, 'error' => 'Alert delay must be between ' . self::MIN_DELAY_MINUTES . ' and ' . self::MAX_DELAY_MINUTES . ' minutes.'];
        }

        $cooldownRaw = $payload['cooldown_minutes'] ?? self::DEFAULT_COOLDOWN_MINUTES;
        if (!is_numeric($cooldownRaw)) {
            return ['ok' => false, 'error' => 'Reminder cooldown must be between ' . self::MIN_COOLDOWN_MINUTES . ' and ' . self::MAX_COOLDOWN_MINUTES . ' minutes.'];
        }
        $cooldown = (int)$cooldownRaw;
        if ($cooldown < self::MIN_COOLDOWN_MINUTES || $cooldown > self::MAX_COOLDOWN_MINUTES) {
            return ['ok' => false, 'error' => 'Reminder cooldown must be between ' . self::MIN_COOLDOWN_MINUTES . ' and ' . self::MAX_COOLDOWN_MINUTES . ' minutes.'];
        }

        return [
            'ok' => true,
            'local_number' => $localNumber,
            'enabled' => $enabled,
            'email_address' => $rawEmail,
            'delay_minutes' => $delay,
            'cooldown_minutes' => $cooldown,
        ];
    }

    /**
     * Find unread, unanswered, non-archived, non-deleted 1-on-1 inbound messages from valid
     * external 11-digit NANP senders whose age exceeds `s.delay_minutes`, bounded to the last
     * 24h and `m.start_stamp >= COALESCE(s.enabled_at, s.updated_at)` so editing the delay or
     * email never silently drops pending alerts. Deduplicates per conversation with `DISTINCT ON`.
     */
    public static function findUnansweredInboundMessagesSql(
        int $limit = self::MAX_BATCH_SIZE,
        int $lookbackHours = self::MAX_LOOKBACK_HOURS
    ): string {
        $lim = max(1, min($limit, 200));
        $hours = max(1, min($lookbackHours, 72));
        return "SELECT * FROM (
                    SELECT DISTINCT ON (m.domain_uuid, s.extension_uuid, s.local_number, m.from_number)
                           m.message_uuid, m.domain_uuid, m.extension_uuid,
                           m.from_number AS remote_number, m.to_number AS local_number,
                           m.message, m.content_type, m.start_stamp,
                           s.email_address, s.delay_minutes, s.cooldown_minutes,
                           dm.domain_name
                    FROM webtexting_messages m
                    INNER JOIN webtexting_unanswered_alert_settings s
                      ON s.domain_uuid = m.domain_uuid
                     AND s.extension_uuid = m.extension_uuid
                     AND s.local_number = m.to_number
                     AND s.enabled = true
                     AND COALESCE(trim(s.email_address), '') <> ''
                     AND m.start_stamp >= (COALESCE(s.enabled_at, s.updated_at) AT TIME ZONE 'UTC')
                     AND m.start_stamp <= ((NOW() AT TIME ZONE 'UTC') - (s.delay_minutes * INTERVAL '1 minute'))
                    INNER JOIN webtexting_destinations d
                      ON d.domain_uuid = s.domain_uuid
                     AND d.extension_uuid = s.extension_uuid
                     AND d.phone_number = s.local_number
                    INNER JOIN v_domains dm
                      ON dm.domain_uuid = m.domain_uuid
                    LEFT JOIN webtexting_threads t
                      ON t.domain_uuid = m.domain_uuid
                     AND t.local_number = m.to_number
                     AND t.remote_number = m.from_number
                     AND t.group_uuid IS NULL
                    LEFT JOIN webtexting_threads_last_seen ls
                      ON ls.domain_uuid = m.domain_uuid
                     AND ls.extension_uuid = m.extension_uuid
                     AND ls.thread_uuid = t.thread_uuid
                    LEFT JOIN webtexting_unanswered_alert_log l
                      ON l.message_uuid = m.message_uuid
                    WHERE m.direction = 'incoming'
                      AND m.group_uuid IS NULL
                      AND m.from_number <> m.to_number
                      AND m.from_number ~ '^1[2-9][0-9]{2}[2-9][0-9]{6}$'
                      AND m.start_stamp >= ((NOW() AT TIME ZONE 'UTC') - INTERVAL '{$hours} hours')
                      AND l.message_uuid IS NULL
                      AND (t.archived_at IS NULL)
                      AND (t.deleted_at IS NULL)
                      AND (ls.last_seen IS NULL OR (ls.last_seen AT TIME ZONE 'UTC') < m.start_stamp)
                      AND NOT EXISTS (
                          SELECT 1
                          FROM webtexting_messages reply
                          WHERE reply.domain_uuid = m.domain_uuid
                            AND reply.extension_uuid = m.extension_uuid
                            AND reply.direction = 'outgoing'
                            AND reply.group_uuid IS NULL
                            AND reply.from_number = m.to_number
                            AND reply.to_number = m.from_number
                            AND reply.start_stamp > m.start_stamp
                      )
                    ORDER BY m.domain_uuid, s.extension_uuid, s.local_number, m.from_number, m.start_stamp DESC
                ) sub
                ORDER BY sub.start_stamp ASC
                LIMIT {$lim}";
    }

    public static function claimAlertLogSql(): string
    {
        return "INSERT INTO webtexting_unanswered_alert_log
                (message_uuid, domain_uuid, extension_uuid, local_number, remote_number, recipient_email, status, created_at, updated_at)
                VALUES
                (:message_uuid, :domain_uuid, :extension_uuid, :local_number, :remote_number, :recipient_email, 'processing', NOW(), NOW())
                ON CONFLICT (message_uuid) DO NOTHING
                RETURNING message_uuid";
    }

    public static function cooldownCheckSql(int $cooldownMinutes): string
    {
        $mins = max(self::MIN_COOLDOWN_MINUTES, min($cooldownMinutes, self::MAX_COOLDOWN_MINUTES));
        return "SELECT 1
                FROM webtexting_unanswered_alert_log
                WHERE domain_uuid = :domain_uuid
                  AND extension_uuid = :extension_uuid
                  AND local_number = :local_number
                  AND remote_number = :remote_number
                  AND message_uuid <> :message_uuid
                  AND status IN ('sent', 'processing')
                  AND created_at >= (NOW() - INTERVAL '{$mins} minutes')
                LIMIT 1";
    }

    public static function markStuckProcessingFailedSql(int $staleMinutes = self::STALE_PROCESSING_MINUTES): string
    {
        $mins = max(5, min($staleMinutes, 120));
        return "UPDATE webtexting_unanswered_alert_log
                SET status = 'failed',
                    error_message = COALESCE(error_message, 'Worker interrupted while sending unanswered message alert.'),
                    updated_at = NOW()
                WHERE status = 'processing'
                  AND updated_at < (NOW() - INTERVAL '{$mins} minutes')";
    }

    public static function pruneOldLogRowsSql(int $retentionDays = self::LOG_RETENTION_DAYS): string
    {
        $days = max(7, min($retentionDays, 365));
        return "DELETE FROM webtexting_unanswered_alert_log
                WHERE created_at < (NOW() - INTERVAL '{$days} days')
                  AND status <> 'processing'";
    }

    /**
     * Build escaped HTML alert email with plain ASCII subject, message preview, Web Texting link,
     * and explicit note not to reply directly to this reminder email.
     *
     * @return array{subject: string, html: string}
     */
    public static function buildAlertEmail(
        string $domainName,
        string $localNumber,
        string $remoteNumber,
        string $rawBody,
        string $contentType,
        int $delayMinutes
    ): array {
        $fromDisp = VoicemailAutoProvisioner::formatDisplayPhone($remoteNumber);
        $toDisp = VoicemailAutoProvisioner::formatDisplayPhone($localNumber);

        $preview = '';
        if (stripos($contentType, 'text/plain') === 0 || $contentType === '') {
            $preview = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $rawBody) ?? '');
        }
        if ($preview === '') {
            $preview = '(Media or MMS attachment - open Web Texting to view)';
        }
        $len = function_exists('mb_strlen') ? mb_strlen($preview, 'UTF-8') : strlen($preview);
        if ($len > self::MAX_PREVIEW_LEN) {
            $preview = (function_exists('mb_substr')
                ? mb_substr($preview, 0, self::MAX_PREVIEW_LEN, 'UTF-8')
                : substr($preview, 0, self::MAX_PREVIEW_LEN)) . '...';
        }

        $safeDomain = preg_replace('/[^A-Za-z0-9.-]/', '', trim($domainName)) ?? '';
        $url = $safeDomain !== ''
            ? 'https://' . $safeDomain . '/app/webtexting/threadlist.php'
            : '';

        $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $subject = "Unanswered text from {$fromDisp} ({$delayMinutes}m without reply)";
        $linkHtml = $url !== ''
            ? '<p><a href="' . $h($url) . '">Open Web Texting to reply</a></p>'
            : '';

        $html = '<p>An incoming text message on <strong>' . $h($toDisp) . '</strong> from <strong>' . $h($fromDisp) . '</strong> has not been read or answered for over ' . (int)$delayMinutes . ' minutes:</p>'
            . '<blockquote style="border-left:3px solid #d97706;margin:12px 0;padding:8px 12px;color:#333;">'
            . nl2br($h($preview))
            . '</blockquote>'
            . $linkHtml
            . '<p style="color:#666;font-size:12px;">Do not reply directly to this reminder email. Reply in Web Texting, or reply to the forwarded message email if Email Forwarding is enabled for this number.</p>';

        return [
            'subject' => $subject,
            'html' => $html,
        ];
    }

    /**
     * Process a single unanswered inbound message candidate. Never throws.
     *
     * @param array<string, mixed> $row
     * @param callable             $sendEmailFn   fn(string $domainUuid, string $recipient, string $subject, string $html): mixed
     * @param callable             $claimFn       fn(string $msgUuid, string $dom, string $ext, string $local, string $remote, string $email): bool
     * @param callable             $cooldownHitFn fn(string $dom, string $ext, string $local, string $remote, int $mins, string $msgUuid): bool
     * @return array{claimed: bool, status: string, error_message: ?string}
     */
    public static function processCandidateMessage(
        array $row,
        callable $sendEmailFn,
        callable $claimFn,
        callable $cooldownHitFn
    ): array {
        $msgUuid = is_string($row['message_uuid'] ?? null) ? trim($row['message_uuid']) : '';
        $domUuid = is_string($row['domain_uuid'] ?? null) ? trim($row['domain_uuid']) : '';
        $extUuid = is_string($row['extension_uuid'] ?? null) ? trim($row['extension_uuid']) : '';
        $localNumber = is_string($row['local_number'] ?? null) ? Canonical::wire($row['local_number']) : '';
        $remoteNumber = is_string($row['remote_number'] ?? null) ? Canonical::wire($row['remote_number']) : '';
        $email = is_string($row['email_address'] ?? null) ? trim($row['email_address']) : '';
        $domainName = is_string($row['domain_name'] ?? null) ? trim($row['domain_name']) : '';
        $body = is_string($row['message'] ?? null) ? $row['message'] : '';
        $contentType = is_string($row['content_type'] ?? null) ? $row['content_type'] : 'text/plain';
        $delayMins = isset($row['delay_minutes']) && is_numeric($row['delay_minutes'])
            ? (int)$row['delay_minutes']
            : self::DEFAULT_DELAY_MINUTES;
        $cooldownMins = isset($row['cooldown_minutes']) && is_numeric($row['cooldown_minutes'])
            ? (int)$row['cooldown_minutes']
            : self::DEFAULT_COOLDOWN_MINUTES;

        if ($msgUuid === '' || $domUuid === '' || $extUuid === '' || !is_string($localNumber) || $localNumber === '' || !is_string($remoteNumber) || $remoteNumber === '') {
            return ['claimed' => false, 'status' => 'skipped', 'error_message' => 'missing_fields'];
        }

        if ($email === '' || preg_match('/[\r\n\0]/', $email) === 1 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return ['claimed' => false, 'status' => 'skipped', 'error_message' => 'invalid_email'];
        }

        $claimed = (bool)$claimFn($msgUuid, $domUuid, $extUuid, $localNumber, $remoteNumber, $email);
        if (!$claimed) {
            return ['claimed' => false, 'status' => 'skipped', 'error_message' => 'already_claimed'];
        }

        if ($cooldownHitFn($domUuid, $extUuid, $localNumber, $remoteNumber, $cooldownMins, $msgUuid)) {
            return ['claimed' => true, 'status' => 'skipped', 'error_message' => 'cooldown_active'];
        }

        $emailContent = self::buildAlertEmail($domainName, $localNumber, $remoteNumber, $body, $contentType, $delayMins);

        try {
            $rawSendRes = $sendEmailFn($domUuid, $email, $emailContent['subject'], $emailContent['html']);
            $ok = self::isEmailSendSuccess($rawSendRes);
            return [
                'claimed' => true,
                'status' => $ok ? 'sent' : 'failed',
                'error_message' => $ok ? null : 'Email delivery failed.',
            ];
        } catch (\Throwable $e) {
            error_log('UnansweredAlertHelper::processCandidateMessage error: ' . $e->getMessage());
            return [
                'claimed' => true,
                'status' => 'failed',
                'error_message' => 'Email alert delivery encountered an unexpected error.',
            ];
        }
    }
}
