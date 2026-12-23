<?php
require_once __DIR__ . "/vendor/autoload.php";
require_once __DIR__ . "/src/Canonical.php";
require_once "root.php";
require_once "resources/require.php";
require_once "resources/check_auth.php";

header("Content-Type: application/json");

const WEBTEXTING_MAX_GROUP_RECIPIENTS = 20;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(["error" => "method not allowed"]);
    die();
}

$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body)) {
    http_response_code(400);
    echo json_encode(["error" => "invalid JSON body"]);
    die();
}

$extensionUUID = (string) ($body['extension_uuid'] ?? '');
$extension = null;
foreach ($_SESSION['user']['extension'] ?? [] as $ext) {
    if (($ext['extension_uuid'] ?? '') === $extensionUUID) {
        $extension = $ext;
        break;
    }
}
if (!$extension) {
    http_response_code(400);
    echo json_encode(["error" => "invalid or unauthorized extension"]);
    die();
}

$database = new database;
$sql = "SELECT phone_number FROM webtexting_destinations WHERE domain_uuid = :domain_uuid AND extension_uuid = :extension_uuid";
$parameters['domain_uuid'] = $domain_uuid;
$parameters['extension_uuid'] = $extension['extension_uuid'];
$ownNumber = Canonical::wire($database->select($sql, $parameters, 'column'));
unset($parameters);

if (!$ownNumber) {
    http_response_code(400);
    echo json_encode(["error" => "no SMS-enabled number for this extension"]);
    die();
}

$rawMembers = $body['members'] ?? [];
if (!is_array($rawMembers)) {
    http_response_code(400);
    echo json_encode(["error" => "members must be an array of phone numbers"]);
    die();
}

$recipients = [];
foreach ($rawMembers as $raw) {
    $canon = Canonical::wire($raw);
    if (!is_string($canon) || preg_match('/^1[2-9]\d{2}[2-9]\d{6}$/', $canon) !== 1) {
        http_response_code(400);
        echo json_encode(["error" => "invalid group recipient number: " . (string) $raw]);
        die();
    }
    if ($canon !== $ownNumber) {
        $recipients[$canon] = true;
    }
}

$uniqueRecipients = array_keys($recipients);
if (count($uniqueRecipients) < 2) {
    http_response_code(400);
    echo json_encode(["error" => "group conversations require at least 2 other valid phone numbers"]);
    die();
}
if (count($uniqueRecipients) > WEBTEXTING_MAX_GROUP_RECIPIENTS) {
    http_response_code(400);
    echo json_encode(["error" => "group conversations support at most " . WEBTEXTING_MAX_GROUP_RECIPIENTS . " other recipients"]);
    die();
}

// Match Messages::_findGroup() exact sorted CSV storage so carrier replies hit the same group_uuid
$allMembers = $uniqueRecipients;
$allMembers[] = $ownNumber;
sort($allMembers);
$membersCsv = implode(",", $allMembers);

// UTF-8 safe truncation to 120 characters so multibyte names never produce invalid UTF-8
$groupName = isset($body['name']) ? trim((string) $body['name']) : '';
if ($groupName !== '') {
    if (function_exists('mb_substr')) {
        $groupName = mb_substr($groupName, 0, 120, 'UTF-8');
    } else {
        $truncated = preg_replace('/^(.{0,120}).*$/su', '$1', $groupName);
        if (is_string($truncated)) {
            $groupName = $truncated;
        }
    }
}
$groupNameOrNull = $groupName !== '' ? $groupName : null;

$inTx = false;
try {
    if ($database->execute("BEGIN") === false) {
        throw new Exception($database->message['message'] ?? 'failed to begin transaction');
    }
    $inTx = true;

    // Serialize concurrent creation requests for the same (domain, extension, members) tuple
    // without requiring a schema migration.
    $lockKey = $domain_uuid . ':' . $extension['extension_uuid'] . ':' . $membersCsv;
    $lockSql = "SELECT pg_advisory_xact_lock(hashtext(:lock_key))";
    $database->select($lockSql, ['lock_key' => $lockKey], 'column');

    $sql = "SELECT group_uuid, name FROM webtexting_groups WHERE domain_uuid = :domain_uuid AND extension_uuid = :extension_uuid AND members = :members LIMIT 1";
    $parameters = [
        'domain_uuid' => $domain_uuid,
        'extension_uuid' => $extension['extension_uuid'],
        'members' => $membersCsv,
    ];
    $existing = $database->select($sql, $parameters, 'row');

    if ($existing && !empty($existing['group_uuid'])) {
        $groupUUID = $existing['group_uuid'];
        $finalName = $existing['name'];
        if (($finalName === null || $finalName === '') && $groupNameOrNull !== null) {
            $sql = "UPDATE webtexting_groups SET name = :name WHERE group_uuid = :group_uuid AND domain_uuid = :domain_uuid AND extension_uuid = :extension_uuid";
            $updateParams = [
                'name' => $groupNameOrNull,
                'group_uuid' => $groupUUID,
                'domain_uuid' => $domain_uuid,
                'extension_uuid' => $extension['extension_uuid'],
            ];
            if ($database->execute($sql, $updateParams) === false) {
                throw new Exception($database->message['message'] ?? 'failed to update group name');
            }
            $finalName = $groupNameOrNull;
        }
    } else {
        $groupUUID = uuid();
        $sql = "INSERT INTO webtexting_groups (group_uuid, domain_uuid, extension_uuid, members, name) VALUES (:group_uuid, :domain_uuid, :extension_uuid, :members, :name)";
        $insertParams = [
            'group_uuid' => $groupUUID,
            'domain_uuid' => $domain_uuid,
            'extension_uuid' => $extension['extension_uuid'],
            'members' => $membersCsv,
            'name' => $groupNameOrNull,
        ];
        if ($database->execute($sql, $insertParams) === false) {
            throw new Exception($database->message['message'] ?? 'failed to insert group');
        }
        $finalName = $groupNameOrNull;
    }

    // Ensure a thread row exists for this group
    $threadParams = [
        'domain_uuid' => $domain_uuid,
        'group_uuid' => $groupUUID,
        'local_number' => $ownNumber,
    ];
    $sql = "UPDATE webtexting_threads SET last_message = NOW(), archived_at = NULL WHERE domain_uuid = :domain_uuid AND group_uuid = :group_uuid AND local_number = :local_number RETURNING thread_uuid";
    $thread = $database->select($sql, $threadParams, 'row');
    $threadDbCode = isset($database->message['code']) ? (string) $database->message['code'] : '';
    if (!$thread && $threadDbCode !== '' && $threadDbCode !== '200') {
        throw new Exception($database->message['message'] ?? 'failed to update group thread');
    }
    if (!$thread) {
        $sql = "INSERT INTO webtexting_threads (domain_uuid, group_uuid, local_number, last_message) VALUES (:domain_uuid, :group_uuid, :local_number, NOW())";
        if ($database->execute($sql, $threadParams) === false) {
            throw new Exception($database->message['message'] ?? 'failed to create group thread');
        }
    }

    if ($database->execute("COMMIT") === false) {
        throw new Exception($database->message['message'] ?? 'failed to commit transaction');
    }
    $inTx = false;
} catch (Throwable $e) {
    if ($inTx) {
        $database->execute("ROLLBACK");
    }
    error_log("webtexting create-group.php error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(["error" => "failed to save group conversation"]);
    die();
}

echo json_encode([
    "group_uuid" => $groupUUID,
    "members" => $allMembers,
    "name" => $finalName,
    "displayName" => ($finalName !== null && $finalName !== '') ? $finalName : $membersCsv,
    "link" => "thread.php?extension_uuid=" . urlencode($extension['extension_uuid']) . "&group=" . urlencode($groupUUID),
]);
