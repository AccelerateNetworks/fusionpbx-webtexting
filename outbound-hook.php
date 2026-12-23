<?php
require_once __DIR__."/vendor/autoload.php";
require_once __DIR__ . '/src/Canonical.php';
require_once __DIR__ . '/src/OutboundDeliveryHelper.php';
require_once "root.php";
require_once "resources/require.php";
//require_once "resources/check_auth.php";
require_once "src/AccelerateNetworks.php";

header("Content-Type: application/json");

$session_id = session_id();
$status_of_session = session_status();
// if ($_SERVER['REMOTE_ADDR'] != "127.0.0.1") {
//     error_log("attempt to forge outbound message from ".$_SERVER['REMOTE_ADDR']);
//     http_response_code(401);
//     die();
// }

$event = json_decode(file_get_contents('php://input'));
$parsedReq = OutboundDeliveryHelper::parseOutboundRequest($event);
if (!$parsedReq['ok']) {
    error_log("outbound-hook: rejected payload: " . $parsedReq['error']);
    http_response_code($parsedReq['statusCode']);
    echo json_encode([
        'delivered' => false,
        'statusCode' => $parsedReq['statusCode'],
        'ReasonPhrase' => 'Bad Request',
        'error' => $parsedReq['error'],
    ], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$domain_name = $parsedReq['domainName'];
$to = $parsedReq['to'];
$contentType = $parsedReq['contentType'];
$body = $parsedReq['body'];
$dedupeID = $parsedReq['dedupeID'] ?? uuid();
$extensionUUID = $parsedReq['extensionUUID'];

// ── Shared: look up phone number + domain UUID from extensionUUID (original query) ──
$sql = "SELECT webtexting_destinations.phone_number, v_domains.domain_uuid FROM webtexting_destinations, v_domains, v_extensions WHERE v_domains.domain_name = :domain_name AND v_domains.domain_uuid = v_extensions.domain_uuid AND v_extensions.extension_uuid = :extensionUUID AND webtexting_destinations.extension_uuid = v_extensions.extension_uuid";
$parameters['domain_name'] = $domain_name;
$parameters['extensionUUID'] = $extensionUUID;
$db = new database;
$destination = $db->select($sql, $parameters, 'row');
if (!$destination) {
    error_log("outbound-hook: no configured destination for ".$extensionUUID."@".$domain_name);
    http_response_code(404);
    echo json_encode([
        'delivered' => false,
        'statusCode' => 404,
        'ReasonPhrase' => 'Not Found',
        'error' => 'This extension does not have a texting number configured.',
    ], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}
unset($parameters);
$from = $destination['phone_number'];
$domainUUID = $destination['domain_uuid'];
// error_log("sending outbound message from $from ($extension@$domain_name) to $to: $body");

$provider = "accelerate-networks"; // TODO: make this customizable

require __DIR__."/providers/".$provider.".php";

$message_uuid = $dedupeID;

// Unwrap CPIM envelope by inner content type. Post-Fix-2f, Linphone wraps ALL
// outbound messages in CPIM — SMS, IMDN, typing indicators, and MMS alike.
// Dispatch on the inner type so the existing per-type cases still work.
if ($contentType === 'message/cpim') {
    $cpim = CPIM::fromString($body);
    $innerContentType = $cpim->getHeader('content-type');

    // Drop notifications that have no carrier-side equivalent
    if ($innerContentType && (
        stripos($innerContentType, 'message/imdn') !== false ||
        stripos($innerContentType, 'application/im-iscomposing') !== false
    )) {
        error_log("outbound-hook: dropping CPIM-wrapped ".$innerContentType);
        http_response_code(200);
        die();
    }

    // Unwrap text/plain so the existing text/plain case handles carrier SMS dispatch
    if ($innerContentType && stripos($innerContentType, 'text/plain') !== false) {
        $body = $cpim->body;
        $contentType = 'text/plain';
    }

    // Otherwise (file-transfer XML): fall through to the message/cpim case
}

switch($contentType) {
case "text/plain":
    if ($to === null || $to === '') {
        http_response_code(400);
        echo json_encode([
            'delivered' => false,
            'statusCode' => 400,
            'ReasonPhrase' => 'Bad Request',
            'error' => 'Invalid destination phone number.',
        ], JSON_INVALID_UTF8_SUBSTITUTE);
        die();
    }
    $message_uuid = Messages::OutgoingSMS($extensionUUID, $domainUUID, $from, $to, $body, $message_uuid);
    if(!$message_uuid){
        error_log("failed to write outgoing SMS message record to database for $from to $to");
        http_response_code(500);
        echo json_encode([
            'delivered' => false,
            'statusCode' => 500,
            'ReasonPhrase' => 'Internal Server Error',
            'error' => 'Failed to save outgoing message.',
        ], JSON_INVALID_UTF8_SUBSTITUTE);
        die();
    }
    $result = OutboundDeliveryHelper::normalizeProviderResult(outgoing_sms($from, $to, $body));
    Messages::UpdateStatus($message_uuid, $result['ok'], $domainUUID);
    $payload = [
        'id' => $message_uuid,
        'key' => $to,
        'delivered' => $result['ok'],
        'statusCode' => $result['statusCode'],
        'ReasonPhrase' => $result['ReasonPhrase'],
        'timestamp' => $result['timestamp'],
    ];
    if (!$result['ok']) {
        $payload['error'] = $result['error'];
        error_log("outbound-hook: outgoing SMS failed from {$from} to {$to} (HTTP {$result['statusCode']}): " . ($result['rawError'] ?: $result['error']));
        http_response_code(OutboundDeliveryHelper::httpStatusForFailure($result['statusCode']));
    }
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    break;
case "message/cpim":
    $cpim = CPIM::fromString($body);
    $groupUUID = $cpim->getHeader('Group-UUID');
    if ($groupUUID) {
        $to = Messages::findRecipients($domainUUID, $extensionUUID, $from, $groupUUID);
        if ($to == null) {
            error_log("dropping message for unknown group: domain_uuid=".$domainUUID." extension_uuid=".$extensionUUID." group_uuid=".$groupUUID."\n");
            http_response_code(404);
            echo json_encode([
                'delivered' => false,
                'statusCode' => 404,
                'ReasonPhrase' => 'Not Found',
                'error' => 'Group conversation not found.',
            ], JSON_INVALID_UTF8_SUBSTITUTE);
            die();
        }
        $threadKey = $groupUUID;
        error_log("sending to: ".$to."\n");
    } else {
        if ($to === null || $to === '') {
            http_response_code(400);
            echo json_encode([
                'delivered' => false,
                'statusCode' => 400,
                'ReasonPhrase' => 'Bad Request',
                'error' => 'Invalid destination phone number.',
            ], JSON_INVALID_UTF8_SUBSTITUTE);
            die();
        }
        $threadKey = $to;
    }
    $message_uuid = Messages::OutgoingMMS($extensionUUID, $domainUUID, $from, $to, $cpim, $message_uuid, $groupUUID);
    if(!$message_uuid){
        error_log("failed to write outgoing MMS message record to database for $from to $to");
        http_response_code(500);
        echo json_encode([
            'delivered' => false,
            'statusCode' => 500,
            'ReasonPhrase' => 'Internal Server Error',
            'error' => 'Failed to save outgoing MMS message.',
        ], JSON_INVALID_UTF8_SUBSTITUTE);
        die();
    }
    $result = OutboundDeliveryHelper::normalizeProviderResult(outgoing_mms($from, $to, array($cpim->fileURL)));
    Messages::UpdateStatus($message_uuid, $result['ok'], $domainUUID);
    $payload = [
        'id' => $message_uuid,
        'key' => $threadKey,
        'delivered' => $result['ok'],
        'statusCode' => $result['statusCode'],
        'ReasonPhrase' => $result['ReasonPhrase'],
        'timestamp' => $result['timestamp'],
    ];
    if (!$result['ok']) {
        $payload['error'] = $result['error'];
        error_log("outbound-hook: outgoing MMS failed from {$from} to {$to} (HTTP {$result['statusCode']}): " . ($result['rawError'] ?: $result['error']));
        http_response_code(OutboundDeliveryHelper::httpStatusForFailure($result['statusCode']));
    }
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    break;
default:
    error_log("received an outbound message of unknown type: ".$contentType);
    http_response_code(415);
    echo json_encode([
        'delivered' => false,
        'statusCode' => 415,
        'ReasonPhrase' => 'Unsupported Media Type',
        'error' => 'Unsupported message content type.',
    ], JSON_INVALID_UTF8_SUBSTITUTE);
    break;
}
