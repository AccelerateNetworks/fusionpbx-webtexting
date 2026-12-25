<?php
require_once __DIR__ . "/vendor/autoload.php";
require_once __DIR__ . "/src/Canonical.php";
require_once __DIR__ . "/src/KeywordAutoResponder.php";
require_once __DIR__ . "/src/MissedCallResponderHelper.php";
require_once "root.php";
require_once "resources/require.php";
require_once "resources/check_auth.php";

header("Content-Type: application/json");

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$payload = [];
if ($method === 'POST') {
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (!MissedCallResponderHelper::isJsonContentType($contentType)) {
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

// Look up all texting numbers assigned to this extension in this domain (#35)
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
    $rule = null;
    $templateMissing = false;
    $lastActivity = null;
    if ($localNumber !== '') {
        $row = $database->select(
            "SELECT r.auto_response_uuid, r.local_number, r.destination_uuid, r.template_uuid, r.template_name,
                    r.custom_message, r.enabled, r.cooldown_minutes,
                    t.email_template_uuid AS linked_template_uuid,
                    t.template_enabled AS linked_template_enabled,
                    t.template_type AS linked_template_type
             FROM webtexting_auto_responses r
             LEFT JOIN webtexting_message_templates t
               ON t.email_template_uuid = r.template_uuid
              AND t.domain_uuid = r.domain_uuid
             WHERE r.domain_uuid = :domain_uuid
               AND r.extension_uuid = :extension_uuid
               AND r.local_number = :local_number
             LIMIT 1",
            [
                'domain_uuid' => $domainUUID,
                'extension_uuid' => $extensionUUID,
                'local_number' => $localNumber,
            ],
            'row'
        );
        if (is_array($row) && !empty($row['auto_response_uuid'])) {
            $linkedEnabledRaw = $row['linked_template_enabled'] ?? null;
            $linkedDisabled = is_string($linkedEnabledRaw) && in_array(strtolower(trim($linkedEnabledRaw)), ['false', '0', 'no', 'f', 'off'], true);
            $linkedIsKeyword = KeywordAutoResponder::isKeywordAutoResponseTemplate(['template_type' => $row['linked_template_type'] ?? '']);
            if (!empty($row['template_uuid']) && (empty($row['linked_template_uuid']) || $linkedDisabled || $linkedIsKeyword)) {
                $templateMissing = true;
            }
            unset($row['linked_template_uuid'], $row['linked_template_enabled'], $row['linked_template_type']);
            $row['enabled'] = ($row['enabled'] === true || $row['enabled'] === 't' || $row['enabled'] === 'true' || $row['enabled'] === 1 || $row['enabled'] === '1');
            $row['cooldown_minutes'] = (int)($row['cooldown_minutes'] ?? MissedCallResponderHelper::DEFAULT_COOLDOWN_MINUTES);
            $row['template_missing'] = $templateMissing;
            $rule = $row;
        }

        $createdAtIso = MissedCallResponderHelper::utcIsoColumnExpr('created_at');
        $actRow = $database->select(
            "SELECT status, caller_number, error_message, {$createdAtIso} AS created_at
             FROM webtexting_missed_call_log
             WHERE domain_uuid = :domain_uuid
               AND local_number = :local_number
             ORDER BY created_at DESC
             LIMIT 1",
            [
                'domain_uuid' => $domainUUID,
                'local_number' => $localNumber,
            ],
            'row'
        );
        if (is_array($actRow) && !empty($actRow['status'])) {
            $lastActivity = [
                'status' => (string)$actRow['status'],
                'caller_number' => (string)($actRow['caller_number'] ?? ''),
                'error_message' => isset($actRow['error_message']) && is_string($actRow['error_message']) ? $actRow['error_message'] : null,
                'created_at' => (string)($actRow['created_at'] ?? ''),
            ];
        }
    }
    echo json_encode([
        "ok" => true,
        "local_number" => $localNumber,
        "local_numbers" => $localNumbers,
        "rule" => $rule,
        "template_missing" => $templateMissing,
        "last_activity" => $lastActivity,
    ], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$validated = MissedCallResponderHelper::validateRulePayload($payload, $localNumber);
if (!$validated['ok']) {
    http_response_code(400);
    echo json_encode(["error" => $validated['error']], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$templateName = null;
if ($validated['template_uuid'] !== null) {
    $tplRow = $database->select(
        "SELECT email_template_uuid, template_name, template_body, template_type, template_enabled
         FROM webtexting_message_templates
         WHERE domain_uuid = :domain_uuid
           AND email_template_uuid = :template_uuid
         LIMIT 1",
        [
            'domain_uuid' => $domainUUID,
            'template_uuid' => $validated['template_uuid'],
        ],
        'row'
    );
    if (!is_array($tplRow) || empty($tplRow['email_template_uuid'])) {
        http_response_code(404);
        echo json_encode(["error" => "Selected template was not found in this domain."], JSON_INVALID_UTF8_SUBSTITUTE);
        die();
    }
    if (KeywordAutoResponder::isKeywordAutoResponseTemplate($tplRow)) {
        http_response_code(400);
        echo json_encode(["error" => "Keyword Auto-Response templates cannot be used as missed-call replies."], JSON_INVALID_UTF8_SUBSTITUTE);
        die();
    }
    $tplEnabledRaw = $tplRow['template_enabled'] ?? 'true';
    if (is_string($tplEnabledRaw) && in_array(strtolower(trim($tplEnabledRaw)), ['false', '0', 'no', 'f', 'off'], true)) {
        http_response_code(400);
        echo json_encode(["error" => "Selected template is currently disabled."], JSON_INVALID_UTF8_SUBSTITUTE);
        die();
    }
    $templateName = is_string($tplRow['template_name'] ?? null) ? $tplRow['template_name'] : null;
}

// Best-effort lookup of v_destinations.destination_uuid for the number (per #35 schema note)
$vDestUuid = null;
$vDestRow = $database->select(
    "SELECT destination_uuid
     FROM v_destinations
     WHERE domain_uuid = :domain_uuid
       AND regexp_replace(COALESCE(destination_prefix, '') || COALESCE(destination_number, ''), '[^0-9]', '', 'g') IN (
           :local_number,
           :local_10
       )
     ORDER BY destination_uuid ASC
     LIMIT 1",
    [
        'domain_uuid' => $domainUUID,
        'local_number' => $validated['local_number'],
        'local_10' => (strlen($validated['local_number']) === 11 && $validated['local_number'][0] === '1')
            ? substr($validated['local_number'], 1)
            : $validated['local_number'],
    ],
    'row'
);
if (is_array($vDestRow) && !empty($vDestRow['destination_uuid'])) {
    $vDestUuid = (string)$vDestRow['destination_uuid'];
}

$upsertSql = "INSERT INTO webtexting_auto_responses
              (auto_response_uuid, domain_uuid, extension_uuid, local_number, destination_uuid,
               template_uuid, template_name, custom_message, enabled, cooldown_minutes, updated_by, created_at, updated_at)
              VALUES
              (:auto_response_uuid, :domain_uuid, :extension_uuid, :local_number, :destination_uuid,
               :template_uuid, :template_name, :custom_message, :enabled::boolean, :cooldown_minutes, :updated_by, NOW(), NOW())
              ON CONFLICT (domain_uuid, extension_uuid, local_number)
              DO UPDATE SET
                  destination_uuid = EXCLUDED.destination_uuid,
                  template_uuid = EXCLUDED.template_uuid,
                  template_name = EXCLUDED.template_name,
                  custom_message = EXCLUDED.custom_message,
                  enabled = EXCLUDED.enabled,
                  cooldown_minutes = EXCLUDED.cooldown_minutes,
                  updated_by = EXCLUDED.updated_by,
                  updated_at = NOW()
              RETURNING auto_response_uuid, local_number, destination_uuid, template_uuid, template_name,
                        custom_message, enabled, cooldown_minutes";

$saved = $database->select($upsertSql, [
    'auto_response_uuid' => uuid(),
    'domain_uuid' => $domainUUID,
    'extension_uuid' => $extensionUUID,
    'local_number' => $validated['local_number'],
    'destination_uuid' => $vDestUuid,
    'template_uuid' => $validated['template_uuid'],
    'template_name' => $templateName,
    'custom_message' => $validated['custom_message'],
    'enabled' => $validated['enabled'] ? 'true' : 'false',
    'cooldown_minutes' => $validated['cooldown_minutes'],
    'updated_by' => $userUUID,
], 'row');

if (!is_array($saved) || empty($saved['auto_response_uuid'])) {
    error_log("webtexting missed-call-auto-response.php upsert error: " . ($database->message['message'] ?? 'unknown'));
    http_response_code(500);
    echo json_encode(["error" => "Failed to save missed-call auto-response settings."], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$saved['enabled'] = ($saved['enabled'] === true || $saved['enabled'] === 't' || $saved['enabled'] === 'true' || $saved['enabled'] === 1 || $saved['enabled'] === '1');
$saved['cooldown_minutes'] = (int)($saved['cooldown_minutes'] ?? MissedCallResponderHelper::DEFAULT_COOLDOWN_MINUTES);
$saved['template_missing'] = false;

echo json_encode([
    "ok" => true,
    "rule" => $saved,
], JSON_INVALID_UTF8_SUBSTITUTE);
