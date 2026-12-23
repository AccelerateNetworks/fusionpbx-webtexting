<?php
require_once __DIR__ . "/vendor/autoload.php";
require_once __DIR__ . '/src/Canonical.php';
require_once "root.php";
require_once "resources/require.php";
require_once "resources/check_auth.php";

header("Content-Type: application/json");

foreach ($_SESSION['user']['extension'] as $ext) {
    if ($ext['extension_uuid'] == $_GET['extension_uuid']) {
        $extension = $ext;
        break;
    }
}

if (!$extension) {
    http_response_code(400);
    echo json_encode(array("error" => "invalid or unauthorized extension"));
    die();
}

$database = new database;

$ownNumber = $database->select(
    "SELECT phone_number FROM webtexting_destinations WHERE domain_uuid = :domain_uuid AND extension_uuid = :extension_uuid",
    ['domain_uuid' => $domain_uuid, 'extension_uuid' => $extension['extension_uuid']],
    'column'
);
if (is_string($ownNumber) && $ownNumber !== '' && $ownNumber[0] === '+') {
    $ownNumber = substr($ownNumber, 1);
}

$sql = "SELECT content_type, direction, from_number, message, start_stamp, to_number, group_uuid, message_uuid, delivered FROM webtexting_messages WHERE extension_uuid = :extension_uuid AND domain_uuid = :domain_uuid ";
$threadDeletedAt = null;
if (!empty($_GET['group'])) {
    $sql .= " AND group_uuid = :group_uuid ";
    $parameters['group_uuid'] = $_GET['group'];
    if (is_string($ownNumber) && $ownNumber !== '') {
        $threadDeletedAt = $database->select(
            "SELECT deleted_at FROM webtexting_threads WHERE domain_uuid = :domain_uuid AND local_number = :local_number AND group_uuid = :group_uuid LIMIT 1",
            ['domain_uuid' => $domain_uuid, 'local_number' => $ownNumber, 'group_uuid' => $_GET['group']],
            'column'
        );
    }
} else if (!empty($_GET['number'])) {
    $canonNumber = Canonical::wire($_GET['number']);
    $sql .= " AND ((from_number = :number OR to_number = :number) AND group_uuid IS NULL) ";
    $parameters['number'] = $canonNumber;
    if (is_string($ownNumber) && $ownNumber !== '' && is_string($canonNumber) && $canonNumber !== '') {
        $threadDeletedAt = $database->select(
            "SELECT deleted_at FROM webtexting_threads WHERE domain_uuid = :domain_uuid AND local_number = :local_number AND remote_number = :remote_number AND group_uuid IS NULL LIMIT 1",
            ['domain_uuid' => $domain_uuid, 'local_number' => $ownNumber, 'remote_number' => $canonNumber],
            'column'
        );
    }
} else if (is_string($ownNumber) && $ownNumber !== '') {
    // Global backfill: never re-inject messages at or before a soft-deleted thread's watermark (#92)
    // Match remote party via direction so deleting a self-conversation never hides other threads (Fable MF5).
    $sql .= " AND NOT EXISTS (
        SELECT 1 FROM webtexting_threads t
        WHERE t.domain_uuid = webtexting_messages.domain_uuid
          AND t.local_number = :own_number_filter
          AND t.deleted_at IS NOT NULL
          AND webtexting_messages.start_stamp <= (t.deleted_at)::timestamp
          AND (
              (webtexting_messages.group_uuid IS NOT NULL AND t.group_uuid = webtexting_messages.group_uuid)
              OR (webtexting_messages.group_uuid IS NULL AND t.group_uuid IS NULL
                  AND t.remote_number = CASE
                      WHEN webtexting_messages.direction = 'incoming' THEN webtexting_messages.from_number
                      ELSE webtexting_messages.to_number
                  END)
          )
    )";
    $parameters['own_number_filter'] = $ownNumber;
}
if (is_string($threadDeletedAt) && $threadDeletedAt !== '') {
    $sql .= " AND start_stamp > (:deleted_at::timestamptz)::timestamp ";
    $parameters['deleted_at'] = $threadDeletedAt;
}
if (!empty($_GET['older_than'])) {
    $sql .= " AND start_stamp < (SELECT start_stamp FROM webtexting_messages WHERE message_uuid = :older_than)";
    $parameters['older_than'] = $_GET['older_than'];
} else if (!empty($_GET['younger_than'])) {
    $sql .= " AND (start_stamp between  :younger_than AND NOW())";
    $parameters['younger_than'] = $_GET['younger_than'];
}
$sql .= " ORDER BY start_stamp DESC LIMIT 30;";
$parameters['extension_uuid'] = $extension['extension_uuid'];
$parameters['domain_uuid'] = $domain_uuid;
$messages = $database->select($sql, $parameters, 'all');
unset($parameters);
if (!is_array($messages)) {
    $messages = [];
}

foreach ($messages as $i => $message) {
    if ($message['content_type'] != "message/cpim") {
        continue;
    }

    // generate a pre-signed download URL before delivering it to things that will download it
    $body = CPIM::fromString($message['message']);
    if ($body->fileURL) {
        $body->fileURL = S3Helper::GetDownloadURL($body->fileURL);
    }
    $messages[$i]['message'] = $body->toString();
}


echo json_encode(array("messages" => $messages));