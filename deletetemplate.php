<?php
require_once __DIR__ . "/vendor/autoload.php";
require_once __DIR__ . "/src/KeywordAutoResponder.php";
require_once "root.php";
require_once "resources/require.php";
require_once "resources/check_auth.php";

header("Content-Type: application/json");

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(["error" => "method not allowed"], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$payload = json_decode(file_get_contents('php://input'), true);
if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(["error" => "invalid JSON body"], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$extensionUUID = isset($payload['extension_uuid']) && is_string($payload['extension_uuid']) ? $payload['extension_uuid'] : '';
$isDomainAdmin = function_exists('if_group') && (if_group('superadmin') || if_group('admin'));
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

$templateUUID = isset($payload['template_uuid']) && is_string($payload['template_uuid']) ? trim($payload['template_uuid']) : '';
if (preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $templateUUID) !== 1) {
    http_response_code(400);
    echo json_encode(["error" => "invalid template_uuid"], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$database = new database;
$existingRow = $database->select(
    "SELECT template_type FROM webtexting_message_templates WHERE domain_uuid = :domain_uuid AND email_template_uuid = :template_uuid LIMIT 1",
    ['domain_uuid' => $domain_uuid, 'template_uuid' => $templateUUID],
    'row'
);
if (is_array($existingRow) && KeywordAutoResponder::isKeywordAutoResponseTemplate($existingRow) && !$isDomainAdmin) {
    http_response_code(403);
    echo json_encode([
        "error" => "Only domain administrators can delete Keyword Auto-Response rules.",
    ], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$sql = "DELETE FROM webtexting_message_templates
        WHERE domain_uuid = :domain_uuid
          AND email_template_uuid = :template_uuid
        RETURNING email_template_uuid";
$parameters = [
    'domain_uuid' => $domain_uuid,
    'template_uuid' => $templateUUID,
];
$deleted = $database->select($sql, $parameters, 'row');
unset($parameters);

if (!$deleted) {
    http_response_code(404);
    echo json_encode(["error" => "Template not found."], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

// Unlink any missed-call auto-response rules referencing this deleted template (#35)
try {
    $database->execute(
        "UPDATE webtexting_auto_responses
         SET template_uuid = NULL,
             template_name = NULL
         WHERE domain_uuid = :domain_uuid
           AND template_uuid = :template_uuid",
        [
            'domain_uuid' => $domain_uuid,
            'template_uuid' => $templateUUID,
        ]
    );
} catch (Throwable $ignored) {
    // Table may not be migrated yet in older environments
}

echo json_encode([
    "ok" => true,
    "deleted" => true,
    "template_uuid" => $templateUUID,
], JSON_INVALID_UTF8_SUBSTITUTE);
