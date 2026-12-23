<?php
/**
 * Webhook endpoint for recording outbound SMS replies sent via sms.callpipe.com's
 * email gateway into `webtexting_messages` and `webtexting_threads` (#69).
 *
 * Security:
 *  - POST-only, Content-Type: application/json
 *  - Constant-time ClientSecret check against `acceleratenetworks_inbound_token`
 *    via WebtextingSecrets (memory-only, same trust model as providers/accelerate-networks.php)
 *
 * Note: This endpoint records the sent message in the database so Web Texting shows the
 * complete conversation and future Linphone backfill (#106) can sync it. It intentionally
 * does NOT dispatch an incoming SIP MESSAGE to Linphone (which would misattribute an
 * outgoing reply as an incoming message from the remote party).
 */
$no_session = true;
require_once "root.php";
require_once "resources/require.php";
require_once __DIR__ . "/vendor/autoload.php";
require_once __DIR__ . "/src/Canonical.php";
require_once __DIR__ . "/src/WebtextingSecrets.php";
require_once __DIR__ . "/src/EmailReplyHelper.php";

header("Content-Type: application/json");

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(["error" => "method not allowed; use POST"], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
if ($contentType === '' || strpos($contentType, 'application/json') === false) {
    http_response_code(415);
    echo json_encode(["error" => "Content-Type must be application/json"], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$rawBody = file_get_contents('php://input');
$payload = is_string($rawBody) && $rawBody !== '' ? json_decode($rawBody, true) : null;
if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(["error" => "invalid JSON body"], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$expectedSecret = WebtextingSecrets::get('acceleratenetworks_inbound_token');
if (!EmailReplyHelper::verifyClientSecret($expectedSecret, $payload['ClientSecret'] ?? null)) {
    http_response_code(401);
    echo json_encode(["error" => "invalid client_secret"], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$validated = EmailReplyHelper::validatePayload($payload);
if (!$validated['ok']) {
    http_response_code(400);
    echo json_encode(["error" => $validated['error']], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$from = $validated['from'];
$to = $validated['to'];
$content = $validated['content'];
$delivered = $validated['delivered'];
$callerProvidedUuid = $validated['messageUUID'] !== null;
$messageUUID = $validated['messageUUID'] ?? uuid();

$source = LocalNumber::Get($from);
if ($source === null) {
    http_response_code(404);
    echo json_encode(["error" => "no SMS destination found for From number"], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

$db = new database;
$inTx = false;
$duplicate = false;

try {
    if ($db->execute("BEGIN") === false) {
        throw new Exception($db->message['message'] ?? 'failed to begin transaction');
    }
    $inTx = true;

    $insertSql = "INSERT INTO webtexting_messages
                  (message_uuid, extension_uuid, domain_uuid, start_stamp, from_number, to_number, group_uuid, message, content_type, direction, delivered)
                  VALUES (:message_uuid, :extension_uuid, :domain_uuid, NOW(), :from_number, :to_number, NULL, :message, 'text/plain', 'outgoing', :delivered::boolean)
                  ON CONFLICT (message_uuid) DO NOTHING
                  RETURNING message_uuid";
    $insertRow = $db->select($insertSql, [
        'message_uuid' => $messageUUID,
        'extension_uuid' => $source->extensionUUID,
        'domain_uuid' => $source->domainUUID,
        'from_number' => $from,
        'to_number' => $to,
        'message' => $content,
        'delivered' => $delivered ? 'true' : 'false',
    ], 'row');

    $dbCode = isset($db->message['code']) ? (string) $db->message['code'] : '';
    if ($insertRow === false && $dbCode !== '' && $dbCode !== '200') {
        throw new Exception($db->message['message'] ?? 'failed to insert email reply');
    }

    if (!is_array($insertRow) || empty($insertRow['message_uuid'])) {
        // ON CONFLICT hit: verify the existing row belongs to this tenant AND matches
        // outgoing direction + endpoints (preventing cross-tenant leaks or mismatched UUID reuse).
        if ($callerProvidedUuid) {
            $existing = $db->select(
                "SELECT message_uuid FROM webtexting_messages
                 WHERE message_uuid = :message_uuid
                   AND domain_uuid = :domain_uuid
                   AND extension_uuid = :extension_uuid
                   AND direction = 'outgoing'
                   AND from_number = :from_number
                   AND to_number = :to_number
                 LIMIT 1",
                [
                    'message_uuid' => $messageUUID,
                    'domain_uuid' => $source->domainUUID,
                    'extension_uuid' => $source->extensionUUID,
                    'from_number' => $from,
                    'to_number' => $to,
                ],
                'row'
            );
            $existCode = isset($db->message['code']) ? (string) $db->message['code'] : '';
            if ($existing === false && $existCode !== '' && $existCode !== '200') {
                throw new Exception($db->message['message'] ?? 'failed to verify existing message_uuid');
            }
            if (!is_array($existing) || empty($existing['message_uuid'])) {
                if ($inTx) {
                    $db->execute("ROLLBACK");
                    $inTx = false;
                }
                http_response_code(409);
                echo json_encode(["error" => "message_uuid conflict"], JSON_INVALID_UTF8_SUBSTITUTE);
                die();
            }
            $duplicate = true;
        } else {
            throw new Exception('generated message_uuid unexpectedly collided');
        }
    } else {
        // Serialize concurrent 1:1 thread upserts for the same (domain, local, remote) tuple
        $lockKey = $source->domainUUID . '|' . $from . '|' . $to;
        $db->execute("SELECT pg_advisory_xact_lock(hashtext(:lock_key))", ['lock_key' => $lockKey]);

        // Bump or create the 1:1 thread row (and auto-unarchive on new outbound activity)
        $threadParams = [
            'domain_uuid' => $source->domainUUID,
            'remote_number' => $to,
            'local_number' => $from,
        ];
        $updateThreadSql = "UPDATE webtexting_threads
                            SET last_message = NOW(), archived_at = NULL
                            WHERE domain_uuid = :domain_uuid
                              AND remote_number = :remote_number
                              AND local_number = :local_number
                              AND group_uuid IS NULL
                            RETURNING thread_uuid";
        $thread = $db->select($updateThreadSql, $threadParams, 'row');
        $threadCode = isset($db->message['code']) ? (string) $db->message['code'] : '';
        if (!$thread && $threadCode !== '' && $threadCode !== '200') {
            throw new Exception($db->message['message'] ?? 'failed to update webtexting_threads');
        }
        if (!$thread) {
            $insertThreadSql = "INSERT INTO webtexting_threads (domain_uuid, remote_number, local_number, last_message)
                                VALUES (:domain_uuid, :remote_number, :local_number, NOW())";
            if ($db->execute($insertThreadSql, $threadParams) === false) {
                throw new Exception($db->message['message'] ?? 'failed to insert webtexting_threads');
            }
        }
    }

    if ($db->execute("COMMIT") === false) {
        throw new Exception($db->message['message'] ?? 'failed to commit transaction');
    }
    $inTx = false;
} catch (Throwable $e) {
    if ($inTx) {
        $db->execute("ROLLBACK");
    }
    error_log("webtexting email-reply-hook.php error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(["error" => "failed to save email reply"], JSON_INVALID_UTF8_SUBSTITUTE);
    die();
}

echo json_encode([
    "ok" => true,
    "duplicate" => $duplicate,
    "messageUUID" => $messageUUID,
    "from" => $from,
    "to" => $to,
    "extensionUUID" => $source->extensionUUID,
], JSON_INVALID_UTF8_SUBSTITUTE);
