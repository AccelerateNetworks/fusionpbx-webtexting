<?php
require_once __DIR__ . "/vendor/autoload.php";
require_once __DIR__ . "/src/Canonical.php";
require_once __DIR__ . "/src/VoicemailAutoProvisioner.php";
require_once __DIR__ . "/src/UnansweredAlertHelper.php";
require_once "root.php";
require_once "resources/require.php";
require_once "resources/check_auth.php";

header("Content-Type: application/json");

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$payload = [];
if ($method === 'POST') {
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (!UnansweredAlertHelper::isJsonContentType($contentType)) {
        http_response_code(415);
        echo json_encode(["error" => "Content-Type must be application/json."], JSON_INVALID_UTF8_SUBSTITUTE);
        die();
    }
    $decoded = json_decode(file_get_contents('php://input'), true);
    if (!is_array($decoded)) {
        http_response_code(400);
        echo json_encode(["error" => "Invalid JSON body."], JSON_INVALID_UTF8_SUBSTITUTE);
        die();
    }
    $payload = $decoded;
    $extensionUUID = isset($payload['extension_uuid']) && is_string($payload['extension_uuid']) ? trim($payload['extension_uuid']) : '';
    $requestedNumber = isset($payload['local_number']) && is_string($payload['local_number']) ? Canonical::wire($payload['local_number']) : '';
} elseif ($method === 'GET') {
    $extensionUUID = isset($_GET['extension_uuid']) && is_string($_GET['extension_uuid']) ? trim($_GET['extension_uuid']) : '';
    $requestedNumber = isset($_GET['local_number']) && is_string($_GET['local_number']) ? Canonical::wire($_GET['local_number']) : '';
} else {
    http_response_code(405);
    echo json_encode(["error" => "Method not allowed."], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$userUUID = isset($_SESSION['user_uuid']) && is_string($_SESSION['user_uuid']) ? $_SESSION['user_uuid'] : null;
$domainUUID = isset($domain_uuid) && is_string($domain_uuid) ? trim($domain_uuid) : '';
$extension = null;
if ($extensionUUID !== '' && $domainUUID !== '') {
    foreach ($_SESSION['user']['extension'] ?? [] as $ext) {
        if (($ext['extension_uuid'] ?? '') === $extensionUUID) {
            $extension = $ext;
            break;
        }
    }
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

if (!$extension || $domainUUID === '') {
    http_response_code(403);
    echo json_encode(["error" => "Invalid or unauthorized extension."], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$database = new database;

$destRows = $database->select(
    "SELECT phone_number
     FROM webtexting_destinations
     WHERE domain_uuid = :domain_uuid
       AND extension_uuid = :extension_uuid
     ORDER BY phone_number ASC",
    [
        'domain_uuid' => $domainUUID,
        'extension_uuid' => $extensionUUID,
    ],
    'all'
);
$localNumbers = [];
if (is_array($destRows)) {
    foreach ($destRows as $dRow) {
        $canon = isset($dRow['phone_number']) ? Canonical::wire((string)$dRow['phone_number']) : '';
        if (is_string($canon) && $canon !== '' && !in_array($canon, $localNumbers, true)) {
            $localNumbers[] = $canon;
        }
    }
}

$localNumber = '';
if (!empty($localNumbers)) {
    if (is_string($requestedNumber) && $requestedNumber !== '') {
        if (!in_array($requestedNumber, $localNumbers, true)) {
            http_response_code(403);
            echo json_encode(["error" => "Selected texting number is not assigned to this extension."], JSON_INVALID_UTF8_SUBSTITUTE);
            die();
        }
        $localNumber = $requestedNumber;
    } else {
        $localNumber = $localNumbers[0];
    }
}

if ($method === 'GET') {
    $setting = null;
    $lastActivity = null;
    $suggestedEmail = '';

    // Pre-suggest voicemail email on file for this extension if present
    $vmEmailRow = $database->select(
        "SELECT v.voicemail_mail_to
         FROM v_extensions e
         INNER JOIN v_voicemails v
           ON v.domain_uuid = e.domain_uuid
          AND (v.voicemail_id = e.extension OR (e.number_alias IS NOT NULL AND e.number_alias <> '' AND v.voicemail_id = e.number_alias))
         WHERE e.domain_uuid = :domain_uuid
           AND e.extension_uuid = :extension_uuid
           AND COALESCE(trim(v.voicemail_mail_to), '') <> ''
         LIMIT 1",
        [
            'domain_uuid' => $domainUUID,
            'extension_uuid' => $extensionUUID,
        ],
        'row'
    );
    if (is_array($vmEmailRow) && !empty($vmEmailRow['voicemail_mail_to'])) {
        $parsed = VoicemailAutoProvisioner::parseValidEmails($vmEmailRow['voicemail_mail_to']);
        if (!empty($parsed)) {
            $suggestedEmail = $parsed[0];
        }
    }

    if ($localNumber !== '') {
        $row = $database->select(
            "SELECT alert_setting_uuid, local_number, email_address, delay_minutes, cooldown_minutes, enabled
             FROM webtexting_unanswered_alert_settings
             WHERE domain_uuid = :domain_uuid
               AND extension_uuid = :extension_uuid
               AND local_number = :local_number
             LIMIT 1",
            [
                'domain_uuid' => $domainUUID,
                'extension_uuid' => $extensionUUID,
                'local_number' => $localNumber,
            ],
            'row'
        );
        if (is_array($row) && !empty($row['alert_setting_uuid'])) {
            $row['enabled'] = ($row['enabled'] === true || $row['enabled'] === 't' || $row['enabled'] === 'true' || $row['enabled'] === 1 || $row['enabled'] === '1');
            $row['delay_minutes'] = (int)($row['delay_minutes'] ?? UnansweredAlertHelper::DEFAULT_DELAY_MINUTES);
            $row['cooldown_minutes'] = (int)($row['cooldown_minutes'] ?? UnansweredAlertHelper::DEFAULT_COOLDOWN_MINUTES);
            $setting = $row;
        }

        $createdAtIso = UnansweredAlertHelper::utcIsoColumnExpr('created_at');
        $actRow = $database->select(
            "SELECT status, remote_number, recipient_email, error_message, {$createdAtIso} AS created_at
             FROM webtexting_unanswered_alert_log
             WHERE domain_uuid = :domain_uuid
               AND extension_uuid = :extension_uuid
               AND local_number = :local_number
             ORDER BY created_at DESC
             LIMIT 1",
            [
                'domain_uuid' => $domainUUID,
                'extension_uuid' => $extensionUUID,
                'local_number' => $localNumber,
            ],
            'row'
        );
        if (is_array($actRow) && !empty($actRow['status'])) {
            $lastActivity = [
                'status' => (string)$actRow['status'],
                'remote_number' => (string)($actRow['remote_number'] ?? ''),
                'recipient_email' => (string)($actRow['recipient_email'] ?? ''),
                'error_message' => isset($actRow['error_message']) && is_string($actRow['error_message']) ? $actRow['error_message'] : null,
                'created_at' => (string)($actRow['created_at'] ?? ''),
            ];
        }
    }

    $workerLastRunAt = null;
    try {
        $hb = $database->select(
            "SELECT value FROM webtexting_settings WHERE setting = :setting LIMIT 1",
            ['setting' => UnansweredAlertHelper::WORKER_HEARTBEAT_SETTING],
            'column'
        );
        if (is_string($hb) && trim($hb) !== '') {
            $workerLastRunAt = trim($hb);
        }
    } catch (Throwable $ignored) {
        // Optional heartbeat lookup
    }

    echo json_encode([
        "ok" => true,
        "local_number" => $localNumber,
        "local_numbers" => $localNumbers,
        "suggested_email" => $suggestedEmail,
        "setting" => $setting,
        "last_activity" => $lastActivity,
        "worker_last_run_at" => $workerLastRunAt,
    ], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$validated = UnansweredAlertHelper::validateSettingsPayload($payload, $localNumber);
if (!$validated['ok']) {
    http_response_code(400);
    echo json_encode(["error" => $validated['error']], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$upsertSql = "INSERT INTO webtexting_unanswered_alert_settings
              (alert_setting_uuid, domain_uuid, extension_uuid, local_number, email_address,
               delay_minutes, cooldown_minutes, enabled, enabled_at, updated_by, created_at, updated_at)
              VALUES
              (:alert_setting_uuid, :domain_uuid, :extension_uuid, :local_number, :email_address,
               :delay_minutes, :cooldown_minutes, :enabled::boolean,
               CASE WHEN :enabled::boolean THEN NOW() ELSE NULL END,
               :updated_by, NOW(), NOW())
              ON CONFLICT (domain_uuid, extension_uuid, local_number)
              DO UPDATE SET
                  email_address = EXCLUDED.email_address,
                  delay_minutes = EXCLUDED.delay_minutes,
                  cooldown_minutes = EXCLUDED.cooldown_minutes,
                  enabled = EXCLUDED.enabled,
                  enabled_at = CASE
                      WHEN webtexting_unanswered_alert_settings.enabled = false AND EXCLUDED.enabled = true THEN NOW()
                      WHEN EXCLUDED.enabled = false THEN NULL
                      ELSE COALESCE(webtexting_unanswered_alert_settings.enabled_at, NOW())
                  END,
                  updated_by = EXCLUDED.updated_by,
                  updated_at = NOW()
              RETURNING alert_setting_uuid, local_number, email_address, delay_minutes, cooldown_minutes, enabled";

$saved = $database->select($upsertSql, [
    'alert_setting_uuid' => uuid(),
    'domain_uuid' => $domainUUID,
    'extension_uuid' => $extensionUUID,
    'local_number' => $validated['local_number'],
    'email_address' => $validated['email_address'],
    'delay_minutes' => $validated['delay_minutes'],
    'cooldown_minutes' => $validated['cooldown_minutes'],
    'enabled' => $validated['enabled'] ? 'true' : 'false',
    'updated_by' => $userUUID,
], 'row');

if (!is_array($saved) || empty($saved['alert_setting_uuid'])) {
    error_log("webtexting unanswered-alerts.php upsert error: " . ($database->message['message'] ?? 'unknown'));
    http_response_code(500);
    echo json_encode(["error" => "Failed to save unanswered message alert settings."], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$saved['enabled'] = ($saved['enabled'] === true || $saved['enabled'] === 't' || $saved['enabled'] === 'true' || $saved['enabled'] === 1 || $saved['enabled'] === '1');
$saved['delay_minutes'] = (int)($saved['delay_minutes'] ?? UnansweredAlertHelper::DEFAULT_DELAY_MINUTES);
$saved['cooldown_minutes'] = (int)($saved['cooldown_minutes'] ?? UnansweredAlertHelper::DEFAULT_COOLDOWN_MINUTES);

echo json_encode([
    "ok" => true,
    "setting" => $saved,
], JSON_INVALID_UTF8_SUBSTITUTE);
