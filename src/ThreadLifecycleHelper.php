<?php
declare(strict_types=1);

/**
 * Pure helpers for conversation archive and soft-delete lifecycle (#92, #59, #106).
 *
 * Soft-delete uses a `deleted_at` watermark on `webtexting_threads` so:
 *  - Deleted threads stay hidden while `last_message <= deleted_at`.
 *  - New incoming/outgoing messages after `deleted_at` cleanly start a fresh view
 *    of the thread without resurrecting messages at or before `deleted_at`.
 *  - Future cross-channel backfill (#106) can filter `start_stamp::timestamptz > deleted_at`.
 */
final class ThreadLifecycleHelper
{
    public const VIEW_ACTIVE = 'active';
    public const VIEW_ARCHIVED = 'archived';

    public const ACTION_ARCHIVE = 'archive';
    public const ACTION_UNARCHIVE = 'unarchive';
    public const ACTION_DELETE = 'delete';

    private const UUID_REGEX = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/';

    public static function isValidUuid($value): bool
    {
        return is_string($value) && preg_match(self::UUID_REGEX, $value) === 1;
    }

    public static function normalizeView($raw): string
    {
        if (is_string($raw) && strtolower(trim($raw)) === self::VIEW_ARCHIVED) {
            return self::VIEW_ARCHIVED;
        }
        return self::VIEW_ACTIVE;
    }

    public static function validateAction($raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $normalized = strtolower(trim($raw));
        if (in_array($normalized, [self::ACTION_ARCHIVE, self::ACTION_UNARCHIVE, self::ACTION_DELETE], true)) {
            return $normalized;
        }
        return null;
    }

    /**
     * Returns SQL predicate fragment (without leading AND) that filters out
     * soft-deleted threads and selects either active or archived threads.
     */
    public static function buildVisibilityWhereSql(string $view, string $alias = 'webtexting_threads'): string
    {
        $safeView = self::normalizeView($view);
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $alias)) {
            $alias = 'webtexting_threads';
        }
        $notDeleted = "({$alias}.deleted_at IS NULL OR {$alias}.last_message > {$alias}.deleted_at)";
        if ($safeView === self::VIEW_ARCHIVED) {
            return "{$notDeleted} AND {$alias}.archived_at IS NOT NULL";
        }
        return "{$notDeleted} AND {$alias}.archived_at IS NULL";
    }

    /**
     * Validates all supplied thread-action target identifiers and returns them together
     * so callers can AND every provided predicate (preventing mismatched thread_uuid +
     * route key from mutating the wrong conversation, #92/#59).
     *
     * Returns null when no valid identifier is provided, any supplied identifier is
     * malformed, or both group_uuid and remote_number are supplied simultaneously.
     *
     * @param array<string, mixed> $payload
     * @return array{thread_uuid?: string, group_uuid?: string, remote_number?: string}|null
     */
    public static function resolveTargetScopes(array $payload): ?array
    {
        $scopes = [];

        if (isset($payload['thread_uuid']) && $payload['thread_uuid'] !== null && $payload['thread_uuid'] !== '') {
            if (!is_string($payload['thread_uuid']) || !self::isValidUuid(trim($payload['thread_uuid']))) {
                return null;
            }
            $scopes['thread_uuid'] = trim($payload['thread_uuid']);
        }

        if (isset($payload['group_uuid']) && $payload['group_uuid'] !== null && $payload['group_uuid'] !== '') {
            if (!is_string($payload['group_uuid']) || !self::isValidUuid(trim($payload['group_uuid']))) {
                return null;
            }
            $scopes['group_uuid'] = trim($payload['group_uuid']);
        }

        if (isset($payload['remote_number']) && $payload['remote_number'] !== null && $payload['remote_number'] !== '') {
            if (!is_string($payload['remote_number'])) {
                return null;
            }
            $raw = trim($payload['remote_number']);
            $canon = class_exists('Canonical') ? Canonical::wire($raw) : preg_replace('/\D/', '', $raw);
            if (!is_string($canon) || $canon === '') {
                return null;
            }
            $scopes['remote_number'] = $canon;
        }

        if (empty($scopes)) {
            return null;
        }
        // A thread cannot simultaneously be a group thread and a 1:1 remote_number thread
        if (isset($scopes['group_uuid']) && isset($scopes['remote_number'])) {
            return null;
        }

        return $scopes;
    }
}
