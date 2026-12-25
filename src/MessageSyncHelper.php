<?php
declare(strict_types=1);

require_once __DIR__ . '/Canonical.php';
require_once __DIR__ . '/ThreadLifecycleHelper.php';

/**
 * Pure validation, keyset pagination, SQL builders, and row normalization helpers for
 * cross-channel message sync, non-deleted history backfill, and synced conversation deletion (#106).
 *
 * Syncs messages across Web Texting, sms.callpipe.com email-gateway replies (#69), automated
 * replies (#35/#56/#57), and Linphone/Flexisip sync clients while strictly honoring
 * `webtexting_threads.deleted_at` tombstones so deleted conversations never resurrect on backfill.
 */
final class MessageSyncHelper
{
    public const DEFAULT_LIMIT = 100;
    public const MAX_LIMIT = 200;
    public const SYNC_SECRET_SETTING = 'webtexting_sync_token';
    public const TOMBSTONE_RULE = 'delete_messages_at_or_before_deleted_at';

    private const ISO8601_UTC_OR_OFFSET_REGEX = '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/i';

    public static function isJsonContentType($contentTypeHeader): bool
    {
        if (!is_string($contentTypeHeader) || trim($contentTypeHeader) === '') {
            return false;
        }
        $mediaType = strtolower(trim(explode(';', $contentTypeHeader, 2)[0]));
        return $mediaType === 'application/json';
    }

    public static function isValidUuid($raw): bool
    {
        return is_string($raw)
            && preg_match('/\A[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\z/', trim($raw)) === 1;
    }

    /**
     * Extract bearer or client-secret token from HTTP headers (including Apache's
     * `REDIRECT_HTTP_AUTHORIZATION` fallback) without throwing.
     *
     * @param array<string, mixed> $server
     */
    public static function extractServiceToken(array $server): ?string
    {
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
            $auth = isset($server[$key]) && is_string($server[$key]) ? trim($server[$key]) : '';
            if ($auth !== '' && stripos($auth, 'Bearer ') === 0) {
                $token = trim(substr($auth, 7));
                if ($token !== '') {
                    return $token;
                }
            }
        }
        $clientSecret = isset($server['HTTP_X_CLIENT_SECRET']) && is_string($server['HTTP_X_CLIENT_SECRET'])
            ? trim($server['HTTP_X_CLIENT_SECRET'])
            : '';
        if ($clientSecret !== '') {
            return $clientSecret;
        }
        return null;
    }

    public static function verifyServiceToken(string $expected, ?string $given): bool
    {
        if ($expected === '' || $given === null || $given === '') {
            return false;
        }
        return hash_equals($expected, $given);
    }

    /**
     * Strictly parse an optional ISO-8601 timestamp with explicit timezone (`Z` or `±HH:MM`).
     * Rejects loose phrases like `yesterday Z` or unencoded spaces.
     *
     * @return array{ok: bool, utc?: ?string, error?: string}
     */
    public static function parseIsoTimestamp($raw, string $fieldName = 'since'): array
    {
        if ($raw === null || $raw === '') {
            return ['ok' => true, 'utc' => null];
        }
        if (!is_string($raw)) {
            return ['ok' => false, 'error' => "Invalid {$fieldName} timestamp."];
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return ['ok' => true, 'utc' => null];
        }
        if (preg_match(self::ISO8601_UTC_OR_OFFSET_REGEX, $trimmed) !== 1) {
            return ['ok' => false, 'error' => "{$fieldName} must be an ISO-8601 timestamp with timezone (e.g. 2026-12-25T00:00:00Z)."];
        }
        try {
            $dt = new \DateTimeImmutable($trimmed);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => "Invalid {$fieldName} timestamp format."];
        }
        return [
            'ok' => true,
            'utc' => $dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
        ];
    }

    /**
     * Backwards-compatible alias for `parseIsoTimestamp($raw, 'since')`.
     *
     * @return array{ok: bool, utc?: ?string, error?: string}
     */
    public static function parseSinceCursor($raw): array
    {
        return self::parseIsoTimestamp($raw, 'since');
    }

    public static function clampLimit($raw): int
    {
        if (!is_numeric($raw)) {
            return self::DEFAULT_LIMIT;
        }
        $n = (int)$raw;
        if ($n < 1) {
            return 1;
        }
        if ($n > self::MAX_LIMIT) {
            return self::MAX_LIMIT;
        }
        return $n;
    }

    public static function isDbError($dbResult, $dbMessage): bool
    {
        if ($dbResult !== false) {
            return false;
        }
        $code = is_array($dbMessage) && isset($dbMessage['code']) ? (string)$dbMessage['code'] : '';
        return $code !== '' && $code !== '200';
    }

    public static function utcIsoColumnExpr(string $column, bool $isTimestamptz = true): string
    {
        if ($isTimestamptz) {
            return "to_char({$column} AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"')";
        }
        // `webtexting_messages.start_stamp` is `timestamp without time zone` (UTC on sfo/sfo2)
        return "to_char({$column}, 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"')";
    }

    /**
     * Build SQL to backfill non-deleted messages (both inbound and outbound — including Web Texting,
     * email-gateway #69 replies, and auto-replies) for a single `(domain_uuid, extension_uuid, local_number)`.
     *
     * Uses `NOT EXISTS` against `webtexting_threads` (safe even if duplicate thread rows exist) so
     * any message with `m.start_stamp <= (t.deleted_at AT TIME ZONE 'UTC')` is strictly excluded.
     * Uses deterministic keyset pagination on `(m.start_stamp ASC, m.message_uuid ASC)` fetching
     * `$limit + 1` rows so `has_more` is exact.
     */
    public static function buildBackfillMessagesSql(bool $hasSince, bool $hasAfterUuid, int $limit): string
    {
        $fetchLimit = self::clampLimit($limit) + 1;
        $sentAtIso = self::utcIsoColumnExpr('m.start_stamp', false);

        $cursorWhere = '';
        if ($hasSince && $hasAfterUuid) {
            $cursorWhere = "AND (
                                m.start_stamp > (:since_utc::timestamptz AT TIME ZONE 'UTC')
                                OR (
                                    m.start_stamp = (:since_utc::timestamptz AT TIME ZONE 'UTC')
                                    AND m.message_uuid > :after_uuid::uuid
                                )
                            )";
        } elseif ($hasSince) {
            $cursorWhere = "AND m.start_stamp >= (:since_utc::timestamptz AT TIME ZONE 'UTC')";
        }

        return "SELECT m.message_uuid, m.direction, m.from_number, m.to_number,
                       m.group_uuid, m.content_type, m.message, m.delivered,
                       {$sentAtIso} AS sent_at,
                       g.members AS group_members
                FROM webtexting_messages m
                LEFT JOIN webtexting_groups g
                  ON g.group_uuid = m.group_uuid
                 AND g.domain_uuid = m.domain_uuid
                WHERE m.domain_uuid = :domain_uuid
                  AND m.extension_uuid = :extension_uuid
                  AND (
                      (m.direction = 'incoming' AND m.to_number = :local_number)
                      OR (m.direction = 'outgoing' AND m.from_number = :local_number)
                  )
                  AND NOT EXISTS (
                      SELECT 1
                      FROM webtexting_threads t
                      WHERE t.domain_uuid = m.domain_uuid
                        AND t.local_number = :local_number
                        AND t.deleted_at IS NOT NULL
                        AND m.start_stamp <= (t.deleted_at AT TIME ZONE 'UTC')
                        AND (
                            (m.group_uuid IS NOT NULL AND t.group_uuid = m.group_uuid)
                            OR (
                                m.group_uuid IS NULL
                                AND t.group_uuid IS NULL
                                AND t.remote_number = CASE
                                    WHEN m.direction = 'incoming' THEN m.from_number
                                    ELSE m.to_number
                                END
                            )
                        )
                  )
                  {$cursorWhere}
                ORDER BY m.start_stamp ASC, m.message_uuid ASC
                LIMIT {$fetchLimit}";
    }

    /**
     * Build SQL to fetch soft-deleted conversation tombstones including `last_message` and
     * `revived` (`last_message > deleted_at`) so clients apply the watermark rule
     * (`delete_messages_at_or_before_deleted_at`) without wiping newly arrived post-delete texts.
     */
    public static function buildDeletedThreadsSql(bool $hasSince): string
    {
        $deletedIso = self::utcIsoColumnExpr('deleted_at', true);
        $lastMsgIso = self::utcIsoColumnExpr('last_message', true);
        $sinceClause = $hasSince ? "AND deleted_at >= :since_utc::timestamptz" : "";
        return "SELECT thread_uuid, local_number, remote_number, group_uuid,
                       {$deletedIso} AS deleted_at,
                       {$lastMsgIso} AS last_message,
                       (last_message IS NOT NULL AND last_message > deleted_at) AS revived
                FROM webtexting_threads
                WHERE domain_uuid = :domain_uuid
                  AND local_number = :local_number
                  AND deleted_at IS NOT NULL
                  {$sinceClause}
                ORDER BY deleted_at ASC, thread_uuid ASC";
    }

    /**
     * Build SQL to fetch currently archived (non-deleted) conversations for cross-client state sync.
     */
    public static function buildArchivedThreadsSql(): string
    {
        $archivedIso = self::utcIsoColumnExpr('archived_at', true);
        return "SELECT thread_uuid, local_number, remote_number, group_uuid, {$archivedIso} AS archived_at
                FROM webtexting_threads
                WHERE domain_uuid = :domain_uuid
                  AND local_number = :local_number
                  AND archived_at IS NOT NULL
                  AND (deleted_at IS NULL OR last_message > deleted_at)
                ORDER BY archived_at ASC, thread_uuid ASC";
    }

    /**
     * Format a raw tombstone row into a normalized DTO with boolean `revived`.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function formatDeletedThreadRow(array $row): array
    {
        $rawRevived = $row['revived'] ?? false;
        $revived = is_bool($rawRevived)
            ? $rawRevived
            : (is_string($rawRevived) && in_array(strtolower(trim($rawRevived)), ['t', 'true', '1', 'yes'], true));
        return [
            'thread_uuid' => (string)($row['thread_uuid'] ?? ''),
            'local_number' => (string)($row['local_number'] ?? ''),
            'remote_number' => isset($row['remote_number']) && is_string($row['remote_number']) && $row['remote_number'] !== '' ? $row['remote_number'] : null,
            'group_uuid' => isset($row['group_uuid']) && is_string($row['group_uuid']) && $row['group_uuid'] !== '' ? $row['group_uuid'] : null,
            'deleted_at' => (string)($row['deleted_at'] ?? ''),
            'last_message' => isset($row['last_message']) && is_string($row['last_message']) && $row['last_message'] !== '' ? $row['last_message'] : null,
            'revived' => $revived,
        ];
    }

    /**
     * Normalize a raw DB message row into a clean sync DTO (including `remote_number`,
     * boolean `delivered`, and optional structured `media` metadata).
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed>|null $media
     * @return array<string, mixed>
     */
    public static function formatMessageRow(array $row, ?array $media = null): array
    {
        $direction = (string)($row['direction'] ?? 'incoming');
        $from = (string)($row['from_number'] ?? '');
        $to = (string)($row['to_number'] ?? '');
        $remote = $direction === 'incoming' ? $from : $to;
        $rawDeliv = $row['delivered'] ?? null;
        $delivered = null;
        if (is_bool($rawDeliv)) {
            $delivered = $rawDeliv;
        } elseif (is_string($rawDeliv) && trim($rawDeliv) !== '') {
            $l = strtolower(trim($rawDeliv));
            $delivered = in_array($l, ['t', 'true', '1', 'yes'], true);
        } elseif (is_int($rawDeliv)) {
            $delivered = $rawDeliv !== 0;
        }

        $members = [];
        if (isset($row['group_members']) && is_string($row['group_members']) && trim($row['group_members']) !== '') {
            $members = array_values(array_filter(array_map('trim', explode(',', $row['group_members'])), static fn($m) => $m !== ''));
        }

        return [
            'message_uuid' => (string)($row['message_uuid'] ?? ''),
            'direction' => $direction,
            'from_number' => $from,
            'to_number' => $to,
            'remote_number' => $remote,
            'group_uuid' => isset($row['group_uuid']) && is_string($row['group_uuid']) && $row['group_uuid'] !== '' ? $row['group_uuid'] : null,
            'group_members' => $members,
            'content_type' => (string)($row['content_type'] ?? 'text/plain'),
            'body' => (string)($row['message'] ?? ''),
            'media' => $media,
            'delivered' => $delivered,
            'sent_at' => (string)($row['sent_at'] ?? ''),
        ];
    }
}
