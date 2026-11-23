<?php
declare(strict_types=1);

require_once __DIR__."/vendor/autoload.php";  // composer: aws-sdk, guzzle, classmap autoload of src/
require_once "root.php";                       // FusionPBX: sets DOCUMENT_ROOT + adds /var/www/fusionpbx to include_path
require_once "resources/require.php";          // FusionPBX core: database class, uuid() helper, session bootstrap

use Aws\Credentials\Credentials;

// Cap is the source of truth in nginx; this fallback only applies if the location block
// was never added, so log loudly. Log archives are far larger than the 1 MB MMS cap.
$maxUploadBytes = (int)($_SERVER['LOG_MAX_UPLOAD_BYTES'] ?? 0);
if ($maxUploadBytes <= 0) {
    error_log("log-upload-hook: LOG_MAX_UPLOAD_BYTES not set by nginx fastcgi_param — falling back to 32MB.");
    $maxUploadBytes = 32 * 1024 * 1024;
}
// finfo_file() reports either depending on how the archive was written; x-zip-compressed
// is the legacy Windows variant.
const ALLOWED_TYPES = ['application/zip', 'application/x-zip-compressed'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    die();
}

$clientIp = $_SERVER['REMOTE_ADDR'] ?? '-';

// ── Auth ──
// The token identifies the device, and every component of the object key is derived from
// the row it matches. A client cannot choose where its upload lands.
$token = $_GET['token'] ?? '';
if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
    error_log("log-upload-hook: auth rejected malformed token from $clientIp");
    http_response_code(401);
    die();
}
$sql = "SELECT d.device_uuid, d.extension_uuid, d.domain_uuid,
               e.extension, dom.domain_name
        FROM linphone_devices d
        LEFT JOIN v_extensions e ON e.extension_uuid = d.extension_uuid
        LEFT JOIN v_domains dom ON dom.domain_uuid = d.domain_uuid
        WHERE d.upload_secret = :token";
$rows = (new database)->select($sql, ['token' => $token], 'all');
if (count($rows) !== 1) {
    // UNIQUE on upload_secret enforces 0 or 1; fail closed on 2+.
    error_log("log-upload-hook: auth rejected from $clientIp — matched ".count($rows)." rows");
    http_response_code(401);
    die();
}
$device = $rows[0];

// ── Body ──
if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
    $phpErr = $_FILES['file']['error'] ?? 'unset';
    error_log("log-upload-hook: missing/failed file field (err=$phpErr) from $clientIp");
    http_response_code(400);
    die();
}

$tmpPath = $_FILES['file']['tmp_name'];
$size    = (int)$_FILES['file']['size'];

// nginx enforces client_max_body_size at the edge; this catches slippage between the two.
if ($size <= 0 || $size > $maxUploadBytes) {
    error_log("log-upload-hook: rejected $size bytes from $clientIp (cap $maxUploadBytes)");
    http_response_code(413);
    die();
}

$detected = (new finfo(FILEINFO_MIME_TYPE))->file($tmpPath) ?: 'application/octet-stream';
if (!in_array($detected, ALLOWED_TYPES, true)) {
    error_log("log-upload-hook: rejected content-type '$detected' from $clientIp");
    http_response_code(415);
    die();
}

// ── Credentials ──
// A bucket and key pair of its own, so a compromise here cannot read customer MMS media.
$credSql = "SELECT default_setting_subcategory, default_setting_value
            FROM v_default_settings
            WHERE default_setting_subcategory IN
                ('logs_bucket','logs_bucket_endpoint','logs_access_key_id','logs_secret_key')";
$settings = [];
foreach ((new database)->select($credSql, [], 'all') as $cred) {
    $settings[$cred['default_setting_subcategory']] = $cred['default_setting_value'];
}
foreach (['logs_bucket', 'logs_bucket_endpoint', 'logs_access_key_id', 'logs_secret_key'] as $required) {
    if (empty($settings[$required])) {
        error_log("log-upload-hook: $required missing from v_default_settings");
        http_response_code(503);
        die();
    }
}

// ── Write ──
$key = sprintf(
    '%s/%s/%s-%s.zip',
    log_upload_hook_sanitize($device['domain_name'] ?? '', $device['domain_uuid']),
    log_upload_hook_sanitize($device['extension'] ?? '', $device['extension_uuid']),
    $device['device_uuid'],
    gmdate('Ymd\THis\Z')
);

try {
    $s3 = new Aws\S3\S3Client([
        'version' => 'latest',
        'region'  => 'us-east-1',
        'use_path_style_endpoint' => false,
        'endpoint' => $settings['logs_bucket_endpoint'],
        'credentials' => new Credentials($settings['logs_access_key_id'], $settings['logs_secret_key']),
    ]);
    // SourceFile streams from disk rather than reading the whole archive into memory.
    $s3->putObject([
        'Bucket'      => $settings['logs_bucket'],
        'Key'         => $key,
        'SourceFile'  => $tmpPath,
        'ContentType' => 'application/zip',
    ]);
} catch (\Throwable $e) {
    error_log("log-upload-hook: S3 write failed for $key: ".$e->getMessage());
    http_response_code(502);
    die();
}

error_log("log-upload-hook: stored $key ($size bytes) from $clientIp");
header('Content-Type: application/json; charset=UTF-8');
echo json_encode(['key' => $key]);

/** Falls back to the uuid so an unjoined row still lands somewhere identifiable. */
function log_upload_hook_sanitize(string $value, string $fallback): string
{
    $clean = preg_replace('/[^A-Za-z0-9._-]+/', '_', $value);
    $clean = trim((string)$clean, '._');
    return $clean === '' ? $fallback : substr($clean, 0, 128);
}
