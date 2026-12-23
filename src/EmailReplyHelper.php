<?php
declare(strict_types=1);

require_once __DIR__ . '/Canonical.php';

/**
 * Pure validation & normalization helpers for email-reply-hook.php (#69).
 *
 * When a user replies by email via sms.callpipe.com's email gateway, the gateway
 * dispatches the outbound SMS and POSTs the sent reply here so it is recorded in
 * `webtexting_messages` and `webtexting_threads` (making the full conversation
 * visible in Web Texting and available for future Linphone backfill, #106).
 */
final class EmailReplyHelper
{
    public const MAX_CONTENT_LEN = 10000;
    private const UUID_REGEX = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/';

    public static function verifyClientSecret(string $expected, $given): bool
    {
        if ($expected === '' || !is_string($given) || $given === '') {
            return false;
        }
        return hash_equals($expected, $given);
    }

    public static function isValidUuid($value): bool
    {
        return is_string($value) && preg_match(self::UUID_REGEX, $value) === 1;
    }

    public static function isValidPhoneShape(string $canonical): bool
    {
        // Permit canonical 11-digit NANP (1NXXNXXXXXX), 5-6 digit shortcodes, and +E.164 international numbers
        return preg_match('/^\+?\d{5,15}$/', $canonical) === 1;
    }

    /**
     * Validates and normalizes an email-reply webhook payload.
     *
     * Expected fields:
     *  - From (or MSISDN): customer's local SMS-enabled DID (canonicalized to 1NXXNXXXXXX)
     *  - To: remote recipient number (canonicalized to 1NXXNXXXXXX, shortcode, or +E.164)
     *  - Content (or Message): non-empty reply text (no NUL bytes, max 10,000 chars)
     *  - MessageUUID (or Id, optional): caller-supplied UUID for idempotent retries
     *  - Delivered (optional, bool, default true): carrier send outcome
     *
     * @param array<string, mixed> $payload
     * @return array{ok: true, from: string, to: string, content: string, messageUUID: ?string, delivered: bool}|array{ok: false, error: string}
     */
    public static function validatePayload(array $payload): array
    {
        $rawFrom = $payload['From'] ?? ($payload['MSISDN'] ?? null);
        $rawTo = $payload['To'] ?? null;

        if (!is_string($rawFrom) || trim($rawFrom) === '') {
            return ['ok' => false, 'error' => 'From (or MSISDN) phone number is required'];
        }
        if (!is_string($rawTo) || trim($rawTo) === '') {
            return ['ok' => false, 'error' => 'To phone number is required'];
        }

        $from = Canonical::wire(trim($rawFrom));
        $to = Canonical::wire(trim($rawTo));
        if (!is_string($from) || $from === '' || !self::isValidPhoneShape($from)) {
            return ['ok' => false, 'error' => 'invalid From phone number'];
        }
        if (!is_string($to) || $to === '' || !self::isValidPhoneShape($to)) {
            return ['ok' => false, 'error' => 'invalid To phone number'];
        }

        $rawContent = $payload['Content'] ?? ($payload['Message'] ?? null);
        if (!is_string($rawContent)) {
            return ['ok' => false, 'error' => 'Content text is required'];
        }
        if (strpos($rawContent, "\0") !== false) {
            return ['ok' => false, 'error' => 'Content must not contain NUL bytes'];
        }
        $content = trim($rawContent);
        if ($content === '') {
            return ['ok' => false, 'error' => 'Content must not be empty'];
        }
        $len = function_exists('mb_strlen') ? mb_strlen($content, 'UTF-8') : strlen($content);
        if ($len > self::MAX_CONTENT_LEN) {
            return ['ok' => false, 'error' => 'Content exceeds maximum length of ' . self::MAX_CONTENT_LEN . ' characters'];
        }

        $rawUuid = null;
        if (array_key_exists('MessageUUID', $payload) && $payload['MessageUUID'] !== null && $payload['MessageUUID'] !== '') {
            $rawUuid = $payload['MessageUUID'];
        } else if (array_key_exists('Id', $payload) && $payload['Id'] !== null && $payload['Id'] !== '') {
            $rawUuid = $payload['Id'];
        }

        $messageUUID = null;
        if ($rawUuid !== null) {
            if (!is_string($rawUuid) || !self::isValidUuid(trim($rawUuid))) {
                return ['ok' => false, 'error' => 'MessageUUID must be a valid UUID'];
            }
            $messageUUID = strtolower(trim($rawUuid));
        }

        $delivered = true;
        if (array_key_exists('Delivered', $payload) && $payload['Delivered'] !== null) {
            if (!is_bool($payload['Delivered'])) {
                return ['ok' => false, 'error' => 'Delivered must be a boolean'];
            }
            $delivered = $payload['Delivered'];
        }

        return [
            'ok' => true,
            'from' => $from,
            'to' => $to,
            'content' => $content,
            'messageUUID' => $messageUUID,
            'delivered' => $delivered,
        ];
    }
}
