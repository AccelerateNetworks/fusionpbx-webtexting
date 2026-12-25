<?php
require_once __DIR__ . "/vendor/autoload.php";
require_once __DIR__ . "/src/Canonical.php";
require_once __DIR__ . "/src/ThreadLifecycleHelper.php";
require_once __DIR__ . "/src/MessageSyncHelper.php";
require_once "root.php";
require_once "resources/require.php";
require_once "resources/check_auth.php";

header("Content-Type: application/json");

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(["error" => "method not allowed; use POST"], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$contentType = (string) ($_SERVER['CONTENT_TYPE'] ?? '');
if (!MessageSyncHelper::isJsonContentType($contentType)) {
    http_response_code(415);
    echo json_encode(["error" => "Content-Type must be application/json"], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$rawBody = file_get_contents('php://input');
$payload = is_string($rawBody) && $rawBody !== '' ? json_decode($rawBody, true) : null;
if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(["error" => "invalid JSON body"], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$extensionUUID = isset($payload['extension_uuid']) && is_string($payload['extension_uuid'])
    ? trim($payload['extension_uuid'])
    : '';
$extension = null;
foreach ($_SESSION['user']['extension'] ?? [] as $ext) {
    if (($ext['extension_uuid'] ?? '') === $extensionUUID && $extensionUUID !== '') {
        $extension = $ext;
        break;
    }
}

// Release PHP session lock immediately after auth check
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

if (!$extension) {
    http_response_code(400);
    echo json_encode(["error" => "invalid or unauthorized extension"], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

if (empty($domain_uuid) || !is_string($domain_uuid)) {
    http_response_code(400);
    echo json_encode(["error" => "missing domain context"], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$action = ThreadLifecycleHelper::validateAction($payload['action'] ?? null);
if ($action === null) {
    http_response_code(400);
    echo json_encode(["error" => "invalid action; expected archive, unarchive, or delete"], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$scopes = ThreadLifecycleHelper::resolveTargetScopes($payload);
if ($scopes === null) {
    http_response_code(400);
    echo json_encode(["error" => "valid thread_uuid, group_uuid, or remote_number is required"], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$database = new database;

$sql = "SELECT phone_number FROM webtexting_destinations WHERE domain_uuid = :domain_uuid AND extension_uuid = :extension_uuid";
$ownNumber = $database->select($sql, [
    'domain_uuid' => $domain_uuid,
    'extension_uuid' => $extension['extension_uuid'],
], 'column');

if (!$ownNumber || !is_string($ownNumber)) {
    http_response_code(400);
    echo json_encode(["error" => "no SMS-enabled number for this extension"], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}
if ($ownNumber[0] === '+') {
    $ownNumber = substr($ownNumber, 1);
}

$whereParts = [
    "domain_uuid = :domain_uuid",
    "local_number = :local_number",
];
$parameters = [
    'domain_uuid' => $domain_uuid,
    'local_number' => $ownNumber,
];

// AND every supplied identifier together so a mismatched thread_uuid + route key
// can never mutate the wrong conversation (Fable MF1).
if (isset($scopes['thread_uuid'])) {
    $whereParts[] = "thread_uuid = :thread_uuid";
    $parameters['thread_uuid'] = $scopes['thread_uuid'];
}
if (isset($scopes['group_uuid'])) {
    $whereParts[] = "group_uuid = :group_uuid";
    $parameters['group_uuid'] = $scopes['group_uuid'];
}
if (isset($scopes['remote_number'])) {
    $whereParts[] = "remote_number = :remote_number";
    $whereParts[] = "group_uuid IS NULL";
    $parameters['remote_number'] = $scopes['remote_number'];
}

$whereSql = implode(" AND ", $whereParts);

if ($action === ThreadLifecycleHelper::ACTION_ARCHIVE) {
    $updateSql = "UPDATE webtexting_threads
                  SET archived_at = NOW()
                  WHERE {$whereSql}
                    AND (deleted_at IS NULL OR last_message > deleted_at)
                  RETURNING thread_uuid, archived_at, deleted_at, last_message";
} else if ($action === ThreadLifecycleHelper::ACTION_UNARCHIVE) {
    $updateSql = "UPDATE webtexting_threads
                  SET archived_at = NULL
                  WHERE {$whereSql}
                    AND (deleted_at IS NULL OR last_message > deleted_at)
                  RETURNING thread_uuid, archived_at, deleted_at, last_message";
} else {
    // Soft-delete watermark >= both NOW() and last_message so thread hides immediately
    // and any prior messages (<= deleted_at) stay hidden even if the contact texts again.
    $updateSql = "UPDATE webtexting_threads
                  SET deleted_at = GREATEST(NOW(), COALESCE(last_message, NOW())),
                      archived_at = NULL
                  WHERE {$whereSql}
                  RETURNING thread_uuid, archived_at, deleted_at, last_message";
}

$row = $database->select($updateSql, $parameters, 'row');
unset($parameters);

$dbCode = isset($database->message['code']) ? (string) $database->message['code'] : '';
if ($row === false && $dbCode !== '' && $dbCode !== '200') {
    http_response_code(500);
    echo json_encode(["error" => "failed to update conversation"], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

if (!is_array($row) || empty($row)) {
    http_response_code(404);
    echo json_encode(["error" => "conversation not found"], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

echo json_encode([
    "ok" => true,
    "action" => $action,
    "threadUUID" => $row['thread_uuid'] ?? null,
    "archived" => !empty($row['archived_at']),
    "archivedAt" => $row['archived_at'] ?? null,
    "deletedAt" => $row['deleted_at'] ?? null,
], JSON_INVALID_UTF8_SUBSTITUTE);
