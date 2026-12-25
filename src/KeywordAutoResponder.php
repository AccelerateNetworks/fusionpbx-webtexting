<?php
declare(strict_types=1);

/**
 * Automated keyword response engine for inbound 1-on-1 SMS (#56).
 *
 * Rules are stored in `webtexting_message_templates` with:
 *   - template_type    = 'Keyword Auto-Response'
 *   - template_subject = comma-separated trigger keywords (e.g. 'STOP, UNSUBSCRIBE')
 *   - template_body    = automated reply text
 *   - template_enabled = 'true' / 'false'
 *
 * Matching is exact whole-message (case-insensitive, trimmed, trailing punctuation ignored)
 * so normal conversational sentences like "Please stop by at 3pm" never trigger STOP.
 * Group MMS threads, non-text messages, and self-sent messages are never auto-replied.
 */
final class KeywordAutoResponder
{
    public const TEMPLATE_TYPE_QUICK_RESPONSE = 'Quick Response';
    public const TEMPLATE_TYPE_KEYWORD_AUTO_RESPONSE = 'Keyword Auto-Response';
    public const MAX_KEYWORD_LEN = 64;
    public const MAX_KEYWORDS_PER_RULE = 20;
    public const DEDUP_WINDOW_SECONDS = 300; // 5-minute cooldown per remote number + reply body

    /**
     * Normalize an inbound message or configured keyword for exact whole-message matching.
     * Checks control chars (\r, \n, \0) BEFORE trim() because PHP trim() strips NUL/CR/LF.
     * Returns '' for empty, multi-line, NUL-containing, or > MAX_KEYWORD_LEN strings.
     */
    public static function normalizeKeyword($raw): string
    {
        if (!is_string($raw) || preg_match('/[\r\n\0]/', $raw) === 1) {
            return '';
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return '';
        }
        // Strip trailing sentence punctuation like "STOP!" or "help?"
        $stripped = preg_replace('/[!?.:,;]+$/u', '', $trimmed);
        $stripped = is_string($stripped) ? trim($stripped) : $trimmed;
        if ($stripped === '') {
            return '';
        }
        // Collapse internal runs of whitespace to a single space
        $collapsed = preg_replace('/\s+/u', ' ', $stripped);
        $collapsed = is_string($collapsed) ? $collapsed : $stripped;

        $len = function_exists('mb_strlen') ? mb_strlen($collapsed, 'UTF-8') : strlen($collapsed);
        if ($len > self::MAX_KEYWORD_LEN) {
            return '';
        }

        return function_exists('mb_strtoupper')
            ? mb_strtoupper($collapsed, 'UTF-8')
            : strtoupper($collapsed);
    }

    /**
     * Parse a comma/semicolon/newline-separated list of trigger keywords strictly,
     * reporting whether any token exceeded MAX_KEYWORD_LEN or total count exceeded MAX_KEYWORDS_PER_RULE.
     *
     * @return array{keywords: string[], too_many: bool, too_long: bool, has_control: bool}
     */
    public static function parseTriggerKeywordsStrict($raw): array
    {
        if (!is_string($raw) || trim($raw) === '') {
            return ['keywords' => [], 'too_many' => false, 'too_long' => false, 'has_control' => false];
        }
        if (strpos($raw, "\0") !== false) {
            return ['keywords' => [], 'too_many' => false, 'too_long' => false, 'has_control' => true];
        }
        $parts = preg_split('/[,;\r\n]+/', $raw);
        if (!is_array($parts)) {
            return ['keywords' => [], 'too_many' => false, 'too_long' => false, 'has_control' => false];
        }
        $seen = [];
        $out = [];
        $tooMany = false;
        $tooLong = false;
        foreach ($parts as $part) {
            $trimmed = trim($part);
            if ($trimmed === '') {
                continue;
            }
            $stripped = preg_replace('/[!?.:,;]+$/u', '', $trimmed);
            $stripped = is_string($stripped) ? trim($stripped) : $trimmed;
            $collapsed = preg_replace('/\s+/u', ' ', $stripped);
            $collapsed = is_string($collapsed) ? $collapsed : $stripped;
            $len = function_exists('mb_strlen') ? mb_strlen($collapsed, 'UTF-8') : strlen($collapsed);
            if ($len > self::MAX_KEYWORD_LEN) {
                $tooLong = true;
                continue;
            }
            $norm = self::normalizeKeyword($part);
            if ($norm === '' || isset($seen[$norm])) {
                continue;
            }
            if (count($out) >= self::MAX_KEYWORDS_PER_RULE) {
                $tooMany = true;
                continue;
            }
            $seen[$norm] = true;
            $out[] = $norm;
        }
        return [
            'keywords' => $out,
            'too_many' => $tooMany,
            'too_long' => $tooLong,
            'has_control' => false,
        ];
    }

    /**
     * Parse a comma/semicolon/newline-separated list of trigger keywords into unique,
     * normalized uppercase tokens.
     *
     * @return string[]
     */
    public static function parseTriggerKeywords($raw): array
    {
        return self::parseTriggerKeywordsStrict($raw)['keywords'];
    }

    /**
     * Format parsed keywords into a canonical comma-separated display/storage string.
     *
     * @param string[] $keywords
     */
    public static function formatTriggerKeywords(array $keywords): string
    {
        return implode(', ', $keywords);
    }

    /**
     * Normalize template_type: preserve unknown non-empty types on edit, canonicalize known types,
     * and default empty strings to Quick Response.
     */
    public static function normalizeTemplateType($raw): string
    {
        if (!is_string($raw)) {
            return self::TEMPLATE_TYPE_QUICK_RESPONSE;
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return self::TEMPLATE_TYPE_QUICK_RESPONSE;
        }
        $lower = strtolower($trimmed);
        if ($lower === strtolower(self::TEMPLATE_TYPE_KEYWORD_AUTO_RESPONSE)) {
            return self::TEMPLATE_TYPE_KEYWORD_AUTO_RESPONSE;
        }
        if ($lower === strtolower(self::TEMPLATE_TYPE_QUICK_RESPONSE)) {
            return self::TEMPLATE_TYPE_QUICK_RESPONSE;
        }
        return $trimmed;
    }

    /**
     * Returns true if $body normalizes to any keyword in $keywords (prevents self/ping-pong loops).
     *
     * @param string[] $keywords
     */
    public static function bodyMatchesAnyKeyword(string $body, array $keywords): bool
    {
        $normBody = self::normalizeKeyword($body);
        if ($normBody === '') {
            return false;
        }
        return in_array($normBody, $keywords, true);
    }

    public static function isTemplateEnabled(array $row): bool
    {
        if (!array_key_exists('template_enabled', $row)) {
            return true;
        }
        $raw = $row['template_enabled'];
        if (is_bool($raw)) {
            return $raw;
        }
        if ($raw === null) {
            return true;
        }
        $lower = strtolower(trim((string)$raw));
        return !in_array($lower, ['false', '0', 'no', 'f', 'off'], true);
    }

    public static function isKeywordAutoResponseTemplate(array $row): bool
    {
        $type = isset($row['template_type']) && is_string($row['template_type'])
            ? strtolower(trim($row['template_type']))
            : '';
        return $type === strtolower(self::TEMPLATE_TYPE_KEYWORD_AUTO_RESPONSE);
    }

    /**
     * Check whether an inbound message is eligible for automated keyword replies.
     * Never auto-reply on group MMS threads, non-text messages, or self-sent messages.
     */
    public static function isEligibleInbound(string $from, string $to, ?string $groupUUID, string $contentType): bool
    {
        if ($groupUUID !== null && trim($groupUUID) !== '') {
            return false;
        }
        $fromTrim = trim($from);
        $toTrim = trim($to);
        if ($fromTrim === '' || $toTrim === '' || $fromTrim === $toTrim) {
            return false;
        }
        return strtolower(trim($contentType)) === 'text/plain';
    }

    /**
     * Build the SQL query & bound parameters that detect recent identical auto-replies
     * on `webtexting_messages` (`from_number`, `to_number`, `message`, `group_uuid IS NULL`).
     *
     * @return array{sql: string, params: array<string, string>}
     */
    public static function buildDedupQuery(
        string $domainUUID,
        string $extensionUUID,
        string $localNumber,
        string $remoteNumber,
        string $replyBody
    ): array {
        $sql = "SELECT 1 FROM webtexting_messages
                WHERE domain_uuid = :domain_uuid
                  AND extension_uuid = :extension_uuid
                  AND direction = 'outgoing'
                  AND group_uuid IS NULL
                  AND from_number = :from_number
                  AND to_number = :to_number
                  AND message = :message
                  AND start_stamp >= (NOW() - INTERVAL '" . self::DEDUP_WINDOW_SECONDS . " seconds')
                LIMIT 1";
        return [
            'sql' => $sql,
            'params' => [
                'domain_uuid' => $domainUUID,
                'extension_uuid' => $extensionUUID,
                'from_number' => $localNumber,
                'to_number' => $remoteNumber,
                'message' => $replyBody,
            ],
        ];
    }

    /**
     * Find the first matching enabled Keyword Auto-Response rule for an inbound message.
     *
     * @param array<int, array<string, mixed>> $templates
     * @return array{keyword: string, reply_body: string, template_uuid: string, template_name: string}|null
     */
    public static function matchTemplate(string $inboundMessage, array $templates): ?array
    {
        $normalizedInbound = self::normalizeKeyword($inboundMessage);
        if ($normalizedInbound === '') {
            return null;
        }

        foreach ($templates as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (!self::isKeywordAutoResponseTemplate($row) || !self::isTemplateEnabled($row)) {
                continue;
            }
            $replyBody = isset($row['template_body']) && is_string($row['template_body'])
                ? trim($row['template_body'])
                : '';
            if ($replyBody === '') {
                continue;
            }
            $keywords = self::parseTriggerKeywords($row['template_subject'] ?? '');
            if (in_array($normalizedInbound, $keywords, true)) {
                return [
                    'keyword' => $normalizedInbound,
                    'reply_body' => $replyBody,
                    'template_uuid' => isset($row['email_template_uuid']) && is_string($row['email_template_uuid'])
                        ? $row['email_template_uuid']
                        : '',
                    'template_name' => isset($row['template_name']) && is_string($row['template_name'])
                        ? $row['template_name']
                        : '',
                ];
            }
        }

        return null;
    }

    /**
     * Handle an inbound 1-on-1 SMS after it has been saved/delivered to the user.
     * Only called from Messages::IncomingSMS (never IncomingMMS / group threads).
     * Best-effort: never throws or breaks inbound delivery if an auto-reply fails.
     *
     * @param object        $destination     LocalNumber-compatible object with domainUUID, extensionUUID, number
     * @param callable|null $sendFn          Optional sender fn(string $from, string $to, string $body): string
     * @param object|null   $dbOverride      Optional database-compatible object for tests
     * @param callable|null $saveOutgoingFn  Optional saver fn(string $ext, string $dom, string $from, string $to, string $body, string $uuid): mixed
     * @param callable|null $updateStatusFn  Optional status updater fn(string $uuid, bool $delivered, string $domainUUID): mixed
     * @return array{matched: bool, keyword?: string, delivered?: bool, skipped_reason?: string}
     */
    public static function handleInboundSMS(
        object $destination,
        string $from,
        string $to,
        string $body,
        ?callable $sendFn = null,
        ?object $dbOverride = null,
        ?callable $saveOutgoingFn = null,
        ?callable $updateStatusFn = null
    ): array {
        if (!self::isEligibleInbound($from, $to, null, 'text/plain')) {
            return ['matched' => false];
        }
        if (self::normalizeKeyword($body) === '') {
            return ['matched' => false];
        }

        try {
            $db = $dbOverride ?? new database;
            $sql = "SELECT email_template_uuid, template_name, template_subject, template_body, template_type, template_enabled
                    FROM webtexting_message_templates
                    WHERE domain_uuid = :domain_uuid
                      AND LOWER(TRIM(COALESCE(template_type, ''))) = :template_type
                    ORDER BY update_date DESC NULLS LAST, insert_date DESC NULLS LAST, template_name ASC";
            $rows = $db->select($sql, [
                'domain_uuid' => $destination->domainUUID,
                'template_type' => strtolower(self::TEMPLATE_TYPE_KEYWORD_AUTO_RESPONSE),
            ], 'all');
            $templates = is_array($rows) ? $rows : [];

            $match = self::matchTemplate($body, $templates);
            if ($match === null) {
                return ['matched' => false];
            }

            $replyBody = $match['reply_body'];

            // Guard against ping-pong loops (reply body matching any enabled keyword rule in this domain)
            $allDomainKeywords = [];
            foreach ($templates as $tpl) {
                if (is_array($tpl) && self::isTemplateEnabled($tpl)) {
                    $allDomainKeywords = array_merge($allDomainKeywords, self::parseTriggerKeywords($tpl['template_subject'] ?? ''));
                }
            }
            if (self::bodyMatchesAnyKeyword($replyBody, $allDomainKeywords)) {
                error_log('KeywordAutoResponder: suppressing auto-reply whose body matches a configured keyword (' . $match['keyword'] . ')');
                return [
                    'matched' => true,
                    'keyword' => $match['keyword'],
                    'delivered' => false,
                    'skipped_reason' => 'loop_body_is_keyword',
                ];
            }

            // Guard against provider retries / rapid repeat bursts within 5 minutes
            $dedup = self::buildDedupQuery(
                $destination->domainUUID,
                $destination->extensionUUID,
                $to,
                $from,
                $replyBody
            );
            $recent = $db->select($dedup['sql'], $dedup['params'], 'column');
            if ($recent) {
                return [
                    'matched' => true,
                    'keyword' => $match['keyword'],
                    'delivered' => false,
                    'skipped_reason' => 'duplicate_within_window',
                ];
            }

            $replyUUID = function_exists('uuid') ? uuid() : bin2hex(random_bytes(16));
            if ($saveOutgoingFn !== null) {
                $saveOutgoingFn(
                    $destination->extensionUUID,
                    $destination->domainUUID,
                    $to,
                    $from,
                    $replyBody,
                    $replyUUID
                );
            } else {
                Messages::OutgoingSMS(
                    $destination->extensionUUID,
                    $destination->domainUUID,
                    $to,
                    $from,
                    $replyBody,
                    $replyUUID
                );
            }

            $rawResult = null;
            if ($sendFn !== null) {
                $rawResult = $sendFn($to, $from, $replyBody);
            } elseif (function_exists('outgoing_sms')) {
                $rawResult = outgoing_sms($to, $from, $replyBody);
            } else {
                error_log('KeywordAutoResponder: outgoing_sms() not available for keyword ' . $match['keyword']);
            }

            $delivered = false;
            if (is_string($rawResult)) {
                if (class_exists('OutboundDeliveryHelper')) {
                    $normalized = OutboundDeliveryHelper::normalizeProviderResult($rawResult);
                    $delivered = !empty($normalized['ok']);
                } else {
                    $parsed = json_decode($rawResult, true);
                    $status = is_array($parsed) && isset($parsed['statusCode']) ? (int)$parsed['statusCode'] : 0;
                    $delivered = $status >= 200 && $status < 300;
                }
            }

            if ($updateStatusFn !== null) {
                $updateStatusFn($replyUUID, $delivered, $destination->domainUUID);
            } else {
                Messages::UpdateStatus($replyUUID, $delivered, $destination->domainUUID, $dbOverride);
            }

            return [
                'matched' => true,
                'keyword' => $match['keyword'],
                'delivered' => $delivered,
            ];
        } catch (\Throwable $e) {
            error_log('KeywordAutoResponder::handleInboundSMS error: ' . $e->getMessage());
            return ['matched' => false];
        }
    }
}
