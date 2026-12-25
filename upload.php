<?php
require_once "root.php";
require_once "resources/require.php";
require_once "resources/check_auth.php";
require_once 'vendor/autoload.php';
require_once __DIR__ . '/src/WebtextingSecrets.php';
require_once __DIR__ . '/src/UploadHelper.php';

if ($_SERVER['REQUEST_METHOD'] != 'POST') {
    http_response_code(400);
    echo "bad request";
    die();
}

$body = json_decode(file_get_contents('php://input'));
header('Content-Type: application/json');

if (!$body || !isset($body->filename) || !is_string($body->filename) || trim($body->filename) === '') {
    http_response_code(400);
    echo json_encode(array("error" => "filename not provided"));
    die();
}

$safeFilename = UploadHelper::sanitizeFilename($body->filename, 'attachment.bin');
$contentType = UploadHelper::normalizeContentType($body->content_type ?? null);

$uploadPath = "outbound/".uuid()."/".$safeFilename;
$downloadUrl = WebtextingSecrets::get('mms_bucket_endpoint')."/".WebtextingSecrets::get('mms_bucket')."/".$uploadPath;

$response = array(
    'upload_url' => S3Helper::GetUploadURL($uploadPath, $contentType),
    'download_url' => $downloadUrl,
    'signed_download_url' => (string)S3Helper::GetDownloadURL($downloadUrl),
);
if ($contentType !== null) {
    $response['content_type'] = $contentType;
}

echo json_encode($response);
