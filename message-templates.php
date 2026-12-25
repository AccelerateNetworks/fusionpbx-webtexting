<?php
require_once __DIR__ . "/vendor/autoload.php";
require_once __DIR__ . "/src/KeywordAutoResponder.php";
require_once "root.php";
require_once "resources/require.php";
require_once "resources/check_auth.php";

header("Content-Type: application/json");

const WEBTEXTING_TEMPLATE_MAX_NAME_LEN = 120;
const WEBTEXTING_TEMPLATE_MAX_BODY_LEN = 1600;
const WEBTEXTING_TEMPLATE_MAX_META_LEN = 255;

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
$userUUID = isset($_SESSION['user_uuid']) && is_string($_SESSION['user_uuid']) ? $_SESSION['user_uuid'] : null;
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

$strField = static function (array $src, string $key, int $maxLen): string {
    if (!isset($src[$key]) || !is_string($src[$key])) {
        return '';
    }
    $val = trim($src[$key]);
    if ($val === '') {
        return '';
    }
    if (function_exists('mb_substr')) {
        return mb_substr($val, 0, $maxLen, 'UTF-8');
    }
    return substr($val, 0, $maxLen);
};

$templateName = $strField($payload, 'templateName', WEBTEXTING_TEMPLATE_MAX_NAME_LEN);
$body = $strField($payload, 'body', WEBTEXTING_TEMPLATE_MAX_BODY_LEN + 1);
$bodyLen = function_exists('mb_strlen') ? mb_strlen($body, 'UTF-8') : strlen($body);

if ($templateName === '' || $body === '') {
    http_response_code(400);
    echo json_encode(["error" => "Template name and body are required."], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}
if ($bodyLen > WEBTEXTING_TEMPLATE_MAX_BODY_LEN) {
    http_response_code(400);
    echo json_encode(["error" => "Template body must be " . WEBTEXTING_TEMPLATE_MAX_BODY_LEN . " characters or fewer."], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$rawEnabled = $payload['enabled'] ?? true;
if (is_bool($rawEnabled)) {
    $enabled = $rawEnabled ? 'true' : 'false';
} else if (is_string($rawEnabled)) {
    $lower = strtolower(trim($rawEnabled));
    $enabled = ($lower === 'false' || $lower === '0' || $lower === 'no') ? 'false' : 'true';
} else {
    $enabled = $rawEnabled ? 'true' : 'false';
}

$language = $strField($payload, 'language', WEBTEXTING_TEMPLATE_MAX_META_LEN);
$category = $strField($payload, 'category', WEBTEXTING_TEMPLATE_MAX_META_LEN);
$subcategory = $strField($payload, 'subcategory', WEBTEXTING_TEMPLATE_MAX_META_LEN);
$rawSubject = isset($payload['subject']) && is_string($payload['subject']) ? $payload['subject'] : '';
$subject = $strField($payload, 'subject', WEBTEXTING_TEMPLATE_MAX_META_LEN);
$templateType = KeywordAutoResponder::normalizeTemplateType($payload['templateType'] ?? '');
$description = $strField($payload, 'description', WEBTEXTING_TEMPLATE_MAX_META_LEN);

$rawUuid = isset($payload['template_uuid']) && is_string($payload['template_uuid']) ? trim($payload['template_uuid']) : '';
$isCreate = ($rawUuid === '' || strtolower($rawUuid) === 'undefined' || strtolower($rawUuid) === 'null');

if (!$isCreate && preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $rawUuid) !== 1) {
    http_response_code(400);
    echo json_encode(["error" => "invalid template_uuid"], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$database = new database;

// Gate creating, editing, converting, or disabling domain-wide Keyword Auto-Response rules behind admin role (#56)
$isKeywordRule = ($templateType === KeywordAutoResponder::TEMPLATE_TYPE_KEYWORD_AUTO_RESPONSE);
if (!$isCreate) {
    $existingRow = $database->select(
        "SELECT template_type FROM webtexting_message_templates WHERE email_template_uuid = :template_uuid AND domain_uuid = :domain_uuid LIMIT 1",
        ['template_uuid' => $rawUuid, 'domain_uuid' => $domain_uuid],
        'row'
    );
    if (is_array($existingRow) && KeywordAutoResponder::isKeywordAutoResponseTemplate($existingRow)) {
        $isKeywordRule = true;
    }
}
if ($isKeywordRule && !$isDomainAdmin) {
    http_response_code(403);
    echo json_encode([
        "error" => "Only domain administrators can create or modify Keyword Auto-Response rules.",
    ], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

if ($templateType === KeywordAutoResponder::TEMPLATE_TYPE_KEYWORD_AUTO_RESPONSE) {
    $parsedKw = KeywordAutoResponder::parseTriggerKeywordsStrict($rawSubject);
    if ($parsedKw['has_control']) {
        http_response_code(400);
        echo json_encode(["error" => "Trigger keywords contain invalid characters."], JSON_INVALID_UTF8_SUBSTITUTE);
        die();
    }
    if ($parsedKw['too_long']) {
        http_response_code(400);
        echo json_encode([
            "error" => "Each trigger keyword must be " . KeywordAutoResponder::MAX_KEYWORD_LEN . " characters or fewer.",
        ], JSON_INVALID_UTF8_SUBSTITUTE);
        die();
    }
    if ($parsedKw['too_many']) {
        http_response_code(400);
        echo json_encode([
            "error" => "At most " . KeywordAutoResponder::MAX_KEYWORDS_PER_RULE . " trigger keywords are allowed per rule.",
        ], JSON_INVALID_UTF8_SUBSTITUTE);
        die();
    }
    $keywords = $parsedKw['keywords'];
    if (empty($keywords)) {
        http_response_code(400);
        echo json_encode([
            "error" => "Keyword Auto-Response templates must include at least one trigger keyword (e.g. STOP, HELP, INFO).",
        ], JSON_INVALID_UTF8_SUBSTITUTE);
        die();
    }
    $subject = KeywordAutoResponder::formatTriggerKeywords($keywords);
    $subjectLen = function_exists('mb_strlen') ? mb_strlen($subject, 'UTF-8') : strlen($subject);
    if ($subjectLen > WEBTEXTING_TEMPLATE_MAX_META_LEN) {
        http_response_code(400);
        echo json_encode([
            "error" => "Trigger keywords list must be " . WEBTEXTING_TEMPLATE_MAX_META_LEN . " characters or fewer.",
        ], JSON_INVALID_UTF8_SUBSTITUTE);
        die();
    }

    // Prevent self-loop / cross-rule ping-pong loops where the reply body itself is a trigger keyword
    $allKeywords = $keywords;
    $existingRules = $database->select(
        "SELECT email_template_uuid, template_subject, template_body
         FROM webtexting_message_templates
         WHERE domain_uuid = :domain_uuid
           AND LOWER(TRIM(COALESCE(template_type, ''))) = :template_type",
        [
            'domain_uuid' => $domain_uuid,
            'template_type' => strtolower(KeywordAutoResponder::TEMPLATE_TYPE_KEYWORD_AUTO_RESPONSE),
        ],
        'all'
    );
    if (is_array($existingRules)) {
        foreach ($existingRules as $rule) {
            if (!$isCreate && (($rule['email_template_uuid'] ?? '') === $rawUuid)) {
                continue;
            }
            $allKeywords = array_merge($allKeywords, KeywordAutoResponder::parseTriggerKeywords($rule['template_subject'] ?? ''));
        }
    }
    if (KeywordAutoResponder::bodyMatchesAnyKeyword($body, $allKeywords)) {
        http_response_code(400);
        echo json_encode([
            "error" => "Reply body cannot itself match a configured trigger keyword (prevents auto-reply loops).",
        ], JSON_INVALID_UTF8_SUBSTITUTE);
        die();
    }
}

if ($isCreate) {
    $newUuid = uuid();
    $sql = "INSERT INTO webtexting_message_templates
            (email_template_uuid, domain_uuid, template_language, template_category, template_subcategory, template_subject, template_body, template_type, template_enabled, template_description, template_name, insert_date, insert_user, update_date, update_user)
            VALUES
            (:email_template_uuid, :domain_uuid, :template_lang, :template_cat, :template_subcat, :template_subject, :template_body, :template_type, :template_enabled, :template_desc, :template_name, NOW(), :insert_user, NOW(), :update_user)";
    $parameters = [
        'email_template_uuid' => $newUuid,
        'domain_uuid' => $domain_uuid,
        'template_lang' => $language,
        'template_cat' => $category,
        'template_subcat' => $subcategory,
        'template_subject' => $subject,
        'template_body' => $body,
        'template_type' => $templateType,
        'template_enabled' => $enabled,
        'template_desc' => $description,
        'template_name' => $templateName,
        'insert_user' => $userUUID,
        'update_user' => $userUUID,
    ];
    $ok = $database->execute($sql, $parameters);
    unset($parameters);
    if ($ok === false) {
        error_log("webtexting message-templates.php insert error: " . ($database->message['message'] ?? 'unknown'));
        http_response_code(500);
        echo json_encode(["error" => "Failed to create template."], JSON_INVALID_UTF8_SUBSTITUTE);
        die();
    }
    echo json_encode([
        "ok" => true,
        "action" => "created",
        "email_template_uuid" => $newUuid,
    ], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

if (preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $rawUuid) !== 1) {
    http_response_code(400);
    echo json_encode(["error" => "invalid template_uuid"], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$sql = "UPDATE webtexting_message_templates
        SET template_language = :template_lang,
            template_category = :template_cat,
            template_subcategory = :template_subcat,
            template_subject = :template_subject,
            template_body = :template_body,
            template_type = :template_type,
            template_enabled = :template_enabled,
            template_description = :template_desc,
            template_name = :template_name,
            update_date = NOW(),
            update_user = :update_user
        WHERE email_template_uuid = :template_uuid
          AND domain_uuid = :domain_uuid
        RETURNING email_template_uuid";
$parameters = [
    'template_uuid' => $rawUuid,
    'domain_uuid' => $domain_uuid,
    'template_lang' => $language,
    'template_cat' => $category,
    'template_subcat' => $subcategory,
    'template_subject' => $subject,
    'template_body' => $body,
    'template_type' => $templateType,
    'template_enabled' => $enabled,
    'template_desc' => $description,
    'template_name' => $templateName,
    'update_user' => $userUUID,
];
$updated = $database->select($sql, $parameters, 'row');
unset($parameters);

if (!$updated) {
    http_response_code(404);
    echo json_encode(["error" => "Template not found or could not be updated."], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

echo json_encode([
    "ok" => true,
    "action" => "updated",
    "email_template_uuid" => $rawUuid,
], JSON_INVALID_UTF8_SUBSTITUTE);
