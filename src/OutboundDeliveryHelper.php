<?php
declare(strict_types=1);

require_once __DIR__ . '/Canonical.php';

/**
 * Normalizes outbound SMS/MMS hook requests, provider responses, and HTTP failure mapping (#1).
 */
class OutboundDeliveryHelper
{
    public const MAX_ERROR_LEN = 240;

    /**
     * Validate and normalize an incoming outbound-hook.php JSON payload from either the
     * Web UI (`extensionUUID`, `to`, `contentType`, `body`, `id`) or FreeSWITCH mod_curl
     * (`extension_uuid`, `to_user`, `type`, `_body`, `sip_h_X-Message-ID`).
     *
     * @param mixed $event Decoded stdClass or array from json_decode
     * @return array{ok: true, source: string, domainName: string, extensionUUID: string, to: ?string, contentType: string, body: string, dedupeID: ?string}|array{ok: false, statusCode: int, error: string}
     */
    public static function parseOutboundRequest($event): array
    {
        if (is_object($event)) {
            $data = (array)$event;
        } elseif (is_array($event)) {
            $data = $event;
        } else {
            return [
                'ok' => false,
                'statusCode' => 400,
                'error' => 'Invalid outbound message request payload.',
            ];
        }

        $domainName = isset($data['from_host']) && is_string($data['from_host'])
            ? trim($data['from_host'])
            : '';
        if ($domainName === '') {
            return [
                'ok' => false,
                'statusCode' => 400,
                'error' => 'Missing domain host for outbound message.',
            ];
        }

        $isWeb = array_key_exists('extensionUUID', $data) && $data['extensionUUID'] !== null;
        if ($isWeb) {
            $extensionUUID = is_string($data['extensionUUID']) ? trim($data['extensionUUID']) : '';
            $rawTo = $data['to'] ?? null;
            $contentType = isset($data['contentType']) && is_string($data['contentType']) && trim($data['contentType']) !== ''
                ? trim($data['contentType'])
                : 'text/plain';
            $body = isset($data['body']) && is_string($data['body']) ? rawurldecode($data['body']) : '';
            $dedupeID = isset($data['id']) && is_string($data['id']) && trim($data['id']) !== ''
                ? rawurldecode($data['id'])
                : null;
            $source = 'web';
        } else {
            $extensionUUID = isset($data['extension_uuid']) && is_string($data['extension_uuid'])
                ? trim($data['extension_uuid'])
                : '';
            $rawTo = $data['to_user'] ?? null;
            $contentType = isset($data['type']) && is_string($data['type']) && trim($data['type']) !== ''
                ? trim($data['type'])
                : 'text/plain';
            $body = isset($data['_body']) && is_string($data['_body']) ? rawurldecode($data['_body']) : '';
            $dedupeID = isset($data['sip_h_X-Message-ID']) && is_string($data['sip_h_X-Message-ID']) && trim($data['sip_h_X-Message-ID']) !== ''
                ? trim($data['sip_h_X-Message-ID'])
                : null;
            $source = 'freeswitch';
        }

        if ($extensionUUID === '') {
            return [
                'ok' => false,
                'statusCode' => 400,
                'error' => 'Missing extension identifier for outbound message.',
            ];
        }

        $to = Canonical::wire($rawTo);
        if ($contentType !== 'message/cpim' && ($to === null || $to === '')) {
            return [
                'ok' => false,
                'statusCode' => 400,
                'error' => 'Invalid destination phone number.',
            ];
        }

        return [
            'ok' => true,
            'source' => $source,
            'domainName' => $domainName,
            'extensionUUID' => $extensionUUID,
            'to' => $to,
            'contentType' => $contentType,
            'body' => $body,
            'dedupeID' => $dedupeID,
        ];
    }

    /**
     * Map an upstream gateway status code to a concise, customer-safe message (never exposing
     * internal carrier names, URLs, or auth internals). Timeout errors explicitly warn that
     * delivery could not be confirmed to reduce duplicate resends.
     */
    public static function customerErrorMessage(int $statusCode): string
    {
        if ($statusCode === 400 || $statusCode === 422) {
            return 'Message was rejected by the carrier. Check the recipient number and try again.';
        }
        if ($statusCode === 429) {
            return 'Too many messages sent at once. Please wait a moment and try again.';
        }
        if ($statusCode === 504) {
            return 'The messaging gateway timed out; your message may not have been sent.';
        }
        if ($statusCode === 401 || $statusCode === 403) {
            return 'Messaging service authentication failed. Please contact support.';
        }
        return 'The messaging gateway could not deliver your message. Please try again.';
    }

    /**
     * Parse the JSON response returned by a provider's outgoing_sms/outgoing_mms call.
     *
     * @param mixed $rawJson
     * @return array{ok: bool, statusCode: int, ReasonPhrase: string, error: string, rawError: string, sourceURL: string, timestamp: string}
     */
    public static function normalizeProviderResult($rawJson): array
    {
        $now = gmdate('c');
        if (!is_string($rawJson) || trim($rawJson) === '') {
            return [
                'ok' => false,
                'statusCode' => 502,
                'ReasonPhrase' => 'Bad Gateway',
                'error' => self::customerErrorMessage(502),
                'rawError' => 'empty provider response',
                'sourceURL' => '',
                'timestamp' => $now,
            ];
        }

        $decoded = json_decode($rawJson, true);
        if (!is_array($decoded)) {
            return [
                'ok' => false,
                'statusCode' => 502,
                'ReasonPhrase' => 'Bad Gateway',
                'error' => self::customerErrorMessage(502),
                'rawError' => 'non-JSON provider response',
                'sourceURL' => '',
                'timestamp' => $now,
            ];
        }

        $statusCode = isset($decoded['statusCode']) && is_numeric($decoded['statusCode'])
            ? (int)$decoded['statusCode']
            : 0;
        $reason = isset($decoded['ReasonPhrase']) && is_string($decoded['ReasonPhrase']) && trim($decoded['ReasonPhrase']) !== ''
            ? trim($decoded['ReasonPhrase'])
            : ($statusCode >= 200 && $statusCode < 300 ? 'OK' : 'Gateway Error');
        $sourceUrl = isset($decoded['sourceURL']) && is_string($decoded['sourceURL']) ? $decoded['sourceURL'] : '';
        $timestamp = isset($decoded['timestamp']) && is_string($decoded['timestamp']) && $decoded['timestamp'] !== ''
            ? $decoded['timestamp']
            : $now;

        $ok = ($statusCode >= 200 && $statusCode < 300);
        $rawError = '';
        $error = '';
        if (!$ok) {
            $effectiveStatus = $statusCode > 0 ? $statusCode : 502;
            if (isset($decoded['error']) && is_string($decoded['error']) && trim($decoded['error']) !== '') {
                $rawError = self::sanitizeErrorMessage($decoded['error']);
            }
            $error = self::customerErrorMessage($effectiveStatus);
        }

        return [
            'ok' => $ok,
            'statusCode' => $statusCode > 0 ? $statusCode : 502,
            'ReasonPhrase' => $reason,
            'error' => $error,
            'rawError' => $rawError,
            'sourceURL' => $sourceUrl,
            'timestamp' => $timestamp,
        ];
    }

    /**
     * Map an upstream gateway failure status code to an appropriate HTTP response code
     * for outbound-hook.php (never returning 505 HTTP Version Not Supported).
     */
    public static function httpStatusForFailure(int $upstreamStatus): int
    {
        if ($upstreamStatus === 400 || $upstreamStatus === 422) {
            return 400;
        }
        if ($upstreamStatus === 429) {
            return 429;
        }
        if ($upstreamStatus === 504) {
            return 504;
        }
        return 502;
    }

    /**
     * Extract a concise, sanitized error message from an upstream JSON response body for server logs.
     */
    public static function extractUpstreamError(string $rawBody): string
    {
        if (trim($rawBody) === '') {
            return '';
        }
        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded)) {
            return '';
        }
        foreach (['error', 'message', 'detail', 'title'] as $field) {
            if (isset($decoded[$field]) && is_string($decoded[$field]) && trim($decoded[$field]) !== '') {
                return self::sanitizeErrorMessage($decoded[$field]);
            }
        }
        return '';
    }

    public static function sanitizeErrorMessage(string $raw): string
    {
        $clean = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $raw);
        $clean = trim((string)$clean);
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            if (mb_strlen($clean, 'UTF-8') > self::MAX_ERROR_LEN) {
                $clean = mb_substr($clean, 0, self::MAX_ERROR_LEN - 3, 'UTF-8') . '...';
            }
        } elseif (strlen($clean) > self::MAX_ERROR_LEN) {
            $clean = substr($clean, 0, self::MAX_ERROR_LEN - 3) . '...';
        }
        return $clean;
    }
}
