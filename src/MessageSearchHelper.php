<?php
declare(strict_types=1);

require_once __DIR__ . '/CPIM.php';

/**
 * Pure, unit-testable helpers for conversation message search (#67).
 */
final class MessageSearchHelper
{
    public const MIN_QUERY_LEN = 2;
    public const MAX_QUERY_LEN = 200;
    public const DEFAULT_LIMIT = 50;
    public const MAX_LIMIT = 100;
    public const SQL_CAP = 200;

    /**
     * Escapes PostgreSQL LIKE wildcards using '!' as the escape character
     * (avoids pre-PHP-8.4 PDO backslash-quote parsing edge cases).
     */
    public static function escapeLikePattern(string $query): string
    {
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $query);
        return '%' . $escaped . '%';
    }

    /**
     * Post-filters SQL candidate rows, verifying inline-text CPIM bodies (skipping file-transfer XML
     * and CPIM header-only false positives) and accurately computing `hasMore` even when the SQL cap
     * was reached.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array{messages: array<int, array<string, mixed>>, hasMore: bool}
     */
    public static function filterRows(array $rows, string $query, int $limit, int $sqlCap = self::SQL_CAP): array
    {
        $matches = [];
        $hasMore = false;

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $bodyText = (string) ($row['message'] ?? '');
            if (($row['content_type'] ?? '') === 'message/cpim') {
                try {
                    $cpim = CPIM::fromString($bodyText);
                } catch (Throwable $e) {
                    continue;
                }
                if ($cpim->fileURL !== null) {
                    continue;
                }
                $bodyText = (string) ($cpim->body ?? '');
                $matched = function_exists('mb_stripos')
                    ? (mb_stripos($bodyText, $query, 0, 'UTF-8') !== false)
                    : (stripos($bodyText, $query) !== false);
                if (!$matched) {
                    continue;
                }
            }

            if (count($matches) >= $limit) {
                $hasMore = true;
                break;
            }

            $matches[] = [
                'message_uuid' => $row['message_uuid'] ?? '',
                'direction' => $row['direction'] ?? '',
                'from_number' => $row['from_number'] ?? '',
                'to_number' => $row['to_number'] ?? '',
                'group_uuid' => $row['group_uuid'] ?? null,
                'start_stamp' => $row['start_stamp'] ?? '',
                'body' => $bodyText,
            ];
        }

        // If the SQL query saturated its cap, older matches may still exist beyond the fetched window
        if (!$hasMore && count($rows) >= $sqlCap) {
            $hasMore = true;
        }

        return [
            'messages' => $matches,
            'hasMore' => $hasMore,
        ];
    }
}
