<?php
require_once __DIR__ . "/vendor/autoload.php";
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

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

if (!$extension) {
    http_response_code(400);
    echo json_encode(["error" => "invalid or unauthorized extension"], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$database = new database;
$sql = "SELECT * FROM webtexting_message_templates WHERE domain_uuid = :domain_uuid ORDER BY template_name ASC, insert_date DESC";
$parameters = ['domain_uuid' => $domain_uuid];
$templates = $database->select($sql, $parameters, 'all');
unset($parameters);

if (!is_array($templates)) {
    $templates = [];
}

echo json_encode($templates, JSON_INVALID_UTF8_SUBSTITUTE);
