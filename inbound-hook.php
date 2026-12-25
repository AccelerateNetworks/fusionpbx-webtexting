<?php
require __DIR__."/vendor/autoload.php";

$allowedProviders = ['accelerate-networks'];
$provider = isset($_GET['provider']) && is_string($_GET['provider']) ? $_GET['provider'] : '';
if ($provider === '' || preg_match('/\A[A-Za-z0-9_-]+\z/', $provider) !== 1 || !in_array($provider, $allowedProviders, true)) {
    error_log("rejecting incoming message for invalid provider");
    http_response_code(400);
    die();
}
$providerImportPath = __DIR__."/providers/".$provider.".php";
if (!file_exists($providerImportPath)) {
    error_log("rejecting incoming message for unknown provider: ".$provider);
    http_response_code(400);
    die();
}
require $providerImportPath;

incoming();
