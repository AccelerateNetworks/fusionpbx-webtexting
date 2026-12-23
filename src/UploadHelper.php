<?php
declare(strict_types=1);

/**
 * Shared filename and MIME Content-Type sanitization for MMS upload endpoints
 * (upload.php and upload-hook.php).
 */
class UploadHelper
{
    public const MAX_FILENAME_LENGTH = 200;
    public const MAX_CONTENT_TYPE_LENGTH = 128;

    /**
     * Sanitize an untrusted upload filename into a single safe S3 path segment.
     * Prevents path traversal (including Windows backslashes), strips leading/trailing
     * dots/underscores, replaces disallowed characters, and caps length at 200 bytes.
     */
    public static function sanitizeFilename(string $raw, string $fallback = 'file.bin'): string
    {
        $normalized = str_replace('\\', '/', trim($raw));
        $base = basename($normalized);
        $clean = preg_replace('/[^A-Za-z0-9._-]+/', '_', $base);
        $clean = trim((string)$clean, '._');
        if ($clean === '' || $clean === '.' || $clean === '..') {
            return $fallback;
        }
        return substr($clean, 0, self::MAX_FILENAME_LENGTH);
    }

    /**
     * Validate and normalize an optional MIME Content-Type string (e.g. "text/vcard; charset=utf-8")
     * for S3 PutObject presigning. Returns null if absent or malformed so callers can omit it safely.
     *
     * @param mixed $raw
     */
    public static function normalizeContentType($raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        // Check raw input BEFORE trim(), because PHP's trim() strips \0, \r, and \n by default
        if (strpos($raw, "\0") !== false || preg_match('/[\r\n]/', $raw)) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '' || strlen($trimmed) > self::MAX_CONTENT_TYPE_LENGTH) {
            return null;
        }
        // RFC 6838 type/subtype with optional ; param=value segments (no quotes/control chars)
        if (!preg_match('/^[A-Za-z0-9!#$&^_.+-]+\/[A-Za-z0-9!#$&^_.+-]+(\s*;\s*[A-Za-z0-9_-]+=[A-Za-z0-9._+-]+)*$/', $trimmed)) {
            return null;
        }
        return strtolower($trimmed);
    }
}
