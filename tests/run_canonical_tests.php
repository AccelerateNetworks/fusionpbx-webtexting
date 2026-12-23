<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Canonical.php';
require_once __DIR__ . '/../src/AccelerateNetworks.php';
require_once __DIR__ . '/../src/MessageSearchHelper.php';
require_once __DIR__ . '/../src/ThreadLifecycleHelper.php';
require_once __DIR__ . '/../src/EmailReplyHelper.php';
require_once __DIR__ . '/../src/UploadHelper.php';

$raw = file_get_contents(__DIR__ . '/vectors/numbers.json');
if ($raw === false) {
    fwrite(STDERR, "FAIL: could not read tests/vectors/numbers.json\n");
    exit(1);
}
$data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

$failures = 0;
$passed = 0;

$assertSame = static function (mixed $expected, mixed $actual, string $label) use (&$failures, &$passed): void {
    if ($expected !== $actual) {
        fwrite(
            STDERR,
            sprintf("FAIL [%s]: expected %s, got %s\n", $label, var_export($expected, true), var_export($actual, true))
        );
        $failures++;
    } else {
        $passed++;
    }
};

foreach ($data['wire_canonicalization'] as $case) {
    $assertSame(
        $case['expected'],
        Canonical::wire($case['input']),
        sprintf('vector %s (%s)', $case['input'], $case['note'])
    );
}

$assertSame(null, Canonical::wire(null), 'null input');
$assertSame(null, Canonical::wire(['2068588757']), 'array input safely returns null');
$assertSame('12068588757', Canonical::wire(2068588757), 'integer input canonicalized');
$assertSame('', Canonical::wire(''), 'empty input');
$assertSame('12068588757', Canonical::wire("\u{00A0}206-858-8757\u{00A0}"), 'NBSP trimmed');
$assertSame('12068588757', Canonical::wire('2068588757%20'), 'URL-encoded space trimmed');
$assertSame('206+8588757', Canonical::wire('206+8588757'), 'mid-string plus preserved');
$assertSame([], Canonical::wireList(null), 'wireList null');
$assertSame([], Canonical::wireList(''), 'wireList empty string');
$assertSame([], Canonical::wireList([]), 'wireList empty array');
$assertSame(
    ['12068588757', '14253338358', '22395'],
    Canonical::wireList(['(206) 858-8757', '+1 425-333-8358', '22395']),
    'wireList array'
);

// #14: Admin inbound routing status evaluation tests
$expectedUrl = 'https://pbx.example.com/app/webtexting/inbound-hook.php?provider=accelerate-networks';
$expectedSecret = 'secret-token-123';

$okRouting = (object) [
    'callbackUrl' => $expectedUrl,
    'clientSecret' => $expectedSecret,
    'asDialed' => '12068588757',
    'registeredUpstream' => true,
    'upstreamStatusDescription' => 'Active',
];
$evalOk = AccelerateNetworks::EvaluateInboundRoutingStatus($okRouting, '12068588757', $expectedUrl, $expectedSecret);
$assertSame(true, $evalOk['ok'], '#14 fully routed status ok');
$assertSame('positive', $evalOk['bannerMood'], '#14 fully routed mood positive');
$assertSame([], $evalOk['problems'], '#14 fully routed zero problems');

$pendingRouting = (object) [
    'callbackUrl' => $expectedUrl,
    'clientSecret' => $expectedSecret,
    'asDialed' => '12068588757',
    'registeredUpstream' => false,
    'upstreamStatusDescription' => 'Order in progress',
];
$evalPending = AccelerateNetworks::EvaluateInboundRoutingStatus($pendingRouting, '12068588757', $expectedUrl, $expectedSecret);
$assertSame(false, $evalPending['ok'], '#14 pending upstream not ok');
$assertSame(true, $evalPending['pendingProvisioning'], '#14 pending flag true');
$assertSame('negative', $evalPending['bannerMood'], '#14 pending mood negative');
$assertSame(true, str_contains($evalPending['bannerMessage'], 'pending provisioning'), '#14 pending banner copy');

$badUrlRouting = (object) [
    'callbackUrl' => 'https://wrong.example.com/hook',
    'clientSecret' => 'wrong-secret',
    'asDialed' => '2068588757',
    'registeredUpstream' => true,
];
$evalBad = AccelerateNetworks::EvaluateInboundRoutingStatus($badUrlRouting, '12068588757', $expectedUrl, $expectedSecret);
$assertSame(false, $evalBad['ok'], '#14 mismatched config not ok');
$assertSame('negative', $evalBad['bannerMood'], '#14 mismatched config mood negative');
$assertSame(3, count($evalBad['problems']), '#14 reports all 3 config mismatches');

$evalNull = AccelerateNetworks::EvaluateInboundRoutingStatus(null, '12068588757', $expectedUrl, $expectedSecret);
$assertSame(false, $evalNull['ok'], '#14 null carrier response not ok');
$assertSame('negative', $evalNull['bannerMood'], '#14 null carrier response mood negative');

// #14 Fable MF5: unset expected secret must NEVER pass via hash_equals('', '')
$emptySecretRouting = (object) [
    'callbackUrl' => $expectedUrl,
    'clientSecret' => '',
    'asDialed' => '12068588757',
    'registeredUpstream' => true,
];
$evalEmptySecret = AccelerateNetworks::EvaluateInboundRoutingStatus($emptySecretRouting, '12068588757', $expectedUrl, '');
$assertSame(false, $evalEmptySecret['ok'], '#14 unset inbound token rejected');
$assertSame('negative', $evalEmptySecret['bannerMood'], '#14 unset inbound token negative mood');

// #14 Fable MF6: pending provisioning must NOT hide simultaneous URL/secret mismatches
$pendingAndBadUrl = (object) [
    'callbackUrl' => 'https://wrong.example.com/hook',
    'clientSecret' => $expectedSecret,
    'asDialed' => '12068588757',
    'registeredUpstream' => false,
    'upstreamStatusDescription' => 'Order queued',
];
$evalPendingAndBad = AccelerateNetworks::EvaluateInboundRoutingStatus($pendingAndBadUrl, '12068588757', $expectedUrl, $expectedSecret);
$assertSame(false, $evalPendingAndBad['ok'], '#14 pending + bad url not ok');
$assertSame(true, str_contains($evalPendingAndBad['bannerMessage'], 'pending provisioning'), '#14 pending + bad url mentions pending');
$assertSame(true, str_contains($evalPendingAndBad['bannerMessage'], 'Webhook URL mismatch'), '#14 pending + bad url also surfaces URL mismatch');

// #67 Fable MF3 & MF4: LIKE escaping, multi-paragraph CPIM parsing, file-transfer skipping, and SQL cap hasMore
$assertSame('%100!% foo!_bar!!%', MessageSearchHelper::escapeLikePattern('100% foo_bar!'), '#67 escapeLikePattern escapes !, %, _');

$multiParaCpim = "From: <sip:12065551212@pbx>\r\nTo: <sip:12065550100@pbx>\r\n\r\nContent-Type: text/plain\r\n\r\nFirst paragraph about invoice\r\n\r\nSecond paragraph closing";
$parsedMulti = CPIM::fromString($multiParaCpim);
$assertSame(null, $parsedMulti->fileURL, '#67 multi-paragraph CPIM has null fileURL');
$assertSame("First paragraph about invoice\n\nSecond paragraph closing", $parsedMulti->body, '#67 multi-paragraph CPIM preserves all paragraphs');

$fileTransferCpim = "From: <sip:12065551212@pbx>\r\n\r\nContent-Type: application/vnd.gsma.rcs-ft-http+xml\r\n\r\n<?xml version=\"1.0\"?><file xmlns=\"urn:gsma:params:xml:ns:rcs:rcs:fthttp\"><file-info type=\"file\"><file-name>invoice.png</file-name><content-type>image/png</content-type><data url=\"https://s3.example.com/invoice.png\"/></file-info></file>";
$headerOnlyCpim = "From: <sip:12065551212@pbx>\r\nGroup-UUID: invoice-header\r\n\r\nContent-Type: text/plain\r\n\r\nHello world";

$filtered = MessageSearchHelper::filterRows([
    ['message_uuid' => 'm1', 'content_type' => 'message/cpim', 'direction' => 'incoming', 'from_number' => '12065551212', 'to_number' => '12065550100', 'group_uuid' => 'g1', 'start_stamp' => '2026-12-12 10:00:00', 'message' => $multiParaCpim],
    ['message_uuid' => 'm2', 'content_type' => 'message/cpim', 'direction' => 'incoming', 'from_number' => '12065551212', 'to_number' => '12065550100', 'group_uuid' => 'g1', 'start_stamp' => '2026-12-12 09:00:00', 'message' => $fileTransferCpim],
    ['message_uuid' => 'm3', 'content_type' => 'message/cpim', 'direction' => 'incoming', 'from_number' => '12065551212', 'to_number' => '12065550100', 'group_uuid' => 'g1', 'start_stamp' => '2026-12-12 08:00:00', 'message' => $headerOnlyCpim],
], 'invoice', 50, 3);
$assertSame(1, count($filtered['messages']), '#67 filterRows keeps multi-paragraph inline CPIM and drops file-transfer + header-only');
$assertSame('m1', $filtered['messages'][0]['message_uuid'], '#67 filterRows kept m1');
$assertSame(true, $filtered['hasMore'], '#67 filterRows sets hasMore when SQL cap reached even after post-filtering');

// #92/#59 ThreadLifecycleHelper: view normalization, actions, visibility SQL, and target scope resolution
$assertSame('active', ThreadLifecycleHelper::normalizeView(null), '#59 null view defaults to active');
$assertSame('active', ThreadLifecycleHelper::normalizeView('garbage'), '#59 unknown view defaults to active');
$assertSame('archived', ThreadLifecycleHelper::normalizeView('ARCHIVED'), '#59 ARCHIVED normalizes to archived');

$assertSame('archive', ThreadLifecycleHelper::validateAction('Archive'), '#59 validateAction archive');
$assertSame('unarchive', ThreadLifecycleHelper::validateAction('unarchive'), '#59 validateAction unarchive');
$assertSame('delete', ThreadLifecycleHelper::validateAction('DELETE'), '#92 validateAction delete');
$assertSame(null, ThreadLifecycleHelper::validateAction('drop'), '#92 invalid action rejected');
$assertSame(null, ThreadLifecycleHelper::validateAction(null), '#92 null action rejected');

$activeSql = ThreadLifecycleHelper::buildVisibilityWhereSql('active', 'webtexting_threads');
$assertSame(
    '(webtexting_threads.deleted_at IS NULL OR webtexting_threads.last_message > webtexting_threads.deleted_at) AND webtexting_threads.archived_at IS NULL',
    $activeSql,
    '#59/#92 active visibility SQL hides deleted and archived threads'
);
$archivedSql = ThreadLifecycleHelper::buildVisibilityWhereSql('archived', 'webtexting_threads');
$assertSame(
    '(webtexting_threads.deleted_at IS NULL OR webtexting_threads.last_message > webtexting_threads.deleted_at) AND webtexting_threads.archived_at IS NOT NULL',
    $archivedSql,
    '#59/#92 archived visibility SQL hides deleted and selects archived threads'
);

$validUuid = '11111111-2222-3333-4444-555555555555';
$groupUuid = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
$assertSame(['thread_uuid' => $validUuid], ThreadLifecycleHelper::resolveTargetScopes(['thread_uuid' => $validUuid]), '#92 thread_uuid target');
$assertSame(
    ['thread_uuid' => $validUuid, 'remote_number' => '12068588757'],
    ThreadLifecycleHelper::resolveTargetScopes(['thread_uuid' => $validUuid, 'remote_number' => '(206) 858-8757']),
    '#92 MF1 combines thread_uuid and remote_number so server ANDs both'
);
$assertSame(
    ['thread_uuid' => $validUuid, 'group_uuid' => $groupUuid],
    ThreadLifecycleHelper::resolveTargetScopes(['thread_uuid' => $validUuid, 'group_uuid' => $groupUuid]),
    '#92 MF1 combines thread_uuid and group_uuid so server ANDs both'
);
$assertSame(null, ThreadLifecycleHelper::resolveTargetScopes(['thread_uuid' => 'not-a-uuid']), '#92 malformed thread_uuid rejected');
$assertSame(null, ThreadLifecycleHelper::resolveTargetScopes(['group_uuid' => $groupUuid, 'remote_number' => '12068588757']), '#92 conflicting group_uuid + remote_number rejected');
$assertSame(['group_uuid' => $validUuid], ThreadLifecycleHelper::resolveTargetScopes(['group_uuid' => $validUuid]), '#92 group_uuid target');
$assertSame(['remote_number' => '12068588757'], ThreadLifecycleHelper::resolveTargetScopes(['remote_number' => '(206) 858-8757']), '#92 remote_number canonicalized');
$assertSame(null, ThreadLifecycleHelper::resolveTargetScopes([]), '#92 empty scope rejected');

// #69 EmailReplyHelper: constant-time secret check, canonicalization, aliases, UUID, delivered, and length cap
$assertSame(true, EmailReplyHelper::verifyClientSecret('s3cr3t', 's3cr3t'), '#69 matching secret passes');
$assertSame(false, EmailReplyHelper::verifyClientSecret('s3cr3t', 'wrong'), '#69 wrong secret rejected');
$assertSame(false, EmailReplyHelper::verifyClientSecret('s3cr3t', true), '#69 boolean true secret rejected');
$assertSame(false, EmailReplyHelper::verifyClientSecret('', ''), '#69 empty expected secret rejected');

$erValid = EmailReplyHelper::validatePayload([
    'From' => '+1 (206) 555-0100',
    'To' => '(425) 555-0199',
    'Content' => "  Thanks, we'll call right back!  ",
    'MessageUUID' => 'AAAAAAAA-BBBB-CCCC-DDDD-EEEEEEEEEEEE',
]);
$assertSame(true, $erValid['ok'], '#69 valid payload passes');
$assertSame('12065550100', $erValid['from'], '#69 From canonicalized');
$assertSame('14255550199', $erValid['to'], '#69 To canonicalized');
$assertSame("Thanks, we'll call right back!", $erValid['content'], '#69 Content trimmed');
$assertSame('aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee', $erValid['messageUUID'], '#69 MessageUUID lowercased');
$assertSame(true, $erValid['delivered'], '#69 Delivered defaults to true');

$erAlias = EmailReplyHelper::validatePayload([
    'MSISDN' => '12065550100',
    'To' => '14255550199',
    'Message' => 'Reply via MSISDN/Message aliases',
    'Id' => '11111111-2222-3333-4444-555555555555',
    'Delivered' => false,
]);
$assertSame(true, $erAlias['ok'], '#69 MSISDN + Message + Id aliases supported');
$assertSame('11111111-2222-3333-4444-555555555555', $erAlias['messageUUID'], '#69 Id alias populates messageUUID');
$assertSame(false, $erAlias['delivered'], '#69 explicit Delivered=false preserved');

$erNoUuid = EmailReplyHelper::validatePayload([
    'From' => '12065550100',
    'To' => ' 67890 ',
    'Content' => 'Shortcode reply',
]);
$assertSame(true, $erNoUuid['ok'], '#69 shortcode To trimmed and accepted');
$assertSame('67890', $erNoUuid['to'], '#69 shortcode To preserved');
$assertSame(null, $erNoUuid['messageUUID'], '#69 omitted MessageUUID/Id returns null');

$erBadTo = EmailReplyHelper::validatePayload([
    'From' => '12065550100',
    'To' => 'hello-world',
    'Content' => 'Hi',
]);
$assertSame(false, $erBadTo['ok'], '#69 non-numeric To rejected');

$erNulByte = EmailReplyHelper::validatePayload([
    'From' => '12065550100',
    'To' => '14255550199',
    'Content' => "Hi\0there",
]);
$assertSame(false, $erNulByte['ok'], '#69 NUL byte in Content rejected with 400');

$erBadUuid = EmailReplyHelper::validatePayload([
    'From' => '12065550100',
    'To' => '14255550199',
    'Content' => 'Hi',
    'MessageUUID' => 'not-a-uuid',
]);
$assertSame(false, $erBadUuid['ok'], '#69 malformed MessageUUID rejected');

$erEmptyBody = EmailReplyHelper::validatePayload([
    'From' => '12065550100',
    'To' => '14255550199',
    'Content' => "   \n\t  ",
]);
$assertSame(false, $erEmptyBody['ok'], '#69 whitespace-only Content rejected');

$erTooLong = EmailReplyHelper::validatePayload([
    'From' => '12065550100',
    'To' => '14255550199',
    'Content' => str_repeat('a', EmailReplyHelper::MAX_CONTENT_LEN + 1),
]);
$assertSame(false, $erTooLong['ok'], '#69 oversized Content rejected');

// ---- #61 UploadHelper filename & MIME Content-Type sanitization ----
$assertSame('x.vcf', UploadHelper::sanitizeFilename('../../x.vcf'), '#61 unix path traversal stripped');
$assertSame('b.vcf', UploadHelper::sanitizeFilename('a\\b.vcf'), '#61 windows backslash traversal stripped');
$assertSame('my_card_1_.vcf', UploadHelper::sanitizeFilename('  my card (1).vcf  '), '#61 spaces and parens collapsed cleanly');
$assertSame('Jos_N_ez.vcf', UploadHelper::sanitizeFilename('José Núñez.vcf'), '#61 non-ASCII characters sanitized safely');
$assertSame('attachment.bin', UploadHelper::sanitizeFilename('..', 'attachment.bin'), '#61 dot-dot falls back');
$assertSame('attachment.bin', UploadHelper::sanitizeFilename('.', 'attachment.bin'), '#61 single dot falls back');
$assertSame('attachment.bin', UploadHelper::sanitizeFilename('   ', 'attachment.bin'), '#61 empty falls back');
$assertSame('file.bin', UploadHelper::sanitizeFilename('...___...'), '#61 only dots/underscores falls back');
$longName = str_repeat('a', 250) . '.vcf';
$assertSame(UploadHelper::MAX_FILENAME_LENGTH, strlen(UploadHelper::sanitizeFilename($longName)), '#61 filename capped at 200 bytes');

$assertSame('text/vcard; charset=utf-8', UploadHelper::normalizeContentType('Text/VCard; charset=UTF-8'), '#61 vCard MIME normalized');
$assertSame('image/jpeg', UploadHelper::normalizeContentType('image/jpeg'), '#61 image/jpeg accepted');
$assertSame(null, UploadHelper::normalizeContentType("text/vcard\r\nX-Injected: 1"), '#61 CRLF injection rejected');
$assertSame(null, UploadHelper::normalizeContentType("text/vcard\0"), '#61 NUL byte rejected');
$assertSame(null, UploadHelper::normalizeContentType('not-a-mime'), '#61 malformed MIME rejected');
$assertSame(null, UploadHelper::normalizeContentType(''), '#61 empty MIME returns null');
$assertSame(null, UploadHelper::normalizeContentType(12345), '#61 non-string MIME returns null');

if ($failures > 0) {
    fwrite(STDERR, sprintf("FAILED: %d failures, %d passed\n", $failures, $passed));
    exit(1);
}

echo sprintf("OK: %d Canonical + AdminRouting + MessageSearch + ThreadLifecycle + EmailReply + UploadHelper assertions passed (PHP %s)\n", $passed, PHP_VERSION);
