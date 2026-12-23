<?php
require_once "root.php";
require_once "resources/require.php";
require_once __DIR__ . "/../vendor/autoload.php";
// credentials come from WebtextingSecrets (memory only); they are no longer copied into the session
require_once __DIR__ . '/../src/Canonical.php';
require_once __DIR__ . '/../src/WebtextingSecrets.php';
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
    AccelerateNetworks::ValidateAccessToken();
    $client = new GuzzleHttp\Client();
    $res = $client->request(
        'POST',
        "https://sms.callpipe.com/message/send",
        [
            'headers' => [
                'Authorization' => "Bearer " . AccelerateNetworks::AccessToken(),
            ],
            'http_errors' => false,
            'json' => $body,
        ],
    );
    if ($res->getStatusCode() == 200) {
        //everything's fine do nothing.
        $responseBody['statusCode'] = $res->getStatusCode();
        $responseBody['ReasonPhrase'] = $res->getReasonPhrase();
        $responseBody['sourceURL'] = "https://sms.callpipe.com/message/send";
        $responseBody['timestamp'] = date("c");
        return json_encode($responseBody);
    } else {
        error_log("got " . $res->getStatusCode() . " " . $res->getReasonPhrase() . "\n");
        $responseBody['statusCode'] = $res->getStatusCode();
        $responseBody['ReasonPhrase'] = $res->getReasonPhrase();
        $responseBody['sourceURL'] = "https://sms.callpipe.com/message/send";
        $responseBody['timestamp'] = date("c");
        error_log("response body: " . print_r($responseBody, true) . "\n");
        echo (json_encode($responseBody));
        return json_encode($responseBody);
    }
}