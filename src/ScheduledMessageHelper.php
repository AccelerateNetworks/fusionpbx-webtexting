<?php
declare(strict_types=1);

require_once __DIR__ . '/Canonical.php';
require_once __DIR__ . '/OutboundDeliveryHelper.php';

/**
 * Pure validation, SQL query builders, and row processor for scheduled SMS messages (#57).
 *
 * Scoped to 1-on-1 SMS so scheduled sends never depend on short-lived S3 presigned URLs.
 * The CLI worker claims ONE due row per loop iteration with `LIMIT 1 FOR UPDATE SKIP LOCKED`
 * so a mid-run crash never strands unattempted rows, and re-verifies `webtexting_destinations`
 * ownership right before sending so reassigned numbers never send under a new tenant/extension.
 */
final class ScheduledMessageHelper
{
    public const MAX_BODY_LEN = 1600;
    public const MIN_LEAD_SECONDS = 60;
    public const MAX_LEAD_DAYS = 365;
    public const MAX_BATCH_ITERATIONS = 50;
    public const MAX_PENDING_PER_EXTENSION = 100;
    public const STUCK_PROCESSING_MINUTES = 15;

    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CANCELLED = 'cancelled';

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
     * Validate a canonicalized destination phone number:
     * accepts 11-digit NANP (`1NXXNXXXXXX`), 5-6 digit short codes, or 7-15 digit E.164 numbers.
     * Rejects non-numeric junk like "abc" that Canonical::wire() passes through unchanged.
     */
    public static function isValidRecipientNumber(string $canonical): bool
    {
        if ($canonical === '' || preg_match('/\A\d+\z/', $canonical) !== 1) {
            return false;
        }
        $len = strlen($canonical);
        return ($len >= 5 && $len <= 6) || ($len >= 7 && $len <= 15);
    }

    /**
     * Parse an ISO-8601 scheduled timestamp (must include an explicit timezone offset or Z)
     * and normalize to UTC ISO-8601 (`Y-m-d\TH:i:s\Z`).
     *
     * @return array{ok: bool, utc?: string, timestamp?: int, error?: string}
     */
    public static function parseScheduledAt($raw, ?int $nowTs = null): array
    {
        if (!is_string($raw)) {
            return ['ok' => false, 'error' => 'Please choose a valid date and time.'];
        }
        $trimmed = trim($raw);
        if ($trimmed === '' || preg_match('/[\r\n\0]/', $raw) === 1) {
            return ['ok' => false, 'error' => 'Please choose a valid date and time.'];
        }
        if (preg_match('/(Z|[+\-]\d{2}:?\d{2})\z/i', $trimmed) !== 1) {
            return ['ok' => false, 'error' => 'Scheduled time must include a timezone offset (UTC ISO-8601).'];
        }

        try {
            $dt = new \DateTimeImmutable($trimmed);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Please choose a valid date and time.'];
        }

        $utc = $dt->setTimezone(new \DateTimeZone('UTC'));
        $ts = $utc->getTimestamp();
        $now = $nowTs ?? time();

        if ($ts < ($now + self::MIN_LEAD_SECONDS)) {
            return ['ok' => false, 'error' => 'Scheduled time must be at least 1 minute in the future.'];
        }
        if ($ts > ($now + (self::MAX_LEAD_DAYS * 86400))) {
            return ['ok' => false, 'error' => 'Scheduled time cannot be more than ' . self::MAX_LEAD_DAYS . ' days in the future.'];
        }

        return [
            'ok' => true,
            'utc' => $utc->format('Y-m-d\TH:i:s\Z'),
            'timestamp' => $ts,
        ];
    }

    /**
     * Validate a create-scheduled-message request payload.
     *
     * @param array<string, mixed> $payload
     * @return array{ok: bool, local_number?: string, remote_number?: string, message?: string, scheduled_at_utc?: string, error?: string}
     */
    public static function validateCreatePayload(array $payload, string $rawLocalNumber, ?int $nowTs = null): array
    {
        $groupUuid = isset($payload['group_uuid']) && is_string($payload['group_uuid']) ? trim($payload['group_uuid']) : '';
        if ($groupUuid !== '') {
            return ['ok' => false, 'error' => 'Scheduled messages currently support 1-on-1 SMS conversations only.'];
        }

        $localNumber = Canonical::wire($rawLocalNumber);
        if (!self::isValidRecipientNumber($localNumber)) {
            return ['ok' => false, 'error' => 'This extension does not have a texting number configured.'];
        }

        $rawRemote = $payload['remote_number'] ?? null;
        $remoteNumber = is_string($rawRemote) ? Canonical::wire($rawRemote) : '';
        if (!self::isValidRecipientNumber($remoteNumber)) {
            return ['ok' => false, 'error' => 'A valid recipient phone number is required.'];
        }
        if ($remoteNumber === $localNumber) {
            return ['ok' => false, 'error' => 'Cannot schedule a message to your own texting number.'];
        }

        $rawMessage = $payload['message'] ?? null;
        if (!is_string($rawMessage) || strpos($rawMessage, "\0") !== false) {
            return ['ok' => false, 'error' => 'Message text is required.'];
        }
        $message = trim($rawMessage);
        if ($message === '') {
            return ['ok' => false, 'error' => 'Message text cannot be empty.'];
        }
        $len = function_exists('mb_strlen') ? mb_strlen($message, 'UTF-8') : strlen($message);
        if ($len > self::MAX_BODY_LEN) {
            return ['ok' => false, 'error' => 'Message text must be ' . self::MAX_BODY_LEN . ' characters or fewer.'];
        }

        $parsedTime = self::parseScheduledAt($payload['scheduled_at'] ?? null, $nowTs);
        if (!$parsedTime['ok']) {
            return ['ok' => false, 'error' => $parsedTime['error']];
        }

        return [
            'ok' => true,
            'local_number' => $localNumber,
            'remote_number' => $remoteNumber,
            'message' => $message,
            'scheduled_at_utc' => $parsedTime['utc'],
        ];
    }

    /**
     * SQL expression emitting strict UTC ISO-8601 (`YYYY-MM-DD"T"HH24:MI:SS"Z"`) regardless
     * of the PostgreSQL session timezone so every browser parses `scheduled_at` unambiguously.
     */
    public static function utcIsoColumnExpr(string $column = 'scheduled_at'): string
    {
        return "to_char({$column} AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"')";
    }

    /**
     * Atomic PostgreSQL single-row claim query (`LIMIT 1 FOR UPDATE SKIP LOCKED`) so each worker
     * iteration locks and processes one message at a time — preventing batch stranding on crashes
     * or slow carrier timeouts.
     */
    public static function claimNextDueMessageSql(): string
    {
        return "UPDATE webtexting_scheduled_messages
                SET status = 'processing',
                    updated_at = NOW()
                WHERE scheduled_message_uuid = (
                    SELECT scheduled_message_uuid
                    FROM webtexting_scheduled_messages
                    WHERE status = 'pending'
                      AND scheduled_at <= NOW()
                    ORDER BY scheduled_at ASC
                    LIMIT 1
                    FOR UPDATE SKIP LOCKED
                )
                RETURNING scheduled_message_uuid, domain_uuid, extension_uuid,
                          local_number, remote_number, group_uuid, message, " . self::utcIsoColumnExpr('scheduled_at') . " AS scheduled_at";
    }

    /**
     * Marks rows stuck in 'processing' past the timeout as 'failed' (never back to 'pending',
     * which would risk double-sending an SMS if the worker crashed after carrier submission).
     */
    public static function markStuckProcessingFailedSql(int $stuckMinutes = self::STUCK_PROCESSING_MINUTES): string
    {
        $mins = max(1, min($stuckMinutes, 1440));
        return "UPDATE webtexting_scheduled_messages
                SET status = 'failed',
                    error_message = 'Worker interrupted before delivery confirmation; check conversation before resending.',
                    updated_at = NOW()
                WHERE status = 'processing'
                  AND updated_at < (NOW() - INTERVAL '{$mins} minutes')";
    }

    /**
     * Ownership verification SQL run at send time before calling Messages::OutgoingSMS
     * so a texting number reassigned to another extension or tenant never sends under the new owner.
     */
    public static function verifyOwnershipSql(): string
    {
        return "SELECT 1
                FROM webtexting_destinations
                WHERE domain_uuid = :domain_uuid
                  AND extension_uuid = :extension_uuid
                  AND phone_number = :local_number
                LIMIT 1";
    }

    /**
     * Deliver a single claimed scheduled row after re-verifying number ownership.
     * Never throws; returns the final DB status payload for the worker to persist.
     *
     * @param array<string, mixed> $row
     * @param callable|null        $verifyOwnerFn Optional fn(string $domainUUID, string $extensionUUID, string $localNumber): bool
     * @return array{status: string, sent_message_uuid: ?string, error_message: ?string}
     */
    public static function processClaimedRow(
        array $row,
        callable $sendFn,
        ?callable $saveOutgoingFn = null,
        ?callable $updateStatusFn = null,
        ?object $db = null,
        ?callable $verifyOwnerFn = null
    ): array {
        $domainUUID = is_string($row['domain_uuid'] ?? null) ? $row['domain_uuid'] : '';
        $extensionUUID = is_string($row['extension_uuid'] ?? null) ? $row['extension_uuid'] : '';
        $localNumber = Canonical::wire($row['local_number'] ?? '');
        $remoteNumber = Canonical::wire($row['remote_number'] ?? '');
        $message = is_string($row['message'] ?? null) ? trim($row['message']) : '';

        if (
            $domainUUID === ''
            || $extensionUUID === ''
            || !self::isValidRecipientNumber($localNumber)
            || !self::isValidRecipientNumber($remoteNumber)
            || $message === ''
        ) {
            return [
                'status' => self::STATUS_FAILED,
                'sent_message_uuid' => null,
                'error_message' => 'Scheduled message row is missing required fields.',
            ];
        }

        // Re-verify (domain_uuid, extension_uuid, local_number) ownership at send time (#57 MF-3)
        try {
            if ($verifyOwnerFn !== null) {
                $stillOwned = (bool)$verifyOwnerFn($domainUUID, $extensionUUID, $localNumber);
            } else {
                $ownerDb = $db ?? new database;
                $ownerRow = $ownerDb->select(
                    self::verifyOwnershipSql(),
                    [
                        'domain_uuid' => $domainUUID,
                        'extension_uuid' => $extensionUUID,
                        'local_number' => $localNumber,
                    ],
                    'column'
                );
                $stillOwned = !empty($ownerRow);
            }
            if (!$stillOwned) {
                return [
                    'status' => self::STATUS_FAILED,
                    'sent_message_uuid' => null,
                    'error_message' => 'Originating texting number is no longer assigned to this extension.',
                ];
            }
        } catch (\Throwable $e) {
            error_log('ScheduledMessageHelper ownership check error: ' . $e->getMessage());
            return [
                'status' => self::STATUS_FAILED,
                'sent_message_uuid' => null,
                'error_message' => 'Could not verify texting number ownership.',
            ];
        }

        $messageUUID = function_exists('uuid') ? uuid() : sprintf(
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
                $saved = $saveOutgoingFn($extensionUUID, $domainUUID, $localNumber, $remoteNumber, $message, $messageUUID);
            } else {
                $saved = Messages::OutgoingSMS($extensionUUID, $domainUUID, $localNumber, $remoteNumber, $message, $messageUUID);
            }
            if ($saved === false) {
                return [
                    'status' => self::STATUS_FAILED,
                    'sent_message_uuid' => null,
                    'error_message' => 'Originating texting number is no longer configured.',
                ];
            }

            $rawResult = $sendFn($localNumber, $remoteNumber, $message);
            $normalized = OutboundDeliveryHelper::normalizeProviderResult(is_string($rawResult) ? $rawResult : '');
            $delivered = !empty($normalized['ok']);

            if ($updateStatusFn !== null) {
                $updateStatusFn($messageUUID, $delivered, $domainUUID);
            } else {
                Messages::UpdateStatus($messageUUID, $delivered, $domainUUID, $db);
            }

            return [
                'status' => $delivered ? self::STATUS_SENT : self::STATUS_FAILED,
                'sent_message_uuid' => $messageUUID,
                'error_message' => $delivered ? null : OutboundDeliveryHelper::sanitizeErrorMessage($normalized['error'] ?? 'Delivery failed.'),
            ];
        } catch (\Throwable $e) {
            error_log('ScheduledMessageHelper::processClaimedRow error: ' . $e->getMessage());
            try {
                if ($updateStatusFn !== null) {
                    $updateStatusFn($messageUUID, false, $domainUUID);
                } elseif (class_exists('Messages')) {
                    Messages::UpdateStatus($messageUUID, false, $domainUUID, $db);
                }
            } catch (\Throwable $ignored) {
                // Best-effort failure persistence
            }
            return [
                'status' => self::STATUS_FAILED,
                'sent_message_uuid' => $messageUUID,
                'error_message' => 'Message delivery encountered an unexpected error.',
            ];
        }
    }
}
