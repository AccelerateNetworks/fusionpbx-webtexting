<?php
declare(strict_types=1);

require_once __DIR__ . '/Canonical.php';
require_once __DIR__ . '/OutboundDeliveryHelper.php';

/**
 * Pure validation, CDR query builders, and missed-call auto-response processor (#35).
 *
 * Uses `webtexting_auto_responses` (linked to `webtexting_message_templates` and optional
 * `v_destinations.destination_uuid`) plus an idempotent `webtexting_missed_call_log` table
 * keyed by `xml_cdr_uuid` so overlapping timer ticks can never double-text the same missed call.
 */
final class MissedCallResponderHelper
{
    public const MAX_BODY_LEN = 1600;
    public const MIN_COOLDOWN_MINUTES = 5;
    public const MAX_COOLDOWN_MINUTES = 1440;
    public const DEFAULT_COOLDOWN_MINUTES = 60;
    public const CDR_LOOKBACK_MINUTES = 10;
    public const CDR_START_WINDOW_HOURS = 2;
    public const MAX_BATCH_SIZE = 50;
    public const MAX_SENDS_PER_HOUR = 20;
    public const MAX_SENDS_PER_DAY = 100;
    public const STALE_PROCESSING_MINUTES = 15;
    public const LOG_RETENTION_DAYS = 90;
    public const WORKER_ADVISORY_LOCK_KEY = 728391035;

    /** Toll-free and premium-rate NANP NPAs that should never receive missed-call auto-texts. */
    private const BLOCKED_NANP_NPAS = ['800', '833', '844', '855', '866', '877', '888', '900'];

    public static function isValidUuid($raw): bool
    {
        return is_string($raw)
            && preg_match('/\A[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\z/', trim($raw)) === 1;
    }

    /**
     * Exact media-type check for `application/json` (strips `; charset=...` parameters before
     * comparing, preventing CSRF bypasses like `text/plain; a=application/json`).
     */
    public static function isJsonContentType($contentTypeHeader): bool
    {
        if (!is_string($contentTypeHeader) || trim($contentTypeHeader) === '') {
            return false;
        }
        $mediaType = strtolower(trim(explode(';', $contentTypeHeader, 2)[0]));
        return $mediaType === 'application/json';
    }

    /**
     * Validate an inbound missed-call caller number for automated SMS delivery.
     * Strictly requires a valid 11-digit NANP number (`1NXXNXXXXXX`) after canonicalization,
     * rejecting anonymous/restricted callers, internal extensions, international/malformed
     * numbers, toll-free/900 numbers, and self-calls.
     *
     * @return array{ok: bool, canonical: string, reason?: string}
     */
    public static function validateCallerForSms($rawCaller, string $localNumber): array
    {
        if (!is_string($rawCaller) || trim($rawCaller) === '') {
            return ['ok' => false, 'canonical' => '', 'reason' => 'empty_caller'];
        }
        $lower = strtolower(trim($rawCaller));
        if (in_array($lower, ['anonymous', 'restricted', 'unavailable', 'unknown', 'private', 'blocked', 'withheld'], true)) {
            return ['ok' => false, 'canonical' => '', 'reason' => 'anonymous_caller'];
        }
        $canonical = Canonical::wire($rawCaller);
        if (!is_string($canonical) || $canonical === '' || preg_match('/\A\d+\z/', $canonical) !== 1) {
            return ['ok' => false, 'canonical' => '', 'reason' => 'non_numeric_caller'];
        }
        if (preg_match('/\A1[2-9]\d{2}[2-9]\d{6}\z/', $canonical) !== 1) {
            return ['ok' => false, 'canonical' => $canonical, 'reason' => 'not_valid_nanp_caller'];
        }
        $npa = substr($canonical, 1, 3);
        if (in_array($npa, self::BLOCKED_NANP_NPAS, true)) {
            return ['ok' => false, 'canonical' => $canonical, 'reason' => 'toll_free_or_premium_caller'];
        }
        $canonLocal = Canonical::wire($localNumber);
        if (is_string($canonLocal) && $canonLocal !== '' && $canonical === $canonLocal) {
            return ['ok' => false, 'canonical' => $canonical, 'reason' => 'self_call'];
        }
        return ['ok' => true, 'canonical' => $canonical];
    }

    /**
     * Validate a create/update rule payload for `webtexting_auto_responses`.
     *
     * When `enabled` is true, a non-empty `custom_message` is required even when a template is
     * linked so deleting or disabling the domain-wide template never silently breaks delivery.
     *
     * @param array<string, mixed> $payload
     * @return array{ok: bool, local_number?: string, enabled?: bool, cooldown_minutes?: int, template_uuid?: ?string, custom_message?: string, error?: string}
     */
    public static function validateRulePayload(array $payload, string $rawLocalNumber): array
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

        $cooldownRaw = $payload['cooldown_minutes'] ?? self::DEFAULT_COOLDOWN_MINUTES;
        if (!is_numeric($cooldownRaw)) {
            return ['ok' => false, 'error' => 'Cooldown must be between ' . self::MIN_COOLDOWN_MINUTES . ' and ' . self::MAX_COOLDOWN_MINUTES . ' minutes.'];
        }
        $cooldown = (int)$cooldownRaw;
        if ($cooldown < self::MIN_COOLDOWN_MINUTES || $cooldown > self::MAX_COOLDOWN_MINUTES) {
            return ['ok' => false, 'error' => 'Cooldown must be between ' . self::MIN_COOLDOWN_MINUTES . ' and ' . self::MAX_COOLDOWN_MINUTES . ' minutes.'];
        }

        $templateUuidRaw = isset($payload['template_uuid']) && is_string($payload['template_uuid'])
            ? trim($payload['template_uuid'])
            : '';
        $templateUuid = null;
        if ($templateUuidRaw !== '') {
            if (!self::isValidUuid($templateUuidRaw)) {
                return ['ok' => false, 'error' => 'Invalid template_uuid.'];
            }
            $templateUuid = $templateUuidRaw;
        }

        $rawMsg = $payload['custom_message'] ?? '';
        if (!is_string($rawMsg) || strpos($rawMsg, "\0") !== false) {
            return ['ok' => false, 'error' => 'Invalid custom message.'];
        }
        $customMessage = trim($rawMsg);
        $len = function_exists('mb_strlen') ? mb_strlen($customMessage, 'UTF-8') : strlen($customMessage);
        if ($len > self::MAX_BODY_LEN) {
            return ['ok' => false, 'error' => 'Auto-response message must be ' . self::MAX_BODY_LEN . ' characters or fewer.'];
        }

        if ($enabled && $customMessage === '') {
            $err = $templateUuid !== null
                ? 'Enter a fallback message in case the linked template is later disabled or deleted.'
                : 'Enter a reply message before enabling missed-call auto-responses.';
            return ['ok' => false, 'error' => $err];
        }

        return [
            'ok' => true,
            'local_number' => $localNumber,
            'enabled' => $enabled,
            'cooldown_minutes' => $cooldown,
            'template_uuid' => $templateUuid,
            'custom_message' => $customMessage,
        ];
    }

    /**
     * Resolve the effective reply message from a rule row (prefers live enabled non-keyword
     * template body when `template_uuid` is linked, falling back to `custom_message`).
     */
    public static function resolveReplyBody(array $ruleRow): string
    {
        $tplEnabled = $ruleRow['template_enabled'] ?? null;
        $isTplEnabled = !is_string($tplEnabled) || !in_array(strtolower(trim($tplEnabled)), ['false', '0', 'no', 'f', 'off'], true);
        $tplType = isset($ruleRow['template_type']) && is_string($ruleRow['template_type']) ? strtolower(trim($ruleRow['template_type'])) : '';
        $isKeywordType = ($tplType === 'keyword auto-response' || $tplType === 'keyword_auto_response');
        $tplBody = isset($ruleRow['template_body']) && is_string($ruleRow['template_body']) ? trim($ruleRow['template_body']) : '';
        if (!empty($ruleRow['template_uuid']) && $isTplEnabled && !$isKeywordType && $tplBody !== '') {
            return $tplBody;
        }
        $custom = isset($ruleRow['custom_message']) && is_string($ruleRow['custom_message']) ? trim($ruleRow['custom_message']) : '';
        return $custom;
    }

    /**
     * Query recent inbound A-leg missed-call CDRs (`v_xml_cdr.missed_call = true`,
     * `direction = 'inbound'`, `originating_leg_uuid IS NULL`) matching an active
     * `webtexting_auto_responses` rule (whose extension still owns `local_number` in
     * `webtexting_destinations`), matching `caller_destination` first with `destination_number`
     * fallback (handling `+1`/11-digit/10-digit formats), bounded by indexed `start_stamp` and
     * `c.end_stamp >= r.updated_at` so newly enabled rules never text earlier callers.
     */
    public static function findUnprocessedMissedCdrsSql(
        int $lookbackMinutes = self::CDR_LOOKBACK_MINUTES,
        int $limit = self::MAX_BATCH_SIZE,
        int $startWindowHours = self::CDR_START_WINDOW_HOURS
    ): string {
        $mins = max(1, min($lookbackMinutes, 60));
        $lim = max(1, min($limit, 200));
        $hours = max(1, min($startWindowHours, 24));
        return "SELECT * FROM (
                    SELECT DISTINCT ON (c.xml_cdr_uuid)
                           c.xml_cdr_uuid, c.domain_uuid, c.caller_id_number,
                           c.caller_destination, c.destination_number, c.end_stamp,
                           r.auto_response_uuid, r.extension_uuid, r.local_number, r.template_uuid,
                           r.custom_message, r.cooldown_minutes,
                           t.template_body, t.template_enabled, t.template_type
                    FROM v_xml_cdr c
                    INNER JOIN webtexting_auto_responses r
                      ON r.domain_uuid = c.domain_uuid
                     AND r.enabled = true
                     AND c.end_stamp >= r.updated_at
                     AND regexp_replace(COALESCE(NULLIF(c.caller_destination, ''), c.destination_number, ''), '[^0-9]', '', 'g') IN (
                         r.local_number,
                         CASE
                             WHEN length(r.local_number) = 11 AND left(r.local_number, 1) = '1'
                             THEN substr(r.local_number, 2)
                             ELSE r.local_number
                         END
                     )
                    INNER JOIN webtexting_destinations d
                      ON d.domain_uuid = r.domain_uuid
                     AND d.extension_uuid = r.extension_uuid
                     AND d.phone_number = r.local_number
                    LEFT JOIN webtexting_message_templates t
                      ON t.email_template_uuid = r.template_uuid
                     AND t.domain_uuid = r.domain_uuid
                    LEFT JOIN webtexting_missed_call_log l
                      ON l.xml_cdr_uuid = c.xml_cdr_uuid
                    WHERE c.direction = 'inbound'
                      AND c.missed_call = true
                      AND c.originating_leg_uuid IS NULL
                      AND COALESCE(c.hangup_cause, '') <> 'CALL_REJECTED'
                      AND COALESCE(c.status, '') NOT IN ('answered', 'rejected', 'blocked')
                      AND c.start_stamp >= (NOW() - INTERVAL '{$hours} hours')
                      AND c.end_stamp >= (NOW() - INTERVAL '{$mins} minutes')
                      AND l.xml_cdr_uuid IS NULL
                    ORDER BY c.xml_cdr_uuid, r.updated_at DESC, r.auto_response_uuid ASC
                ) sub
                ORDER BY sub.end_stamp ASC
                LIMIT {$lim}";
    }

    /**
     * Atomic claim SQL for `webtexting_missed_call_log` keyed by `xml_cdr_uuid` so concurrent
     * workers can never double-send for the same missed-call CDR.
     */
    public static function claimCdrLogSql(): string
    {
        return "INSERT INTO webtexting_missed_call_log
                (xml_cdr_uuid, domain_uuid, extension_uuid, local_number, caller_number, status, created_at, updated_at)
                VALUES
                (:xml_cdr_uuid, :domain_uuid, :extension_uuid, :local_number, :caller_number, 'processing', NOW(), NOW())
                ON CONFLICT (xml_cdr_uuid) DO NOTHING
                RETURNING xml_cdr_uuid";
    }

    /**
     * Cooldown check: counts `sent`, in-flight `processing` (excluding the current `xml_cdr_uuid`),
     * and `failed` rows that already have a `sent_message_uuid` (in case a gateway timeout still
     * delivered).
     */
    public static function cooldownCheckSql(int $cooldownMinutes): string
    {
        $mins = max(self::MIN_COOLDOWN_MINUTES, min($cooldownMinutes, self::MAX_COOLDOWN_MINUTES));
        return "SELECT 1
                FROM webtexting_missed_call_log
                WHERE domain_uuid = :domain_uuid
                  AND local_number = :local_number
                  AND caller_number = :caller_number
                  AND xml_cdr_uuid <> :xml_cdr_uuid
                  AND (status IN ('sent', 'processing') OR (status = 'failed' AND sent_message_uuid IS NOT NULL))
                  AND created_at >= (NOW() - INTERVAL '{$mins} minutes')
                LIMIT 1";
    }

    /**
     * Per-`local_number` hourly & daily send cap to protect customers against rotating spoofed
     * robocall bursts.
     */
    public static function numberRateLimitCheckSql(
        int $hourlyCap = self::MAX_SENDS_PER_HOUR,
        int $dailyCap = self::MAX_SENDS_PER_DAY
    ): string {
        $hCap = max(1, min($hourlyCap, 500));
        $dCap = max($hCap, min($dailyCap, 5000));
        return "SELECT 1
                FROM (
                    SELECT
                        COUNT(*) FILTER (WHERE created_at >= (NOW() - INTERVAL '1 hour')) AS hour_count,
                        COUNT(*) AS day_count
                    FROM webtexting_missed_call_log
                    WHERE domain_uuid = :domain_uuid
                      AND local_number = :local_number
                      AND xml_cdr_uuid <> :xml_cdr_uuid
                      AND (status IN ('sent', 'processing') OR (status = 'failed' AND sent_message_uuid IS NOT NULL))
                      AND created_at >= (NOW() - INTERVAL '24 hours')
                ) counts
                WHERE counts.hour_count >= {$hCap} OR counts.day_count >= {$dCap}
                LIMIT 1";
    }

    /**
     * Sweep rows left in `processing` longer than `$staleMinutes` (e.g., worker crash mid-send)
     * directly to `failed` — never re-queued to avoid duplicate SMS delivery.
     */
    public static function markStuckProcessingFailedSql(int $staleMinutes = self::STALE_PROCESSING_MINUTES): string
    {
        $mins = max(5, min($staleMinutes, 120));
        return "UPDATE webtexting_missed_call_log
                SET status = 'failed',
                    error_message = COALESCE(error_message, 'Worker interrupted while sending missed-call response.'),
                    updated_at = NOW()
                WHERE status = 'processing'
                  AND updated_at < (NOW() - INTERVAL '{$mins} minutes')";
    }

    /**
     * Prune historical log rows older than `$retentionDays` to bound table growth.
     */
    public static function pruneOldLogRowsSql(int $retentionDays = self::LOG_RETENTION_DAYS): string
    {
        $days = max(7, min($retentionDays, 365));
        return "DELETE FROM webtexting_missed_call_log
                WHERE created_at < (NOW() - INTERVAL '{$days} days')
                  AND status <> 'processing'";
    }

    public static function verifyOwnershipSql(): string
    {
        return "SELECT 1
                FROM webtexting_destinations
                WHERE domain_uuid = :domain_uuid
                  AND extension_uuid = :extension_uuid
                  AND phone_number = :local_number
                LIMIT 1";
    }

    public static function utcIsoColumnExpr(string $column): string
    {
        return "to_char({$column} AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"')";
    }

    /**
     * Process a single candidate missed-call CDR row end-to-end. Never throws.
     *
     * @param array<string, mixed> $row
     * @param callable             $sendFn         fn(string $from, string $to, string $body): string
     * @param callable             $claimFn        fn(string $cdrUuid, string $dom, string $ext, string $local, string $caller): bool
     * @param callable             $cooldownHitFn  fn(string $dom, string $local, string $caller, int $mins, string $cdrUuid): bool
     * @param callable             $verifyOwnerFn  fn(string $dom, string $ext, string $local): bool
     * @param callable|null        $saveOutgoingFn optional override for Messages::OutgoingSMS
     * @param callable|null        $updateStatusFn optional override for Messages::UpdateStatus
     * @param object|null          $db             optional database instance
     * @param callable|null        $rateLimitedFn  fn(string $dom, string $local, string $cdrUuid): bool
     * @return array{claimed: bool, status: string, sent_message_uuid: ?string, error_message: ?string}
     */
    public static function processCandidateCdr(
        array $row,
        callable $sendFn,
        callable $claimFn,
        callable $cooldownHitFn,
        callable $verifyOwnerFn,
        ?callable $saveOutgoingFn = null,
        ?callable $updateStatusFn = null,
        ?object $db = null,
        ?callable $rateLimitedFn = null
    ): array {
        $cdrUuid = is_string($row['xml_cdr_uuid'] ?? null) ? trim($row['xml_cdr_uuid']) : '';
        $domainUuid = is_string($row['domain_uuid'] ?? null) ? trim($row['domain_uuid']) : '';
        $extensionUuid = is_string($row['extension_uuid'] ?? null) ? trim($row['extension_uuid']) : '';
        $rawLocal = $row['local_number'] ?? '';
        $localNumber = is_string($rawLocal) ? Canonical::wire($rawLocal) : '';
        if (!is_string($localNumber)) {
            $localNumber = '';
        }
        $cooldownMinutes = isset($row['cooldown_minutes']) && is_numeric($row['cooldown_minutes'])
            ? (int)$row['cooldown_minutes']
            : self::DEFAULT_COOLDOWN_MINUTES;
        $replyBody = self::resolveReplyBody($row);

        $rawCaller = $row['caller_id_number'] ?? '';
        $callerCheck = self::validateCallerForSms($rawCaller, $localNumber);
        $callerForLog = $callerCheck['canonical'] !== ''
            ? $callerCheck['canonical']
            : substr(is_scalar($rawCaller) ? (string)$rawCaller : 'unknown', 0, 64);

        if ($cdrUuid === '' || $domainUuid === '' || $extensionUuid === '' || $localNumber === '') {
            return ['claimed' => false, 'status' => 'skipped', 'sent_message_uuid' => null, 'error_message' => 'missing_fields'];
        }

        // Atomically claim xml_cdr_uuid before any external side effect
        $claimed = (bool)$claimFn($cdrUuid, $domainUuid, $extensionUuid, $localNumber, $callerForLog);
        if (!$claimed) {
            return ['claimed' => false, 'status' => 'skipped', 'sent_message_uuid' => null, 'error_message' => 'already_claimed'];
        }

        if (!$callerCheck['ok']) {
            return ['claimed' => true, 'status' => 'skipped', 'sent_message_uuid' => null, 'error_message' => $callerCheck['reason'] ?? 'invalid_caller'];
        }
        $callerNumber = $callerCheck['canonical'];

        if ($replyBody === '') {
            return ['claimed' => true, 'status' => 'skipped', 'sent_message_uuid' => null, 'error_message' => 'empty_reply_body'];
        }

        if (!$verifyOwnerFn($domainUuid, $extensionUuid, $localNumber)) {
            return ['claimed' => true, 'status' => 'failed', 'sent_message_uuid' => null, 'error_message' => 'Originating texting number is no longer assigned to this extension.'];
        }

        if ($cooldownHitFn($domainUuid, $localNumber, $callerNumber, $cooldownMinutes, $cdrUuid)) {
            return ['claimed' => true, 'status' => 'skipped', 'sent_message_uuid' => null, 'error_message' => 'cooldown_active'];
        }

        if ($rateLimitedFn !== null && $rateLimitedFn($domainUuid, $localNumber, $cdrUuid)) {
            return ['claimed' => true, 'status' => 'skipped', 'sent_message_uuid' => null, 'error_message' => 'rate_capped'];
        }

        $messageUuid = function_exists('uuid') ? uuid() : sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            random_int(0, 0xffff),
            random_int(0, 0xffff),
            random_int(0, 0xffff),
            random_int(0, 0x0fff) | 0x4000,
            random_int(0, 0x3fff) | 0x8000,
            random_int(0, 0xffff),
            random_int(0, 0xffff),
            random_int(0, 0xffff)
        );

        try {
            if ($saveOutgoingFn !== null) {
                $saved = $saveOutgoingFn($extensionUuid, $domainUuid, $localNumber, $callerNumber, $replyBody, $messageUuid);
            } else {
                $saved = Messages::OutgoingSMS($extensionUuid, $domainUuid, $localNumber, $callerNumber, $replyBody, $messageUuid);
            }
            if ($saved === false) {
                return ['claimed' => true, 'status' => 'failed', 'sent_message_uuid' => null, 'error_message' => 'Originating texting number is no longer configured.'];
            }

            $rawResult = $sendFn($localNumber, $callerNumber, $replyBody);
            $normalized = OutboundDeliveryHelper::normalizeProviderResult(is_string($rawResult) ? $rawResult : '');
            $delivered = !empty($normalized['ok']);

            if ($updateStatusFn !== null) {
                $updateStatusFn($messageUuid, $delivered, $domainUuid);
            } else {
                Messages::UpdateStatus($messageUuid, $delivered, $domainUuid, $db);
            }

            return [
                'claimed' => true,
                'status' => $delivered ? 'sent' : 'failed',
                'sent_message_uuid' => $messageUuid,
                'error_message' => $delivered ? null : OutboundDeliveryHelper::sanitizeErrorMessage($normalized['error'] ?? 'Delivery failed.'),
            ];
        } catch (\Throwable $e) {
            error_log('MissedCallResponderHelper::processCandidateCdr error: ' . $e->getMessage());
            try {
                if ($updateStatusFn !== null) {
                    $updateStatusFn($messageUuid, false, $domainUuid);
                } elseif (class_exists('Messages')) {
                    Messages::UpdateStatus($messageUuid, false, $domainUuid, $db);
                }
            } catch (\Throwable $ignored) {
                // Best-effort status persistence
            }
            return [
                'claimed' => true,
                'status' => 'failed',
                'sent_message_uuid' => $messageUuid,
                'error_message' => 'Auto-response delivery encountered an unexpected error.',
            ];
        }
    }
}
