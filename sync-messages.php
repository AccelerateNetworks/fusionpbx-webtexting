<?php
require_once __DIR__ . "/vendor/autoload.php";
require_once __DIR__ . "/src/Canonical.php";
require_once __DIR__ . "/src/LocalNumber.php";
require_once __DIR__ . "/src/WebtextingSecrets.php";
require_once __DIR__ . "/src/ThreadLifecycleHelper.php";
require_once __DIR__ . "/src/MessageSyncHelper.php";
require_once __DIR__ . "/src/CPIM.php";
require_once __DIR__ . "/src/S3Helper.php";
require_once "root.php";
require_once "resources/require.php";

header("Content-Type: application/json");

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'POST') {
    http_response_code(405);
    echo json_encode(["error" => "Method not allowed; use GET or POST."], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$payload = [];
if ($method === 'POST') {
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (!MessageSyncHelper::isJsonContentType($contentType)) {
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
}

// Dual-mode authentication (fail-closed):
//  1) Dedicated service/bridge token (`Authorization: Bearer ...` or `X-Client-Secret: ...`)
//     verified via hash_equals against `webtexting_sync_token` (NEVER reuses carrier webhook
//     `acceleratenetworks_inbound_token`). Requires `local_number` resolved via LocalNumber::Get().
//  2) Standard FusionPBX user session (`resources/check_auth.php`) scoped to an authorized `extension_uuid`.
$serviceToken = MessageSyncHelper::extractServiceToken($_SERVER);
$domainUUID = '';
$extensionUUID = '';
$localNumber = '';

$database = new database;

if ($serviceToken !== null) {
    $expected = (string)WebtextingSecrets::get(MessageSyncHelper::SYNC_SECRET_SETTING);
    if (!MessageSyncHelper::verifyServiceToken($expected, $serviceToken)) {
        http_response_code(401);
        echo json_encode(["error" => "Unauthorized."], JSON_INVALID_UTF8_SUBSTITUTE);
        die();
    }
    $rawNum = $method === 'POST'
        ? ($payload['local_number'] ?? '')
        : ($_GET['local_number'] ?? '');
    $canonNum = is_string($rawNum) ? Canonical::wire(trim($rawNum)) : '';
    if (!is_string($canonNum) || $canonNum === '') {
        http_response_code(400);
        echo json_encode(["error" => "local_number is required for service-authenticated sync requests."], JSON_INVALID_UTF8_SUBSTITUTE);
        die();
    }
    $dest = LocalNumber::Get($canonNum);
    if ($dest === null) {
        http_response_code(404);
        echo json_encode(["error" => "Unknown local_number."], JSON_INVALID_UTF8_SUBSTITUTE);
        die();
    }
    $domainUUID = $dest->domainUUID;
    $extensionUUID = $dest->extensionUUID;
    $localNumber = $canonNum;
} else {
    require_once "resources/check_auth.php";

    $extensionUUID = $method === 'POST'
        ? (isset($payload['extension_uuid']) && is_string($payload['extension_uuid']) ? trim($payload['extension_uuid']) : '')
        : (isset($_GET['extension_uuid']) && is_string($_GET['extension_uuid']) ? trim($_GET['extension_uuid']) : '');
    $requestedNum = $method === 'POST'
        ? (isset($payload['local_number']) && is_string($payload['local_number']) ? Canonical::wire(trim($payload['local_number'])) : '')
        : (isset($_GET['local_number']) && is_string($_GET['local_number']) ? Canonical::wire(trim($_GET['local_number'])) : '');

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
    $ownedNumbers = [];
    if (is_array($destRows)) {
        foreach ($destRows as $dRow) {
            $c = isset($dRow['phone_number']) ? Canonical::wire((string)$dRow['phone_number']) : '';
            if (is_string($c) && $c !== '' && !in_array($c, $ownedNumbers, true)) {
                $ownedNumbers[] = $c;
            }
        }
    }
    if (empty($ownedNumbers)) {
        http_response_code(404);
        echo json_encode(["error" => "No SMS-enabled number for this extension."], JSON_INVALID_UTF8_SUBSTITUTE);
        die();
    }
    if (is_string($requestedNum) && $requestedNum !== '') {
        if (!in_array($requestedNum, $ownedNumbers, true)) {
            http_response_code(403);
            echo json_encode(["error" => "Selected local_number is not assigned to this extension."], JSON_INVALID_UTF8_SUBSTITUTE);
            die();
        }
        $localNumber = $requestedNum;
    } else {
        $localNumber = $ownedNumbers[0];
    }
}

if ($method === 'GET') {
    $sinceCheck = MessageSyncHelper::parseSinceCursor($_GET['since'] ?? null);
    if (!$sinceCheck['ok']) {
        http_response_code(400);
        echo json_encode(["error" => $sinceCheck['error']], JSON_INVALID_UTF8_SUBSTITUTE);
        die();
    }
    $sinceUtc = $sinceCheck['utc'];
    $afterUuidRaw = isset($_GET['after_uuid']) && is_string($_GET['after_uuid']) ? trim($_GET['after_uuid']) : '';
    $afterUuid = null;
    if ($afterUuidRaw !== '') {
        if (!MessageSyncHelper::isValidUuid($afterUuidRaw)) {
            http_response_code(400);
            echo json_encode(["error" => "Invalid after_uuid."], JSON_INVALID_UTF8_SUBSTITUTE);
            die();
        }
        if ($sinceUtc === null) {
            http_response_code(400);
            echo json_encode(["error" => "after_uuid requires since."], JSON_INVALID_UTF8_SUBSTITUTE);
            die();
        }
        $afterUuid = $afterUuidRaw;
    }

    $limit = MessageSyncHelper::clampLimit($_GET['limit'] ?? MessageSyncHelper::DEFAULT_LIMIT);
    $msgSql = MessageSyncHelper::buildBackfillMessagesSql($sinceUtc !== null, $afterUuid !== null, $limit);
    $msgParams = [
        'domain_uuid' => $domainUUID,
        'extension_uuid' => $extensionUUID,
        'local_number' => $localNumber,
    ];
    if ($sinceUtc !== null) {
        $msgParams['since_utc'] = $sinceUtc;
    }
    if ($afterUuid !== null) {
        $msgParams['after_uuid'] = $afterUuid;
    }

    $rawRows = $database->select($msgSql, $msgParams, 'all');
    if (MessageSyncHelper::isDbError($rawRows, $database->message ?? null)) {
        error_log("webtexting sync-messages.php message query error: " . ($database->message['message'] ?? 'unknown'));
        http_response_code(500);
        echo json_encode(["error" => "Failed to query sync messages."], JSON_INVALID_UTF8_SUBSTITUTE);
        die();
    }
    $rows = is_array($rawRows) ? $rawRows : [];
    $hasMore = count($rows) > $limit;
    if ($hasMore) {
        $rows = array_slice($rows, 0, $limit);
    }

    $messages = [];
    foreach ($rows as $row) {
        $media = null;
        $rawBody = (string)($row['message'] ?? '');
        $ct = (string)($row['content_type'] ?? 'text/plain');
        if ($ct === 'message/cpim' && $rawBody !== '') {
            try {
                $cpim = CPIM::fromString($rawBody);
                if ($cpim instanceof CPIM && !empty($cpim->fileURL)) {
                    $signedUrl = S3Helper::GetDownloadURL($cpim->fileURL);
                    $cpim->fileURL = $signedUrl;
                    $row['message'] = $cpim->toString();
                    $media = [
                        'filename' => $cpim->fileName ?? null,
                        'content_type' => $cpim->fileContentType ?? null,
                        'size' => isset($cpim->fileSize) ? (int)$cpim->fileSize : null,
                        'url' => $signedUrl,
                    ];
                }
            } catch (Throwable $ignored) {
                // Keep original body if CPIM parse fails
            }
        }
        $messages[] = MessageSyncHelper::formatMessageRow($row, $media);
    }

    $nextCursor = null;
    if (!empty($messages)) {
        $last = $messages[count($messages) - 1];
        $nextCursor = [
            'since' => $last['sent_at'],
            'after_uuid' => $last['message_uuid'],
        ];
    }

    $delParams = [
        'domain_uuid' => $domainUUID,
        'local_number' => $localNumber,
    ];
    if ($sinceUtc !== null) {
        $delParams['since_utc'] = $sinceUtc;
    }
    $deletedRaw = $database->select(MessageSyncHelper::buildDeletedThreadsSql($sinceUtc !== null), $delParams, 'all');
    if (MessageSyncHelper::isDbError($deletedRaw, $database->message ?? null)) {
        error_log("webtexting sync-messages.php deleted_threads query error: " . ($database->message['message'] ?? 'unknown'));
        http_response_code(500);
        echo json_encode(["error" => "Failed to query deleted thread tombstones."], JSON_INVALID_UTF8_SUBSTITUTE);
        die();
    }
    $deletedThreads = [];
    foreach (is_array($deletedRaw) ? $deletedRaw : [] as $dRow) {
        $deletedThreads[] = MessageSyncHelper::formatDeletedThreadRow($dRow);
    }

    $archivedRaw = $database->select(MessageSyncHelper::buildArchivedThreadsSql(), [
        'domain_uuid' => $domainUUID,
        'local_number' => $localNumber,
    ], 'all');
    if (MessageSyncHelper::isDbError($archivedRaw, $database->message ?? null)) {
        error_log("webtexting sync-messages.php archived_threads query error: " . ($database->message['message'] ?? 'unknown'));
        http_response_code(500);
        echo json_encode(["error" => "Failed to query archived threads."], JSON_INVALID_UTF8_SUBSTITUTE);
        die();
    }

    echo json_encode([
        'ok' => true,
        'domain_uuid' => $domainUUID,
        'extension_uuid' => $extensionUUID,
        'local_number' => $localNumber,
        'server_time' => gmdate('Y-m-d\TH:i:s\Z'),
        'tombstone_rule' => MessageSyncHelper::TOMBSTONE_RULE,
        'messages' => $messages,
        'has_more' => $hasMore,
        'next_cursor' => $nextCursor,
        'deleted_threads' => $deletedThreads,
        'archived_threads' => is_array($archivedRaw) ? $archivedRaw : [],
    ], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

// POST: synced conversation lifecycle action (delete / archive / unarchive)
$action = ThreadLifecycleHelper::validateAction($payload['action'] ?? null);
if ($action === null) {
    http_response_code(400);
    echo json_encode(["error" => "Invalid action; expected archive, unarchive, or delete."], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}
$scopes = ThreadLifecycleHelper::resolveTargetScopes($payload);
if ($scopes === null) {
    http_response_code(400);
    echo json_encode(["error" => "Valid thread_uuid, group_uuid, or remote_number is required."], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

// Optional client delete watermark (`watermark` or `deleted_before`, ISO-8601 UTC/offset) so
// delayed/offline deletes never hide newer messages received after the user deleted offline.
$rawWatermark = $payload['watermark'] ?? ($payload['deleted_before'] ?? null);
$wmCheck = MessageSyncHelper::parseIsoTimestamp($rawWatermark, 'watermark');
if (!$wmCheck['ok']) {
    http_response_code(400);
    echo json_encode(["error" => $wmCheck['error']], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}
$watermarkUtc = $wmCheck['utc'];

$whereParts = [
    "domain_uuid = :domain_uuid",
    "local_number = :local_number",
];
$params = [
    'domain_uuid' => $domainUUID,
    'local_number' => $localNumber,
];
if (isset($scopes['thread_uuid'])) {
    $whereParts[] = "thread_uuid = :thread_uuid";
    $params['thread_uuid'] = $scopes['thread_uuid'];
}
if (isset($scopes['group_uuid'])) {
    $whereParts[] = "group_uuid = :group_uuid";
    $params['group_uuid'] = $scopes['group_uuid'];
}
if (isset($scopes['remote_number'])) {
    $whereParts[] = "remote_number = :remote_number";
    $whereParts[] = "group_uuid IS NULL";
    $params['remote_number'] = $scopes['remote_number'];
}
$whereSql = implode(' AND ', $whereParts);
$delIso = MessageSyncHelper::utcIsoColumnExpr('deleted_at', true);
$archIso = MessageSyncHelper::utcIsoColumnExpr('archived_at', true);

if ($action === ThreadLifecycleHelper::ACTION_ARCHIVE) {
    $updateSql = "UPDATE webtexting_threads
                  SET archived_at = NOW()
                  WHERE {$whereSql}
                    AND (deleted_at IS NULL OR last_message > deleted_at)
                  RETURNING thread_uuid, {$archIso} AS archived_at, {$delIso} AS deleted_at";
} elseif ($action === ThreadLifecycleHelper::ACTION_UNARCHIVE) {
    $updateSql = "UPDATE webtexting_threads
                  SET archived_at = NULL
                  WHERE {$whereSql}
                    AND (deleted_at IS NULL OR last_message > deleted_at)
                  RETURNING thread_uuid, {$archIso} AS archived_at, {$delIso} AS deleted_at";
} elseif ($watermarkUtc !== null) {
    // Offline/client-scoped delete: clamp watermark to NOW() and never move an existing
    // watermark backwards (replaying an older offline delete is a safe no-op).
    $params['watermark_utc'] = $watermarkUtc;
    $updateSql = "UPDATE webtexting_threads
                  SET deleted_at = GREATEST(COALESCE(deleted_at, '-infinity'::timestamptz), LEAST(:watermark_utc::timestamptz, NOW())),
                      archived_at = CASE
                          WHEN last_message IS NULL OR last_message <= GREATEST(COALESCE(deleted_at, '-infinity'::timestamptz), LEAST(:watermark_utc::timestamptz, NOW()))
                          THEN NULL
                          ELSE archived_at
                      END
                  WHERE {$whereSql}
                  RETURNING thread_uuid, {$archIso} AS archived_at, {$delIso} AS deleted_at";
} else {
    $updateSql = "UPDATE webtexting_threads
                  SET deleted_at = GREATEST(NOW(), COALESCE(last_message, NOW())),
                      archived_at = NULL
                  WHERE {$whereSql}
                  RETURNING thread_uuid, {$archIso} AS archived_at, {$delIso} AS deleted_at";
}

$row = $database->select($updateSql, $params, 'row');
if (MessageSyncHelper::isDbError($row, $database->message ?? null)) {
    error_log("webtexting sync-messages.php update error: " . ($database->message['message'] ?? 'unknown'));
    http_response_code(500);
    echo json_encode(["error" => "Failed to update conversation."], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

// If action=delete matched zero rows and a remote_number or group_uuid was supplied (without
// thread_uuid), insert a tombstone row so orphan messages without a thread row can still be deleted.
if ((!is_array($row) || empty($row['thread_uuid']))
    && $action === ThreadLifecycleHelper::ACTION_DELETE
    && !isset($scopes['thread_uuid'])
    && (isset($scopes['remote_number']) || isset($scopes['group_uuid']))
) {
    $insertParams = [
        'thread_uuid' => uuid(),
        'domain_uuid' => $domainUUID,
        'local_number' => $localNumber,
        'remote_number' => $scopes['remote_number'] ?? null,
        'group_uuid' => $scopes['group_uuid'] ?? null,
    ];
    $deletedExpr = 'NOW()';
    if ($watermarkUtc !== null) {
        $insertParams['watermark_utc'] = $watermarkUtc;
        $deletedExpr = 'LEAST(:watermark_utc::timestamptz, NOW())';
    }
    $insertSql = "INSERT INTO webtexting_threads (thread_uuid, domain_uuid, local_number, remote_number, group_uuid, last_message, deleted_at, archived_at)
                  VALUES (:thread_uuid, :domain_uuid, :local_number, :remote_number, :group_uuid, {$deletedExpr}, {$deletedExpr}, NULL)
                  RETURNING thread_uuid, {$archIso} AS archived_at, {$delIso} AS deleted_at";
    $row = $database->select($insertSql, $insertParams, 'row');
    if (MessageSyncHelper::isDbError($row, $database->message ?? null)) {
        error_log("webtexting sync-messages.php tombstone insert error: " . ($database->message['message'] ?? 'unknown'));
        http_response_code(500);
        echo json_encode(["error" => "Failed to create deletion tombstone."], JSON_INVALID_UTF8_SUBSTITUTE);
        die();
    }
}

if (!is_array($row) || empty($row['thread_uuid'])) {
    http_response_code(404);
    echo json_encode(["error" => "Conversation not found."], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

echo json_encode([
    'ok' => true,
    'action' => $action,
    'thread_uuid' => $row['thread_uuid'],
    'archived' => !empty($row['archived_at']),
    'archived_at' => $row['archived_at'] ?: null,
    'deleted_at' => $row['deleted_at'] ?: null,
], JSON_INVALID_UTF8_SUBSTITUTE);
