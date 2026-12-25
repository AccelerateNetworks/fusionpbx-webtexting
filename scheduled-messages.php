<?php
require_once __DIR__ . "/vendor/autoload.php";
require_once __DIR__ . "/src/Canonical.php";
require_once __DIR__ . "/src/ScheduledMessageHelper.php";
require_once "root.php";
require_once "resources/require.php";
require_once "resources/check_auth.php";

header("Content-Type: application/json");

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$payload = [];
if ($method === 'POST') {
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (!ScheduledMessageHelper::isJsonContentType($contentType)) {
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
} elseif ($method === 'GET') {
    $extensionUUID = isset($_GET['extension_uuid']) && is_string($_GET['extension_uuid']) ? trim($_GET['extension_uuid']) : '';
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
$schedAtExpr = ScheduledMessageHelper::utcIsoColumnExpr('scheduled_at');
$createdAtExpr = ScheduledMessageHelper::utcIsoColumnExpr('created_at');

if ($method === 'GET') {
    $rawRemote = isset($_GET['remote_number']) && is_string($_GET['remote_number']) ? $_GET['remote_number'] : '';
    $remoteNumber = $rawRemote !== '' ? Canonical::wire($rawRemote) : '';

    $params = [
        'domain_uuid' => $domainUUID,
        'extension_uuid' => $extensionUUID,
    ];
    $whereRemote = '';
    if ($remoteNumber !== '') {
        $whereRemote = ' AND remote_number = :remote_number';
        $params['remote_number'] = $remoteNumber;
    }

    // Return pending rows AND recent failed rows (last 7 days) so delivery failures are visible to the user (#57 MF-4).
    $sql = "SELECT scheduled_message_uuid, local_number, remote_number, message,
                   {$schedAtExpr} AS scheduled_at, status, error_message,
                   {$createdAtExpr} AS created_at
            FROM webtexting_scheduled_messages
            WHERE domain_uuid = :domain_uuid
              AND extension_uuid = :extension_uuid
              AND (
                  status = 'pending'
                  OR (status = 'failed' AND updated_at >= (NOW() - INTERVAL '7 days'))
              ){$whereRemote}
            ORDER BY CASE WHEN status = 'failed' THEN 0 ELSE 1 END, scheduled_at ASC
            LIMIT 100";
    $rows = $database->select($sql, $params, 'all');
    if (!is_array($rows)) {
        $rows = [];
    }
    echo json_encode(["ok" => true, "scheduled_messages" => $rows], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$action = isset($payload['action']) && is_string($payload['action']) ? strtolower(trim($payload['action'])) : 'create';

if ($action === 'cancel' || $action === 'dismiss') {
    $schedUuid = isset($payload['scheduled_message_uuid']) && is_string($payload['scheduled_message_uuid'])
        ? trim($payload['scheduled_message_uuid'])
        : '';
    if (!ScheduledMessageHelper::isValidUuid($schedUuid)) {
        http_response_code(400);
        echo json_encode(["error" => "Invalid scheduled_message_uuid."], JSON_INVALID_UTF8_SUBSTITUTE);
        die();
    }

    $allowedFromStatus = $action === 'dismiss' ? "('failed')" : "('pending')";
    $sql = "UPDATE webtexting_scheduled_messages
            SET status = 'cancelled',
                updated_at = NOW()
            WHERE scheduled_message_uuid = :scheduled_message_uuid
              AND domain_uuid = :domain_uuid
              AND extension_uuid = :extension_uuid
              AND status IN {$allowedFromStatus}
            RETURNING scheduled_message_uuid";
    $cancelled = $database->select($sql, [
        'scheduled_message_uuid' => $schedUuid,
        'domain_uuid' => $domainUUID,
        'extension_uuid' => $extensionUUID,
    ], 'row');

    if (!$cancelled || empty($cancelled['scheduled_message_uuid'])) {
        http_response_code(409);
        $msg = $action === 'dismiss'
            ? "Failed message notice was already dismissed."
            : "Scheduled message could not be cancelled (it may have already been sent or cancelled).";
        echo json_encode(["error" => $msg], JSON_INVALID_UTF8_SUBSTITUTE);
        die();
    }

    echo json_encode([
        "ok" => true,
        "cancelled" => true,
        "scheduled_message_uuid" => $cancelled['scheduled_message_uuid'],
    ], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

if ($action !== 'create') {
    http_response_code(400);
    echo json_encode(["error" => "Unsupported action."], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

// Enforce a reasonable per-extension pending queue cap
$pendingCount = (int)$database->select(
    "SELECT COUNT(*) FROM webtexting_scheduled_messages WHERE domain_uuid = :domain_uuid AND extension_uuid = :extension_uuid AND status = 'pending'",
    ['domain_uuid' => $domainUUID, 'extension_uuid' => $extensionUUID],
    'column'
);
if ($pendingCount >= ScheduledMessageHelper::MAX_PENDING_PER_EXTENSION) {
    http_response_code(429);
    echo json_encode([
        "error" => "You have reached the limit of " . ScheduledMessageHelper::MAX_PENDING_PER_EXTENSION . " pending scheduled messages.",
    ], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

// Look up the extension's configured texting number in this domain
$destRow = $database->select(
    "SELECT phone_number
     FROM webtexting_destinations
     WHERE domain_uuid = :domain_uuid
       AND extension_uuid = :extension_uuid
     ORDER BY phone_number ASC
     LIMIT 1",
    [
        'domain_uuid' => $domainUUID,
        'extension_uuid' => $extensionUUID,
    ],
    'row'
);
$localNumber = is_array($destRow) && isset($destRow['phone_number']) ? (string)$destRow['phone_number'] : '';

$validated = ScheduledMessageHelper::validateCreatePayload($payload, $localNumber);
if (!$validated['ok']) {
    http_response_code(400);
    echo json_encode(["error" => $validated['error']], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$newUuid = uuid();
$insertSql = "INSERT INTO webtexting_scheduled_messages
              (scheduled_message_uuid, domain_uuid, extension_uuid, local_number, remote_number, group_uuid, message, scheduled_at, status, created_by, created_at, updated_at)
              VALUES
              (:scheduled_message_uuid, :domain_uuid, :extension_uuid, :local_number, :remote_number, NULL, :message, :scheduled_at, 'pending', :created_by, NOW(), NOW())
              RETURNING scheduled_message_uuid, local_number, remote_number, message,
                        {$schedAtExpr} AS scheduled_at, status, error_message,
                        {$createdAtExpr} AS created_at";
$inserted = $database->select($insertSql, [
    'scheduled_message_uuid' => $newUuid,
    'domain_uuid' => $domainUUID,
    'extension_uuid' => $extensionUUID,
    'local_number' => $validated['local_number'],
    'remote_number' => $validated['remote_number'],
    'message' => $validated['message'],
    'scheduled_at' => $validated['scheduled_at_utc'],
    'created_by' => $userUUID,
], 'row');

if (!$inserted || empty($inserted['scheduled_message_uuid'])) {
    error_log("webtexting scheduled-messages.php insert error: " . ($database->message['message'] ?? 'unknown'));
    http_response_code(500);
    echo json_encode(["error" => "Failed to schedule message. Please try again."], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

http_response_code(201);
echo json_encode([
    "ok" => true,
    "scheduled_message" => $inserted,
], JSON_INVALID_UTF8_SUBSTITUTE);
