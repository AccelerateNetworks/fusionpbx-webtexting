<?php
require_once "root.php";
require_once "resources/require.php";
require_once __DIR__ . "/../vendor/autoload.php";
// credentials come from WebtextingSecrets (memory only); they are no longer copied into the session
require_once __DIR__ . '/../src/Canonical.php';
require_once __DIR__ . '/../src/WebtextingSecrets.php';
require_once __DIR__ . '/../src/OutboundDeliveryHelper.php';
require_once __DIR__ . '/../src/KeywordAutoResponder.php';
function incoming()
{
    header("Content-Type: application/json");
    if ($_SERVER['REQUEST_METHOD'] != "POST") {
        http_response_code(405);
        echo json_encode(array("error" => "method not allowed"));
        die();
    }
    $body = json_decode(file_get_contents('php://input'));

    // $body has:
    // * ClientSecret
    // * From
    // * To
    // * Content
    // * MessageType
    // * AdditionalRecipients
    // * MediaURLs

    // strict comparison: the loose != accepted a JSON true as the secret
    $expected = WebtextingSecrets::get('acceleratenetworks_inbound_token');
    $given = $body->{'ClientSecret'} ?? null;
    if ($expected === '' || !is_string($given) || !hash_equals($expected, $given)) {
        http_response_code(401);
        echo json_encode(array("error" => "invalid client_secret"));
        die();
    }

    $from = Canonical::wire($body->{'From'} ?? null);
    $to = Canonical::wire($body->{'To'} ?? null);

    $success = false;
    if ($body->{'MessageType'} == "0") {
        $success = Messages::IncomingSMS($from, $to, $body->{'Content'});
    } else {
        // `Content` is a comma-separated filename list aligned with `MediaURLs` by index
        // (e.g. "part-003.txt,part-002.mp4,part-001.SMIL,"). Usually has a trailing comma.
        $filenames = array_values(array_filter(
            array_map('trim', explode(',', $body->{'Content'} ?? '')),
            fn($f) => $f !== ''
        ));
        $additionalRecipients = Canonical::wireList($body->{'AdditionalRecipients'} ?? null);
        $success = Messages::IncomingMMS($from, $to, $body->{'MediaURLs'}, $filenames, $additionalRecipients);
    }

    if ($success) {
        echo json_encode(array("success" => true));
    } else {
        http_response_code(500);
        echo json_encode(array("error" => "failed send, please retry later"));
    }
}

function outgoing_sms(string $from, string $to, string $body)
{
    return _send(["to" => $to, "msisdn" => $from, "message" => $body]);
}

function outgoing_mms(string $from, string $to, array $attachments)
{
    return _send(["to" => $to, "msisdn" => $from, "mediaURLs" => $attachments]);
}

function _send(array $body)
{
    $sourceUrl = "https://sms.callpipe.com/message/send";
    try {
        AccelerateNetworks::ValidateAccessToken();
        $client = new GuzzleHttp\Client([
            'timeout' => 15,
            'connect_timeout' => 5,
        ]);
        $res = $client->request(
            'POST',
            $sourceUrl,
            [
                'headers' => [
                    'Authorization' => "Bearer " . AccelerateNetworks::AccessToken(),
                ],
                'http_errors' => false,
                'json' => $body,
            ],
        );
        $statusCode = $res->getStatusCode();
        $reasonPhrase = $res->getReasonPhrase();
        $responseBody = [
            'statusCode' => $statusCode,
            'ReasonPhrase' => $reasonPhrase,
            'sourceURL' => $sourceUrl,
            'timestamp' => date("c"),
        ];
        if ($statusCode < 200 || $statusCode >= 300) {
            $upstreamError = OutboundDeliveryHelper::extractUpstreamError((string)$res->getBody());
            if ($upstreamError !== '') {
                $responseBody['error'] = $upstreamError;
            }
            error_log("accelerate-networks _send failed: HTTP {$statusCode} {$reasonPhrase}" . ($upstreamError !== '' ? " ({$upstreamError})" : ''));
        }
        return json_encode($responseBody);
    } catch (\Throwable $e) {
        error_log("accelerate-networks _send exception: " . $e->getMessage());
        return json_encode([
            'statusCode' => 504,
            'ReasonPhrase' => 'Gateway Timeout',
            'error' => 'Could not reach the messaging gateway. Please try again.',
            'sourceURL' => $sourceUrl,
            'timestamp' => date("c"),
        ]);
    }
}