<?php
declare(strict_types=1);

final class Canonical
{
    /**
     * Canonicalizes a valid US/NANP phone number to Accelerate Networks' wire format:
     * 11 digits with no leading '+' (`1NXXNXXXXXX`).
     *
     * Matches:
     * - sms.callpipe.com (NumberSearch.Messaging) outbound/inbound wire format
     * - sfo / sfo2 production webtexting_destinations, webtexting_messages, webtexting_threads
     * - an-mobile-android & an-mobile-ios LinphoneUtils.getChatPeerAddress
     *
     * Strictly refuses to rewrite or truncate malformed numbers:
     * - 10 digits with no leading '+' AND valid NANP NPA/NXX ([2-9]XX[2-9]XXXXXX) -> '1' + 10 digits
     * - 11 digits starting with '1' AND valid NANP NPA/NXX (1[2-9]XX[2-9]XXXXXX) -> 11 digits
     * - Everything else (extensions, 3-6 digit short codes, 11+ digit typos, international
     *   numbers, feature codes like *97, SIP usernames, group UUIDs, null) is returned unchanged
     *   (aside from trimming whitespace / URL-encoded spaces on candidate inputs? No: non-NANP
     *   inputs are returned verbatim so callers never suffer unexpected mutations).
     */
    public static function wire(mixed $input): ?string
    {
        if ($input === null) {
            return null;
        }
        if (is_int($input) || is_float($input)) {
            $input = (string)$input;
        }
        if (!is_string($input)) {
            return null;
        }

        $trimmed = trim(str_replace(["\u{00A0}", '%20'], ' ', $input));
        if ($trimmed === '' || preg_match('/^[0-9 .\-()+]+$/', $trimmed) !== 1) {
            return $input;
        }

        // Only a single leading '+' is valid (reject stray '+' in the middle).
        if (str_contains(substr($trimmed, 1), '+')) {
            return $input;
        }

        $hasPlus = str_starts_with($trimmed, '+');
        $digits = preg_replace('/\D/', '', $trimmed);
        if ($digits === null || $digits === '') {
            return $input;
        }

        if (!$hasPlus && strlen($digits) === 10 && preg_match('/^[2-9]\d{2}[2-9]\d{6}$/', $digits) === 1) {
            return '1' . $digits;
        }

        if (strlen($digits) === 11 && preg_match('/^1[2-9]\d{2}[2-9]\d{6}$/', $digits) === 1) {
            return $digits;
        }

        return $input;
    }

    /**
     * Null-safe array helper for inbound MMS AdditionalRecipients.
     *
     * @param mixed $recipients
     * @return array<int, ?string>
     */
    public static function wireList(mixed $recipients): array
    {
        if (!is_array($recipients)) {
            return [];
        }
        return array_map([self::class, 'wire'], $recipients);
    }
}
