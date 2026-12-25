<?php
declare(strict_types=1);

require_once __DIR__ . '/Canonical.php';
require_once __DIR__ . '/LocalNumber.php';

/**
 * Opt-in automatic Web Texting provisioning when an inbound SMS/MMS arrives for a DID that is not
 * yet in `webtexting_destinations`, if a single unambiguous enabled extension has that DID set as
 * its `outbound_caller_id_number`, the DID belongs to an enabled `v_destinations` row in the SAME
 * `domain_uuid` (preventing cross-tenant number capture), and the extension has a valid voicemail
 * email (`v_voicemails.voicemail_mail_to`) on file (#53).
 *
 * Gated behind FusionPBX setting `webtexting` / `voicemail_auto_register` = `true` (off by default)
 * so deliberate removals from `webtexting_destinations` are never silently undone unless an admin
 * explicitly enables auto-registration.
 */
final class VoicemailAutoProvisioner
{
    public const MAX_PREVIEW_LEN = 300;
    public const SETTING_CATEGORY = 'webtexting';
    public const SETTING_SUBCATEGORY = 'voicemail_auto_register';

    /**
     * FusionPBX `email::send()` returns `true` (direct SMTP) or `'Added to queue'` (email_queue)
     * on success, and returns `false` or an error string (e.g. SQL error message) on failure.
     */
    public static function isEmailSendSuccess($result): bool
    {
        return $result === true || $result === 'Added to queue';
    }

    /**
     * Extract and validate safe recipient emails from FusionPBX `voicemail_mail_to`.
     * Rejects control characters / header injection attempts.
     *
     * @return string[]
     */
    public static function parseValidEmails($raw): array
    {
        if (!is_string($raw) || trim($raw) === '' || preg_match('/[\r\n\0]/', $raw) === 1) {
            return [];
        }
        $parts = preg_split('/[,;]+/', $raw) ?: [];
        $valid = [];
        $seen = [];
        foreach ($parts as $part) {
            $email = trim($part);
            if ($email === '' || strlen($email) > 254) {
                continue;
            }
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }
            $lower = strtolower($email);
            if (!isset($seen[$lower])) {
                $seen[$lower] = true;
                $valid[] = $email;
            }
        }
        return $valid;
    }

    public static function isValidNanp11(string $number): bool
    {
        return preg_match('/\A1[2-9]\d{2}[2-9]\d{6}\z/', $number) === 1;
    }

    public static function formatDisplayPhone(string $number): string
    {
        $digits = preg_replace('/\D/', '', $number) ?? '';
        if (strlen($digits) === 11 && $digits[0] === '1') {
            return sprintf('(%s) %s-%s', substr($digits, 1, 3), substr($digits, 4, 3), substr($digits, 7, 4));
        }
        if (strlen($digits) === 10) {
            return sprintf('(%s) %s-%s', substr($digits, 0, 3), substr($digits, 3, 6 - 3), substr($digits, 6, 4));
        }
        return $number;
    }

    /**
     * Check whether opt-in voicemail auto-registration is enabled globally or for `$domainUuid`
     * (domain setting overrides default setting; defaults to FALSE).
     */
    public static function isFeatureEnabledForDomain(object $db, string $domainUuid): bool
    {
        $domVal = $db->select(
            "SELECT domain_setting_value
             FROM v_domain_settings
             WHERE domain_uuid = :domain_uuid
               AND domain_setting_category = :cat
               AND domain_setting_subcategory = :sub
               AND domain_setting_enabled = 'true'
             LIMIT 1",
            [
                'domain_uuid' => $domainUuid,
                'cat' => self::SETTING_CATEGORY,
                'sub' => self::SETTING_SUBCATEGORY,
            ],
            'column'
        );
        if (is_string($domVal) && trim($domVal) !== '') {
            return in_array(strtolower(trim($domVal)), ['true', '1', 't', 'yes', 'on'], true);
        }
        if (is_bool($domVal)) {
            return $domVal;
        }

        $defVal = $db->select(
            "SELECT default_setting_value
             FROM v_default_settings
             WHERE default_setting_category = :cat
               AND default_setting_subcategory = :sub
               AND default_setting_enabled = 'true'
             LIMIT 1",
            [
                'cat' => self::SETTING_CATEGORY,
                'sub' => self::SETTING_SUBCATEGORY,
            ],
            'column'
        );
        if (is_string($defVal) && trim($defVal) !== '') {
            return in_array(strtolower(trim($defVal)), ['true', '1', 't', 'yes', 'on'], true);
        }
        if (is_bool($defVal)) {
            return $defVal;
        }
        return false;
    }

    /**
     * Lookup enabled extensions whose `outbound_caller_id_number` matches the inbound DID AND
     * where that DID is also configured as an enabled inbound `v_destinations` row in the SAME
     * `domain_uuid` (preventing cross-tenant number capture), with an enabled voicemail box and
     * non-empty `voicemail_mail_to`. Uses `= 'true'` for boolean/text schema compatibility and
     * `LIMIT 2` so callers require an unambiguous single match (`count === 1`).
     */
    public static function findVoicemailCandidateSql(): string
    {
        return "SELECT DISTINCT e.extension_uuid, e.domain_uuid, e.extension, d.domain_name, v.voicemail_mail_to
                FROM v_extensions e
                INNER JOIN v_domains d
                  ON d.domain_uuid = e.domain_uuid
                INNER JOIN v_destinations vd
                  ON vd.domain_uuid = e.domain_uuid
                 AND vd.destination_enabled = 'true'
                 AND regexp_replace(COALESCE(vd.destination_prefix, '') || COALESCE(vd.destination_number, ''), '[^0-9]', '', 'g') IN (:did_11, :did_10)
                INNER JOIN v_voicemails v
                  ON v.domain_uuid = e.domain_uuid
                 AND (
                     v.voicemail_id = e.extension
                     OR (e.number_alias IS NOT NULL AND e.number_alias <> '' AND v.voicemail_id = e.number_alias)
                 )
                WHERE e.enabled = 'true'
                  AND v.voicemail_enabled = 'true'
                  AND COALESCE(trim(v.voicemail_mail_to), '') <> ''
                  AND regexp_replace(COALESCE(e.outbound_caller_id_number, ''), '[^0-9]', '', 'g') IN (:did_11, :did_10)
                LIMIT 2";
    }

    /**
     * Insert into `webtexting_destinations` only if no row exists yet for `:phone_number`.
     */
    public static function insertDestinationIfAbsentSql(): string
    {
        return "INSERT INTO webtexting_destinations (phone_number, extension_uuid, domain_uuid)
                SELECT :phone_number, :extension_uuid, :domain_uuid
                WHERE NOT EXISTS (
                    SELECT 1 FROM webtexting_destinations
                    WHERE phone_number = :phone_number
                       OR regexp_replace(phone_number, '[^0-9]', '', 'g') = :phone_number
                )
                RETURNING phone_number, extension_uuid, domain_uuid";
    }

    public static function makeLocalNumber(
        string $extensionUUID,
        string $extension,
        string $domainUUID,
        string $domainName
    ): LocalNumber {
        $ln = new LocalNumber();
        $ln->extensionUUID = $extensionUUID;
        $ln->extension = $extension;
        $ln->domainUUID = $domainUUID;
        $ln->domainName = $domainName;
        return $ln;
    }

    /**
     * Build escaped HTML welcome/preview email (plain ASCII subject for ISO-8859-1 compatibility).
     *
     * @return array{subject: string, html: string}
     */
    public static function buildWelcomeEmail(
        string $domainName,
        string $localNumber,
        string $fromNumber,
        string $rawPreview
    ): array {
        $fromDisp = self::formatDisplayPhone($fromNumber);
        $toDisp = self::formatDisplayPhone($localNumber);
        $cleanPreview = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $rawPreview) ?? '');
        if ($cleanPreview === '') {
            $cleanPreview = '(Media message)';
        }
        $len = function_exists('mb_strlen') ? mb_strlen($cleanPreview, 'UTF-8') : strlen($cleanPreview);
        if ($len > self::MAX_PREVIEW_LEN) {
            $cleanPreview = (function_exists('mb_substr')
                ? mb_substr($cleanPreview, 0, self::MAX_PREVIEW_LEN, 'UTF-8')
                : substr($cleanPreview, 0, self::MAX_PREVIEW_LEN)) . '...';
        }

        $safeDomain = preg_replace('/[^A-Za-z0-9.-]/', '', trim($domainName)) ?? '';
        $url = $safeDomain !== ''
            ? 'https://' . $safeDomain . '/app/webtexting/threadlist.php'
            : '';

        $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $subject = "New text message from {$fromDisp} - Web Texting enabled for {$toDisp}";
        $linkHtml = $url !== ''
            ? '<p>If you have a portal login, you can view and reply in <a href="' . $h($url) . '">Web Texting</a> (or ask your phone administrator for portal access).</p>'
            : '';

        $html = '<p>You received a new text message on <strong>' . $h($toDisp) . '</strong> from <strong>' . $h($fromDisp) . '</strong>:</p>'
            . '<blockquote style="border-left:3px solid #ccc;margin:12px 0;padding:8px 12px;color:#333;">'
            . nl2br($h($cleanPreview))
            . '</blockquote>'
            . '<p>Web Texting has been automatically enabled for your extension because your voicemail email is on file.</p>'
            . $linkHtml
            . '<p style="color:#666;font-size:12px;">Do not reply directly to this notification email. To reply by email in the future, enable Email Forwarding in Web Texting &rarr; Menu &rarr; Email Forwarding.</p>';

        return [
            'subject' => $subject,
            'html' => $html,
        ];
    }

    /**
     * Send the welcome email (called AFTER `Messages::_incoming` persists the message so a slow
     * mail server never delays or aborts inbound message persistence).
     *
     * @param array{domain_uuid: string, recipients: string, subject: string, html: string} $emailPayload
     * @param callable|null $sendEmailFn
     */
    public static function dispatchWelcomeEmail(array $emailPayload, ?callable $sendEmailFn = null): bool
    {
        try {
            if ($sendEmailFn !== null) {
                return self::isEmailSendSuccess($sendEmailFn(
                    $emailPayload['domain_uuid'],
                    $emailPayload['recipients'],
                    $emailPayload['subject'],
                    $emailPayload['html']
                ));
            }
            if (!class_exists('email')) {
                return false;
            }
            $mail = new email(['domain_uuid' => $emailPayload['domain_uuid']]);
            $mail->recipients = $emailPayload['recipients'];
            $mail->subject = $emailPayload['subject'];
            $mail->body = $emailPayload['html'];
            $res = $mail->send();
            $ok = self::isEmailSendSuccess($res);
            if (!$ok) {
                error_log('VoicemailAutoProvisioner: welcome email send failed: ' . (is_scalar($res) ? (string)$res : 'unknown'));
            }
            return $ok;
        } catch (\Throwable $e) {
            error_log('VoicemailAutoProvisioner::dispatchWelcomeEmail error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Attempt to auto-register an unmapped inbound DID in `webtexting_destinations` if opt-in
     * setting `webtexting / voicemail_auto_register` is enabled and a single unambiguous extension
     * owns the DID (verified against `v_destinations` in the same `domain_uuid`) with a valid
     * voicemail email. Returns `['destination' => LocalNumber, 'welcomeEmail' => ?array]` or `null`.
     *
     * Never throws.
     *
     * @param bool|null $featureEnabledOverride Optional override for unit tests
     * @return array{destination: LocalNumber, welcomeEmail: ?array{domain_uuid: string, recipients: string, subject: string, html: string}}|null
     */
    public static function tryAutoRegister(
        string $rawTo,
        string $rawFrom,
        string $previewBody,
        ?object $db = null,
        ?bool $featureEnabledOverride = null
    ): ?array {
        try {
            $to = Canonical::wire($rawTo);
            if (!is_string($to) || !self::isValidNanp11($to)) {
                return null;
            }
            $from = Canonical::wire($rawFrom);
            $fromStr = is_string($from) && $from !== '' ? $from : $rawFrom;

            if ($db === null) {
                if (!class_exists('database')) {
                    return null;
                }
                $db = new database;
            }

            $matches = $db->select(self::findVoicemailCandidateSql(), [
                'did_11' => $to,
                'did_10' => substr($to, 1),
            ], 'all');

            if (!is_array($matches) || count($matches) !== 1) {
                if (is_array($matches) && count($matches) > 1) {
                    error_log("VoicemailAutoProvisioner: skipping ambiguous DID {$to} (matched >1 extensions)");
                }
                return null;
            }

            $match = $matches[0];
            $extUuid = is_string($match['extension_uuid'] ?? null) ? trim($match['extension_uuid']) : '';
            $domUuid = is_string($match['domain_uuid'] ?? null) ? trim($match['domain_uuid']) : '';
            $extNum = is_string($match['extension'] ?? null) ? trim($match['extension']) : '';
            $domName = is_string($match['domain_name'] ?? null) ? trim($match['domain_name']) : '';
            $emails = self::parseValidEmails($match['voicemail_mail_to'] ?? '');

            if ($extUuid === '' || $domUuid === '' || $extNum === '' || $domName === '' || empty($emails)) {
                return null;
            }

            $isEnabled = $featureEnabledOverride !== null
                ? $featureEnabledOverride
                : self::isFeatureEnabledForDomain($db, $domUuid);
            if (!$isEnabled) {
                return null;
            }

            $inserted = $db->select(self::insertDestinationIfAbsentSql(), [
                'phone_number' => $to,
                'extension_uuid' => $extUuid,
                'domain_uuid' => $domUuid,
            ], 'row');

            if (!is_array($inserted) || empty($inserted['phone_number'])) {
                $existing = LocalNumber::Get($to);
                return $existing !== null ? ['destination' => $existing, 'welcomeEmail' => null] : null;
            }

            $emailContent = self::buildWelcomeEmail($domName, $to, $fromStr, $previewBody);
            $destination = self::makeLocalNumber($extUuid, $extNum, $domUuid, $domName);

            return [
                'destination' => $destination,
                'welcomeEmail' => [
                    'domain_uuid' => $domUuid,
                    'recipients' => implode(',', $emails),
                    'subject' => $emailContent['subject'],
                    'html' => $emailContent['html'],
                ],
            ];
        } catch (\Throwable $e) {
            error_log('VoicemailAutoProvisioner::tryAutoRegister error: ' . $e->getMessage());
            return null;
        }
    }
}
