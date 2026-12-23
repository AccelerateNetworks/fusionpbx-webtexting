<?php
require_once __DIR__ . "/vendor/autoload.php";
require_once __DIR__ . "/src/Canonical.php";
require_once __DIR__ . "/src/MessageSearchHelper.php";
require_once "root.php";
require_once "resources/require.php";
require_once "resources/check_auth.php";

header("Content-Type: application/json");

$extensionUUID = isset($_GET['extension_uuid']) && is_string($_GET['extension_uuid']) ? $_GET['extension_uuid'] : '';
$extension = null;
foreach ($_SESSION['user']['extension'] ?? [] as $ext) {
    if (($ext['extension_uuid'] ?? '') === $extensionUUID) {
        $extension = $ext;
        break;
    }
}

// Release PHP session lock immediately after auth so aborted/slow searches never block polling
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

if (!$extension) {
    http_response_code(400);
    echo json_encode(["error" => "invalid or unauthorized extension"], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$rawQuery = isset($_GET['query']) && is_string($_GET['query']) ? trim($_GET['query']) : '';
$queryLen = function_exists('mb_strlen') ? mb_strlen($rawQuery, 'UTF-8') : strlen($rawQuery);
if ($queryLen < MessageSearchHelper::MIN_QUERY_LEN) {
    http_response_code(400);
    echo json_encode(["error" => "search query must be at least " . MessageSearchHelper::MIN_QUERY_LEN . " characters"], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}
if (function_exists('mb_substr')) {
    $query = mb_substr($rawQuery, 0, MessageSearchHelper::MAX_QUERY_LEN, 'UTF-8');
} else {
    $query = substr($rawQuery, 0, MessageSearchHelper::MAX_QUERY_LEN);
}

$limitRaw = isset($_GET['limit']) && is_string($_GET['limit']) ? (int) $_GET['limit'] : MessageSearchHelper::DEFAULT_LIMIT;
$limit = $limitRaw < 1 ? MessageSearchHelper::DEFAULT_LIMIT : min($limitRaw, MessageSearchHelper::MAX_LIMIT);

$groupParam = isset($_GET['group']) && is_string($_GET['group']) ? trim($_GET['group']) : '';
$numberParam = isset($_GET['number']) && is_string($_GET['number']) ? trim($_GET['number']) : '';

$parameters = [
    'extension_uuid' => $extension['extension_uuid'],
    'domain_uuid' => $domain_uuid,
];

$scopeSql = '';
if ($groupParam !== '') {
    if (preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $groupParam) !== 1) {
        http_response_code(400);
        echo json_encode(["error" => "invalid group_uuid"], JSON_INVALID_UTF8_SUBSTITUTE);
        die();
    }
    $scopeSql = " AND group_uuid = :group_uuid ";
    $parameters['group_uuid'] = $groupParam;
} else if ($numberParam !== '') {
    $canonNumber = Canonical::wire($numberParam);
    if (!$canonNumber) {
        http_response_code(400);
        echo json_encode(["error" => "invalid phone number"], JSON_INVALID_UTF8_SUBSTITUTE);
        die();
    }
    $scopeSql = " AND ((from_number = :number OR to_number = :number) AND group_uuid IS NULL) ";
    $parameters['number'] = $canonNumber;
} else {
    http_response_code(400);
    echo json_encode(["error" => "either group or number is required"], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$parameters['pattern'] = MessageSearchHelper::escapeLikePattern($query);

$database = new database;

// Respect soft-delete watermark (#92) so deleted messages never appear in search results
$ownNumber = $database->select(
    "SELECT phone_number FROM webtexting_destinations WHERE domain_uuid = :domain_uuid AND extension_uuid = :extension_uuid",
    ['domain_uuid' => $domain_uuid, 'extension_uuid' => $extension['extension_uuid']],
    'column'
);
if (is_string($ownNumber) && $ownNumber !== '' && $ownNumber[0] === '+') {
    $ownNumber = substr($ownNumber, 1);
}
$threadDeletedAt = null;
if (is_string($ownNumber) && $ownNumber !== '') {
    if ($groupParam !== '') {
        $threadDeletedAt = $database->select(
            "SELECT deleted_at FROM webtexting_threads WHERE domain_uuid = :domain_uuid AND local_number = :local_number AND group_uuid = :group_uuid LIMIT 1",
            ['domain_uuid' => $domain_uuid, 'local_number' => $ownNumber, 'group_uuid' => $groupParam],
            'column'
        );
    } else if (!empty($parameters['number'])) {
        $threadDeletedAt = $database->select(
            "SELECT deleted_at FROM webtexting_threads WHERE domain_uuid = :domain_uuid AND local_number = :local_number AND remote_number = :remote_number AND group_uuid IS NULL LIMIT 1",
            ['domain_uuid' => $domain_uuid, 'local_number' => $ownNumber, 'remote_number' => $parameters['number']],
            'column'
        );
    }
}
$deletedAtClause = '';
if (is_string($threadDeletedAt) && $threadDeletedAt !== '') {
    $deletedAtClause = " AND start_stamp > (:deleted_at::timestamptz)::timestamp ";
    $parameters['deleted_at'] = $threadDeletedAt;
}

// Exclude RCS file-transfer CPIM XML rows (<file-info / rcs-ft-http) before applying SQL_CAP
$sql = "SELECT message_uuid, content_type, direction, from_number, to_number, group_uuid, message, start_stamp
        FROM webtexting_messages
        WHERE extension_uuid = :extension_uuid
          AND domain_uuid = :domain_uuid"
    . $scopeSql
    . $deletedAtClause
    . " AND (content_type <> 'message/cpim' OR (message NOT LIKE '%<file-info%' AND message NOT LIKE '%rcs-ft-http%'))
        AND message ILIKE :pattern ESCAPE '!'
        ORDER BY start_stamp DESC
        LIMIT " . MessageSearchHelper::SQL_CAP;

$rows = $database->select($sql, $parameters, 'all');
unset($parameters);

if (!is_array($rows)) {
    $rows = [];
}

$filtered = MessageSearchHelper::filterRows($rows, $query, $limit, MessageSearchHelper::SQL_CAP);

echo json_encode([
    'query' => $query,
    'count' => count($filtered['messages']),
    'hasMore' => $filtered['hasMore'],
    'messages' => $filtered['messages'],
], JSON_INVALID_UTF8_SUBSTITUTE);
