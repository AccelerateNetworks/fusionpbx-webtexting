<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Canonical.php';
require_once __DIR__ . '/../src/AccelerateNetworks.php';
require_once __DIR__ . '/../src/MessageSearchHelper.php';
require_once __DIR__ . '/../src/ThreadLifecycleHelper.php';
require_once __DIR__ . '/../src/EmailReplyHelper.php';
require_once __DIR__ . '/../src/UploadHelper.php';
require_once __DIR__ . '/../src/DashboardHelper.php';
require_once __DIR__ . '/../src/OutboundDeliveryHelper.php';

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

// ---- #49 DashboardHelper (FusionPBX 5.3+ dashboard widget & shared unread SQL) ----
$assertSame([], DashboardHelper::assignedExtensions(null), '#49 null session extensions safe');
$assertSame([], DashboardHelper::assignedExtensions('bad'), '#49 non-array session extensions safe');
$assigned = DashboardHelper::assignedExtensions([
    ['extension_uuid' => 'ext-1', 'user' => '1001', 'user_context' => 'acme.pbx', 'description' => 'Sales'],
    ['extension_uuid' => 'ext-1', 'user' => '1001', 'user_context' => 'acme.pbx', 'description' => 'Dup'],
    ['extension_uuid' => 'ext-2', 'user' => '1002', 'user_context' => 'custom.ctx', 'description' => 'Custom Context'],
    ['extension_uuid' => 'ext-3', 'user' => '1003', 'user_context' => 'acme.pbx'],
]);
$assertSame(3, count($assigned), '#49 deduplicates extension_uuid without dropping custom user_context');
$assertSame('ext-1', $assigned[0]['extension_uuid'], '#49 keeps first ext-1');
$assertSame('ext-2', $assigned[1]['extension_uuid'], '#49 keeps ext-2 with custom user_context');
$assertSame('', $assigned[2]['description'], '#49 missing description defaults to empty string');

$assertSame('12065550100', DashboardHelper::normalizeDestinationNumber('+12065550100'), '#49 strips + and canonicalizes destination');
$assertSame('12065550100', DashboardHelper::normalizeDestinationNumber('206-555-0100'), '#49 canonicalizes 10-digit NANP destination');
$assertSame('447700900123', DashboardHelper::normalizeDestinationNumber('+447700900123'), '#49 strips + on international destination');
$assertSame('', DashboardHelper::normalizeDestinationNumber('   '), '#49 blank destination returns empty string');
$assertSame('(206) 555-0100', DashboardHelper::formatPhoneDisplay('12065550100'), '#49 formats 11-digit NANP for display');
$assertSame('(206) 555-0100', DashboardHelper::formatPhoneDisplay('2065550100'), '#49 formats 10-digit NANP for display');
$assertSame('(206) 555-0100', DashboardHelper::formatPhoneDisplay('+1 (206) 555-0100'), '#49 formats decorated +1 NANP for display');
$assertSame('12345', DashboardHelper::formatPhoneDisplay('12345'), '#49 preserves short code verbatim');

$assertSame('/app/webtexting/index.php', DashboardHelper::primaryTargetUrl('', []), '#49 zero extensions -> index.php');
$assertSame('/app/webtexting/threadlist.php?extension_uuid=ext-1', DashboardHelper::primaryTargetUrl('', [['extension_uuid' => 'ext-1']]), '#49 single extension -> direct threadlist');
$assertSame('/app/webtexting/threadlist.php?extension_uuid=a%20b%26c', DashboardHelper::primaryTargetUrl('', [['extension_uuid' => 'a b&c']]), '#49 rawurlencodes extension_uuid');
$assertSame('/pbx/app/webtexting/index.php', DashboardHelper::primaryTargetUrl('/pbx/', [['extension_uuid' => 'ext-1', 'unread' => 0], ['extension_uuid' => 'ext-2', 'unread' => 0]]), '#49 multi extension with 0 unread -> index.php');
$assertSame('/pbx/app/webtexting/threadlist.php?extension_uuid=ext-2', DashboardHelper::primaryTargetUrl('/pbx/', [['extension_uuid' => 'ext-1', 'unread' => 0], ['extension_uuid' => 'ext-2', 'unread' => 3]]), '#49 multi extension with single unread -> deep-link');
$assertSame('/pbx/app/webtexting/index.php', DashboardHelper::primaryTargetUrl('/pbx/', [['extension_uuid' => 'ext-1', 'unread' => 1], ['extension_uuid' => 'ext-2', 'unread' => 2]]), '#49 multi extension with multiple unread -> index.php');

$assertSame('#0292ff', DashboardHelper::sanitizeHexColor('#0292ff', '#ffffff'), '#49 valid 6-digit hex accepted');
$assertSame('#fff', DashboardHelper::sanitizeHexColor('#fff', '#000000'), '#49 valid 3-digit hex accepted');
$assertSame('#ffffff', DashboardHelper::sanitizeHexColor('#12345', '#ffffff'), '#49 invalid 5-digit hex rejected');
$assertSame('#ffffff', DashboardHelper::sanitizeHexColor("#0292ff\n", '#ffffff'), '#49 trailing newline rejected');
$assertSame('#ffffff', DashboardHelper::sanitizeHexColor(['#0292ff'], '#ffffff'), '#49 array color rejected');
$assertSame('#ffffff', DashboardHelper::sanitizeHexColor('red; onclick=alert(1)', '#ffffff'), '#49 CSS injection rejected');

$assertSame('fas fa-solid fa-comments', DashboardHelper::normalizeIconClass('fa-solid fa-comments'), '#49 icon class guarantees fas for core styling');
$assertSame('fas fa-envelope', DashboardHelper::normalizeIconClass('fas fa-envelope'), '#49 existing fas not duplicated');
$assertSame('fas fa-comments', DashboardHelper::normalizeIconClass(''), '#49 empty icon falls back');

$unreadSql = DashboardHelper::buildUnreadCountSql();
preg_match_all('/(?<!:):([a-z_]+)/', $unreadSql, $phMatches);
$uniquePh = array_values(array_unique($phMatches[1]));
sort($uniquePh);
$assertSame(['domain_uuid', 'extension_uuid', 'local_number'], $uniquePh, '#49 unread SQL placeholders exact match');
$assertSame(true, strpos($unreadSql, "direction = 'incoming'") !== false, '#49 unread SQL filters incoming');
$assertSame(true, strpos($unreadSql, "direction = 'outgoing'") !== false, '#49 unread SQL clears unread on outgoing reply');
$assertSame(true, strpos($unreadSql, 'COUNT(DISTINCT m.message_uuid)') !== false, '#49 unread SQL deduplicates messages across duplicate threads');
$assertSame(true, strpos($unreadSql, 'GREATEST(') !== false, '#49 unread SQL uses GREATEST watermark');
$assertSame(true, strpos($unreadSql, "INTERVAL '90 days'") !== false, '#49 unread SQL enforces 90-day floor');
$assertSame(true, strpos($unreadSql, 'archived_at IS NULL') !== false, '#49 unread SQL excludes archived threads');
$assertSame(true, strpos($unreadSql, 'deleted_at') !== false, '#49 unread SQL respects soft-delete watermark');

$threadSqlSolo = DashboardHelper::buildThreadUnreadSql(false, true);
$assertSame(true, strpos($threadSqlSolo, ':remote_number') !== false && strpos($threadSqlSolo, ':deleted_at') !== false, '#49 shared solo thread SQL includes remote_number and deleted_at');
$threadSqlGroup = DashboardHelper::buildThreadUnreadSql(true, false);
$assertSame(true, strpos($threadSqlGroup, ':group_uuid') !== false && strpos($threadSqlGroup, ':deleted_at') === false, '#49 shared group thread SQL includes group_uuid without deleted_at');

// Verify renderWidget HTML output across chart types, details states, error state, and XSS payloads
$iconHtml = DashboardHelper::renderWidget([
    'label' => 'Web <script>alert(1)</script>',
    'icon' => 'fa-solid fa-comments',
    'chart_type' => 'icon',
    'details_state' => 'hidden',
    'primary_url' => '/app/webtexting/threadlist.php?extension_uuid=ext-1',
    'total_unread' => 4,
    'extensions' => [[
        'user' => '1001<b>x</b>',
        'phone_display' => '(206) 555-0100',
        'description' => 'Sales "VIP" <img src=x>',
        'unread' => 4,
        'url' => '/app/webtexting/threadlist.php?extension_uuid=ext-1',
    ]],
]);
$assertSame(false, strpos($iconHtml, '<script>alert(1)</script>') !== false, '#49 XSS in widget label escaped');
$assertSame(false, strpos($iconHtml, '1001<b>x</b>') !== false, '#49 XSS in extension user escaped');
$assertSame(false, strpos($iconHtml, '<img src=x>') !== false, '#49 XSS in description escaped');
$assertSame(true, strpos($iconHtml, 'class="fas fa-solid fa-comments"') !== false, '#49 icon mode emits fas class for core CSS');
$assertSame(true, strpos($iconHtml, '>4<') !== false, '#49 icon mode shows unread count');

$errHtml = DashboardHelper::renderWidget([
    'label' => 'Web Texting',
    'chart_type' => 'number',
    'details_state' => 'disabled',
    'has_error' => true,
    'total_unread' => 0,
    'extensions' => [],
]);
$assertSame(true, strpos($errHtml, '>–<') !== false, '#49 error state renders en-dash instead of 0');
$assertSame(false, strpos($errHtml, 'hud_details') !== false, '#49 disabled details omits hud_details');

$doughnutHtml = DashboardHelper::renderWidget([
    'label' => 'Web Texting',
    'chart_type' => 'doughnut',
    'details_state' => 'hidden',
    'total_unread' => 2,
    'extensions' => [],
]);
$assertSame(true, strpos($doughnutHtml, 'webtexting_new_messages_chart') !== false, '#49 doughnut mode renders chart canvas');
$assertSame(true, strpos($doughnutHtml, 'No SMS-enabled extensions') !== false, '#49 empty state renders helpful support message');

// Verify resources/dashboard/config.php contract for FusionPBX 5.3+
$x = 0;
$array = [];
include __DIR__ . '/../resources/dashboard/config.php';
$assertSame(1, $x, '#49 config.php leaves $x === 1 (incremented once between 2 widgets)');
$assertSame(true, isset($array['dashboard_widgets']) && count($array['dashboard_widgets']) === 2, '#49 config.php defines 2 v_dashboard_widgets entries');
$assertSame('webtexting/webtexting', $array['dashboard_widgets'][0]['widget_path'], '#49 primary widget path is webtexting/webtexting');
$assertSame('dashboard/icon', $array['dashboard_widgets'][1]['widget_path'], '#49 shortcut widget path is dashboard/icon');
$assertSame(['number', 'doughnut', 'icon'], $array['dashboard_widgets'][0]['widget_chart_type_options'], '#49 primary widget declares chart type options');
$uuidRegex = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';
$seenUuids = [];
foreach ($array['dashboard_widgets'] as $wIdx => $w) {
    $wUuid = $w['dashboard_widget_uuid'] ?? '';
    $assertSame(1, preg_match($uuidRegex, $wUuid), "#49 widget {$wIdx} has valid UUID");
    $assertSame(false, isset($seenUuids[$wUuid]), "#49 widget {$wIdx} UUID is unique");
    $seenUuids[$wUuid] = true;
    $assertSame(3, count($w['dashboard_widget_groups']), "#49 widget {$wIdx} visible to superadmin/admin/user");
    foreach ($w['dashboard_widget_groups'] as $gIdx => $g) {
        $gUuid = $g['dashboard_widget_group_uuid'] ?? '';
        $assertSame(1, preg_match($uuidRegex, $gUuid), "#49 widget {$wIdx} group {$gIdx} has valid UUID");
        $assertSame(false, isset($seenUuids[$gUuid]), "#49 widget {$wIdx} group {$gIdx} UUID is unique");
        $seenUuids[$gUuid] = true;
        $assertSame($wUuid, $g['dashboard_widget_uuid'] ?? '', "#49 widget {$wIdx} group {$gIdx} references parent widget UUID");
    }
}

// ---- #1 OutboundDeliveryHelper & Messages::UpdateStatus ----
require_once __DIR__ . '/../src/Messages.php';

$odOk = OutboundDeliveryHelper::normalizeProviderResult(json_encode([
    'statusCode' => 200,
    'ReasonPhrase' => 'OK',
    'sourceURL' => 'https://sms.callpipe.com/message/send',
    'timestamp' => '2026-12-23T01:00:00+00:00',
]));
$assertSame(true, $odOk['ok'], '#1 HTTP 200 normalized as delivered');
$assertSame(200, $odOk['statusCode'], '#1 HTTP 200 status preserved');
$assertSame('', $odOk['error'], '#1 HTTP 200 has empty error');

$odAccepted = OutboundDeliveryHelper::normalizeProviderResult(json_encode(['statusCode' => '202', 'ReasonPhrase' => 'Accepted']));
$assertSame(true, $odAccepted['ok'], '#1 numeric-string 202 normalized as delivered');
$assertSame(202, $odAccepted['statusCode'], '#1 numeric-string 202 cast to int');

$odMissingCode = OutboundDeliveryHelper::normalizeProviderResult(json_encode(['ReasonPhrase' => 'Odd', 'error' => ['nested' => 1]]));
$assertSame(false, $odMissingCode['ok'], '#1 missing statusCode fails closed');
$assertSame(502, $odMissingCode['statusCode'], '#1 missing statusCode defaults to 502');
$assertSame('', $odMissingCode['rawError'], '#1 non-string error ignored safely');

$odFail = OutboundDeliveryHelper::normalizeProviderResult(json_encode([
    'statusCode' => 503,
    'ReasonPhrase' => 'Service Unavailable',
    'error' => 'Internal carrier FooBar down',
]));
$assertSame(false, $odFail['ok'], '#1 HTTP 503 normalized as failed');
$assertSame(503, $odFail['statusCode'], '#1 HTTP 503 status preserved');
$assertSame('Internal carrier FooBar down', $odFail['rawError'], '#1 rawError preserved for server logs');
$assertSame(false, strpos($odFail['error'], 'FooBar') !== false, '#1 customer-facing error hides internal carrier name');

$odTimeout = OutboundDeliveryHelper::normalizeProviderResult(json_encode(['statusCode' => 504, 'ReasonPhrase' => 'Gateway Timeout']));
$assertSame(true, strpos($odTimeout['error'], 'may not have been sent') !== false, '#1 504 timeout warns message may not have been sent');

$odEmpty = OutboundDeliveryHelper::normalizeProviderResult(null);
$assertSame(false, $odEmpty['ok'], '#1 null provider result normalized as failed');
$assertSame(502, $odEmpty['statusCode'], '#1 null provider result maps to 502');

$odBadJson = OutboundDeliveryHelper::normalizeProviderResult('<html>502 Bad Gateway</html>');
$assertSame(false, $odBadJson['ok'], '#1 HTML provider result normalized as failed');

$assertSame(400, OutboundDeliveryHelper::httpStatusForFailure(400), '#1 upstream 400 -> 400');
$assertSame(400, OutboundDeliveryHelper::httpStatusForFailure(422), '#1 upstream 422 -> 400');
$assertSame(429, OutboundDeliveryHelper::httpStatusForFailure(429), '#1 upstream 429 -> 429');
$assertSame(504, OutboundDeliveryHelper::httpStatusForFailure(504), '#1 upstream 504 -> 504');
$assertSame(502, OutboundDeliveryHelper::httpStatusForFailure(500), '#1 upstream 500 -> 502 (never 505)');
$assertSame(502, OutboundDeliveryHelper::httpStatusForFailure(401), '#1 upstream 401 -> 502');

$assertSame('Invalid recipient', OutboundDeliveryHelper::extractUpstreamError('{"error":"Invalid recipient"}'), '#1 extracts JSON error');
$assertSame('Rate limited', OutboundDeliveryHelper::extractUpstreamError('{"message":"Rate limited"}'), '#1 extracts JSON message');
$assertSame('', OutboundDeliveryHelper::extractUpstreamError('not json'), '#1 ignores non-JSON error body');

// sanitizeErrorMessage: control chars + 240-char UTF-8 safe cut
$assertSame('Bad line break', OutboundDeliveryHelper::sanitizeErrorMessage("Bad\r\nline\0break"), '#1 strips control chars');
$mbLong = str_repeat('é', 260);
$mbCut = OutboundDeliveryHelper::sanitizeErrorMessage($mbLong);
$assertSame(true, json_encode($mbCut) !== false, '#1 multibyte truncation stays valid UTF-8 for json_encode');
$assertSame(true, strlen($mbCut) <= OutboundDeliveryHelper::MAX_ERROR_LEN * 2, '#1 multibyte string truncated');

// parseOutboundRequest: web, FreeSWITCH, group CPIM, missing fields
$webReq = OutboundDeliveryHelper::parseOutboundRequest((object)[
    'from_host' => 'acme.pbx',
    'extensionUUID' => 'ext-1',
    'to' => '(206) 555-0100',
    'contentType' => 'text/plain',
    'body' => 'Hello + world',
    'id' => 'msg-1',
]);
$assertSame(true, $webReq['ok'], '#1 web payload parsed');
$assertSame('12065550100', $webReq['to'], '#1 web destination canonicalized');
$assertSame('Hello + world', $webReq['body'], '#1 literal plus preserved');

$fsReq = OutboundDeliveryHelper::parseOutboundRequest((object)[
    'from_host' => 'acme.pbx',
    'extension_uuid' => 'ext-1',
    'to_user' => '+14255550199',
    'type' => 'text/plain',
    '_body' => 'From%20FS%20%2B1',
    'sip_h_X-Message-ID' => 'fs-msg-1',
]);
$assertSame(true, $fsReq['ok'], '#1 FreeSWITCH payload parsed');
$assertSame('freeswitch', $fsReq['source'], '#1 FreeSWITCH source detected');
$assertSame('From FS +1', $fsReq['body'], '#1 FreeSWITCH RFC 3986 body decoded');

$groupReq = OutboundDeliveryHelper::parseOutboundRequest((object)[
    'from_host' => 'acme.pbx',
    'extensionUUID' => 'ext-1',
    'to' => '',
    'contentType' => 'message/cpim',
    'body' => "Group-UUID: g-1\r\n\r\nbody",
]);
$assertSame(true, $groupReq['ok'], '#1 group CPIM payload allowed with empty to');

$assertSame(false, OutboundDeliveryHelper::parseOutboundRequest((object)['extensionUUID' => 'ext-1', 'to' => '12065550100'])['ok'], '#1 missing from_host rejected with 400');
$assertSame(false, OutboundDeliveryHelper::parseOutboundRequest((object)['from_host' => 'acme.pbx', 'extensionUUID' => 'ext-1', 'to' => ''])['ok'], '#1 missing text/plain to rejected with 400');

// Messages::UpdateStatus with stub DB: matched row returns 200/updated=true; zero rows returns 520/updated=false
$stubDbOk = new class {
    public $message = ['code' => '200'];
    public $lastParams = [];
    public function select($sql, $params, $type) {
        $this->lastParams = $params;
        return ['message_uuid' => $params['message_uuid']];
    }
};
$updOk = Messages::UpdateStatus('m-1', false, 'dom-1', $stubDbOk);
$assertSame(200, $updOk['statusCode'], '#1 UpdateStatus matched row returns 200');
$assertSame(true, $updOk['updated'], '#1 UpdateStatus matched row sets updated=true');
$assertSame('false', $stubDbOk->lastParams['delivered'], '#1 UpdateStatus binds explicit false string for postgres boolean');

$stubDbZero = new class {
    public $message = ['code' => '200'];
    public function select($sql, $params, $type) {
        return false;
    }
};
$updZero = Messages::UpdateStatus('m-missing', false, 'dom-1', $stubDbZero);
$assertSame(520, $updZero['statusCode'], '#1 UpdateStatus zero-row returns 520');
$assertSame(false, $updZero['updated'], '#1 UpdateStatus zero-row sets updated=false');

// ---- KeywordAutoResponder (#56) ----
require_once __DIR__ . '/../src/KeywordAutoResponder.php';

$assertSame('STOP', KeywordAutoResponder::normalizeKeyword('  stop!  '), '#56 normalize trims, uppercases, strips trailing punctuation');
$assertSame('HELP', KeywordAutoResponder::normalizeKeyword('Help??'), '#56 normalize handles multiple trailing punctuation');
$assertSame('STORE HOURS', KeywordAutoResponder::normalizeKeyword("store   hours."), '#56 normalize collapses internal whitespace');
$assertSame('', KeywordAutoResponder::normalizeKeyword("STOP\nplease"), '#56 normalize rejects multiline');
$assertSame('', KeywordAutoResponder::normalizeKeyword("STOP\0"), '#56 normalize rejects trailing NUL byte before trim');
$assertSame('', KeywordAutoResponder::normalizeKeyword("\0STOP"), '#56 normalize rejects leading NUL byte before trim');
$assertSame(str_repeat('A', 64), KeywordAutoResponder::normalizeKeyword(str_repeat('a', 64)), '#56 normalize accepts 64-char boundary');
$assertSame('', KeywordAutoResponder::normalizeKeyword(str_repeat('a', 65)), '#56 normalize rejects 65-char message');

$strictOk = KeywordAutoResponder::parseTriggerKeywordsStrict(' stop, unsubscribe; CANCEL, stop! , ');
$assertSame(['STOP', 'UNSUBSCRIBE', 'CANCEL'], $strictOk['keywords'], '#56 parseTriggerKeywordsStrict splits, normalizes, deduplicates');
$assertSame(false, $strictOk['too_many'], '#56 strict too_many false within limit');
$assertSame(false, $strictOk['too_long'], '#56 strict too_long false within limit');
$strictTooLong = KeywordAutoResponder::parseTriggerKeywordsStrict('STOP, ' . str_repeat('X', 65));
$assertSame(true, $strictTooLong['too_long'], '#56 strict flags keyword > 64 chars');
$strictTooMany = KeywordAutoResponder::parseTriggerKeywordsStrict(implode(',', array_map(fn($i) => "KW$i", range(1, 22))));
$assertSame(true, $strictTooMany['too_many'], '#56 strict flags > 20 keywords');
$assertSame(20, count($strictTooMany['keywords']), '#56 strict caps parsed keywords at 20');
$assertSame(true, KeywordAutoResponder::parseTriggerKeywordsStrict("STOP\0")['has_control'], '#56 strict flags NUL byte');

$assertSame(
    'STOP, HELP',
    KeywordAutoResponder::formatTriggerKeywords(['STOP', 'HELP']),
    '#56 formatTriggerKeywords joins canonically'
);

$assertSame(
    KeywordAutoResponder::TEMPLATE_TYPE_KEYWORD_AUTO_RESPONSE,
    KeywordAutoResponder::normalizeTemplateType('  keyword auto-response '),
    '#56 normalizeTemplateType accepts Keyword Auto-Response case-insensitively'
);
$assertSame(
    'Custom Type',
    KeywordAutoResponder::normalizeTemplateType('Custom Type'),
    '#56 normalizeTemplateType preserves unknown non-empty types on edit'
);
$assertSame(
    KeywordAutoResponder::TEMPLATE_TYPE_QUICK_RESPONSE,
    KeywordAutoResponder::normalizeTemplateType(''),
    '#56 normalizeTemplateType defaults empty string to Quick Response'
);

$assertSame(true, KeywordAutoResponder::isEligibleInbound('12065550199', '12065550100', null, 'text/plain'), '#56 1-on-1 plain SMS eligible');
$assertSame(false, KeywordAutoResponder::isEligibleInbound('12065550199', '12065550100', 'grp-123', 'text/plain'), '#56 group MMS never eligible');
$assertSame(false, KeywordAutoResponder::isEligibleInbound('12065550100', '12065550100', null, 'text/plain'), '#56 self-text never eligible');
$assertSame(false, KeywordAutoResponder::isEligibleInbound('12065550199', '12065550100', null, 'message/cpim'), '#56 non-plain contentType not eligible');

$assertSame(true, KeywordAutoResponder::bodyMatchesAnyKeyword('STOP!', ['STOP', 'HELP']), '#56 bodyMatchesAnyKeyword catches self-loop body');
$assertSame(false, KeywordAutoResponder::bodyMatchesAnyKeyword('Reply STOP to unsubscribe.', ['STOP']), '#56 bodyMatchesAnyKeyword allows normal reply text');

$kwTemplates = [
    [
        'email_template_uuid' => 'tpl-quick',
        'template_name' => 'Quick STOP',
        'template_type' => 'Quick Response',
        'template_subject' => 'STOP',
        'template_body' => 'Should never auto-reply',
        'template_enabled' => 'true',
    ],
    [
        'email_template_uuid' => 'tpl-disabled',
        'template_name' => 'Disabled INFO',
        'template_type' => 'Keyword Auto-Response',
        'template_subject' => 'INFO',
        'template_body' => 'Disabled reply',
        'template_enabled' => 'false',
    ],
    [
        'email_template_uuid' => 'tpl-stop',
        'template_name' => 'STOP Rule',
        'template_type' => 'Keyword Auto-Response',
        'template_subject' => 'STOP, UNSUBSCRIBE',
        'template_body' => 'Your opt-out request has been received.',
        'template_enabled' => 'true',
    ],
    [
        'email_template_uuid' => 'tpl-help',
        'template_name' => 'HELP Rule',
        'template_type' => 'Keyword Auto-Response',
        'template_subject' => 'HELP, INFO',
        'template_body' => 'Call us for help.',
        'template_enabled' => 'true',
    ],
];

$mStop = KeywordAutoResponder::matchTemplate('  unsubscribe! ', $kwTemplates);
$assertSame('UNSUBSCRIBE', $mStop['keyword'] ?? null, '#56 matches alias keyword case-insensitively');
$assertSame('Your opt-out request has been received.', $mStop['reply_body'] ?? null, '#56 returns matching reply body');
$mInfo = KeywordAutoResponder::matchTemplate('info?', $kwTemplates);
$assertSame('tpl-help', $mInfo['template_uuid'] ?? null, '#56 skips disabled rule and matches enabled rule');

// False-positive suite: ordinary customer messages must never trigger
foreach (['Please stop by at 3pm', 'Yes', 'Stop it', 'STOP please', '"STOP"', 'S T O P', 'STOP 😀'] as $nonTrigger) {
    $assertSame(null, KeywordAutoResponder::matchTemplate($nonTrigger, $kwTemplates), "#56 non-trigger ignored: {$nonTrigger}");
}

// Dedup SQL column names contract (must match webtexting_messages schema)
$dedupQ = KeywordAutoResponder::buildDedupQuery('dom-1', 'ext-1', '12065550100', '12065550199', 'Call us for help.');
$assertSame(true, str_contains($dedupQ['sql'], 'from_number = :from_number'), '#56 dedup SQL uses from_number column');
$assertSame(true, str_contains($dedupQ['sql'], 'to_number = :to_number'), '#56 dedup SQL uses to_number column');
$assertSame(true, str_contains($dedupQ['sql'], 'message = :message'), '#56 dedup SQL uses message column');
$assertSame(true, str_contains($dedupQ['sql'], 'group_uuid IS NULL'), '#56 dedup SQL filters group_uuid IS NULL');
$assertSame('12065550100', $dedupQ['params']['from_number'], '#56 dedup binds local number as from_number');
$assertSame('12065550199', $dedupQ['params']['to_number'], '#56 dedup binds remote number as to_number');

// Production path with stub DB exercising template query, dedup query, OutgoingSMS, OutboundDeliveryHelper::normalizeProviderResult, and Messages::UpdateStatus
$fakeDest = (object)['domainUUID' => 'dom-1', 'extensionUUID' => 'ext-1', 'number' => '12065550100'];
$makeStubDb = static function (array $rows, bool $dedupHit = false) {
    return new class($rows, $dedupHit) {
        public $queries = [];
        public $message = ['code' => '200'];
        private $rows;
        private $dedupHit;
        public function __construct($rows, $dedupHit) {
            $this->rows = $rows;
            $this->dedupHit = $dedupHit;
        }
        public function select($sql, $params, $type) {
            $this->queries[] = ['sql' => $sql, 'params' => $params, 'type' => $type];
            if ($type === 'all') {
                return $this->rows;
            }
            if ($type === 'column') {
                return $this->dedupHit ? 1 : false;
            }
            if ($type === 'row') {
                return ['message_uuid' => $params['message_uuid'] ?? ''];
            }
            return false;
        }
    };
};

$sentLog = [];
$savedLog = [];
$stubDb = $makeStubDb($kwTemplates, false);
$resOk = KeywordAutoResponder::handleInboundSMS(
    $fakeDest,
    '12065550199',
    '12065550100',
    'HELP!',
    static function (string $from, string $to, string $body) use (&$sentLog): string {
        $sentLog[] = [$from, $to, $body];
        return json_encode(['statusCode' => 200, 'ReasonPhrase' => 'OK']);
    },
    $stubDb,
    static function (string $ext, string $dom, string $from, string $to, string $body, string $uuid) use (&$savedLog): void {
        $savedLog[] = [$ext, $dom, $from, $to, $body, $uuid];
    }
);
$assertSame(true, $resOk['matched'] ?? false, '#56 handleInboundSMS matched HELP');
$assertSame(true, $resOk['delivered'] ?? false, '#56 handleInboundSMS marked delivered via OutboundDeliveryHelper::normalizeProviderResult');
$assertSame([['12065550100', '12065550199', 'Call us for help.']], $sentLog, '#56 handleInboundSMS sends from local to remote');
$assertSame(1, count($savedLog), '#56 handleInboundSMS persists outgoing reply before send');
// 3rd query on $stubDb is Messages::UpdateStatus($replyUUID, true, 'dom-1', $stubDb)
$assertSame(3, count($stubDb->queries), '#56 handleInboundSMS ran templates SELECT, dedup SELECT, and UpdateStatus UPDATE');
$assertSame('true', $stubDb->queries[2]['params']['delivered'] ?? null, '#56 UpdateStatus received true delivered bool');
$assertSame('dom-1', $stubDb->queries[2]['params']['scope_uuid'] ?? null, '#56 UpdateStatus received domainUUID as scope_uuid');

// Failure paths: 500, non-JSON, thrown exception all return cleanly without crashing inbound delivery
$stubDb500 = $makeStubDb($kwTemplates, false);
$res500 = KeywordAutoResponder::handleInboundSMS(
    $fakeDest, '12065550199', '12065550100', 'HELP',
    static fn() => json_encode(['statusCode' => 500, 'ReasonPhrase' => 'Internal Server Error']),
    $stubDb500,
    static fn() => null
);
$assertSame(true, $res500['matched'] ?? false, '#56 500 still reports matched');
$assertSame(false, $res500['delivered'] ?? true, '#56 500 marks delivered=false');
$assertSame('false', $stubDb500->queries[2]['params']['delivered'] ?? null, '#56 500 persists delivered=false via UpdateStatus');

$stubDbBadJson = $makeStubDb($kwTemplates, false);
$resBadJson = KeywordAutoResponder::handleInboundSMS(
    $fakeDest, '12065550199', '12065550100', 'HELP',
    static fn() => 'not-json',
    $stubDbBadJson,
    static fn() => null
);
$assertSame(false, $resBadJson['delivered'] ?? true, '#56 non-JSON marks delivered=false');

$stubDbThrow = $makeStubDb($kwTemplates, false);
$resThrow = KeywordAutoResponder::handleInboundSMS(
    $fakeDest, '12065550199', '12065550100', 'HELP',
    static function () { throw new \RuntimeException('gateway boom'); },
    $stubDbThrow,
    static fn() => null
);
$assertSame(false, $resThrow['matched'] ?? true, '#56 thrown sender exception caught cleanly so IncomingSMS never fails');

// Dedup hit suppresses duplicate auto-reply within 5-minute cooldown
$dedupSent = 0;
$stubDbDedup = $makeStubDb($kwTemplates, true);
$resDedup = KeywordAutoResponder::handleInboundSMS(
    $fakeDest, '12065550199', '12065550100', 'HELP',
    static function () use (&$dedupSent) { $dedupSent++; return json_encode(['statusCode' => 200]); },
    $stubDbDedup,
    static fn() => null
);
$assertSame('duplicate_within_window', $resDedup['skipped_reason'] ?? null, '#56 dedup hit skips duplicate reply');
$assertSame(0, $dedupSent, '#56 dedup hit does not invoke sender');

// Ping-pong loop suppression at runtime (PING -> PONG when PONG is also a domain keyword)
$loopRules = [
    ['email_template_uuid' => 'l1', 'template_name' => 'Ping', 'template_type' => 'Keyword Auto-Response', 'template_subject' => 'PING', 'template_body' => 'PONG', 'template_enabled' => 'true'],
    ['email_template_uuid' => 'l2', 'template_name' => 'Pong', 'template_type' => 'Keyword Auto-Response', 'template_subject' => 'PONG', 'template_body' => 'PING', 'template_enabled' => 'true'],
];
$loopSent = 0;
$resLoop = KeywordAutoResponder::handleInboundSMS(
    $fakeDest, '12065550199', '12065550100', 'PING',
    static function () use (&$loopSent) { $loopSent++; return json_encode(['statusCode' => 200]); },
    $makeStubDb($loopRules, false),
    static fn() => null
);
$assertSame('loop_body_is_keyword', $resLoop['skipped_reason'] ?? null, '#56 runtime loop guard suppresses ping-pong reply');
$assertSame(0, $loopSent, '#56 runtime loop guard does not invoke sender');

// inbound-hook.php allowlist & \z anchor check
$inboundSrc = file_get_contents(__DIR__ . '/../inbound-hook.php');
$assertSame(true, str_contains($inboundSrc, "\$allowedProviders = ['accelerate-networks']"), '#56 inbound-hook.php enforces explicit provider allowlist');
$assertSame(true, str_contains($inboundSrc, '/\\A[A-Za-z0-9_-]+\\z/'), '#56 inbound-hook.php uses \\A..\\z anchor (no trailing newline bypass)');

// ---- ScheduledMessageHelper (#57) ----
require_once __DIR__ . '/../src/ScheduledMessageHelper.php';

$nowFixed = 1766678400; // 2025-12-25T16:00:00Z
$assertSame(true, ScheduledMessageHelper::isValidUuid('550e8400-e29b-41d4-a716-446655440000'), '#57 valid UUID accepted');
$assertSame(false, ScheduledMessageHelper::isValidUuid('not-a-uuid'), '#57 invalid UUID rejected');

$tPast = ScheduledMessageHelper::parseScheduledAt('2025-12-25T16:00:30Z', $nowFixed);
$assertSame(false, $tPast['ok'], '#57 rejects time < 60s in the future');
$tNoTz = ScheduledMessageHelper::parseScheduledAt('2025-12-25T18:00:00', $nowFixed);
$assertSame(false, $tNoTz['ok'], '#57 rejects timestamp without timezone offset');
$tTooFar = ScheduledMessageHelper::parseScheduledAt('2027-01-10T16:00:00Z', $nowFixed);
$assertSame(false, $tTooFar['ok'], '#57 rejects timestamp > 365 days in the future');
$tValidOffset = ScheduledMessageHelper::parseScheduledAt('2025-12-25T10:00:00-08:00', $nowFixed);
$assertSame(true, $tValidOffset['ok'], '#57 accepts explicit offset timestamp in future');
$assertSame('2025-12-25T18:00:00Z', $tValidOffset['utc'] ?? null, '#57 converts offset timestamp to UTC');

$valOk = ScheduledMessageHelper::validateCreatePayload([
    'remote_number' => '(425) 555-0199',
    'message' => '  Reminder: appointment tomorrow at 10am  ',
    'scheduled_at' => '2025-12-25T18:00:00Z',
], '(206) 555-0100', $nowFixed);
$assertSame(true, $valOk['ok'], '#57 valid 1-on-1 payload accepted');
$assertSame('12065550100', $valOk['local_number'] ?? null, '#57 canonicalizes local_number');
$assertSame('14255550199', $valOk['remote_number'] ?? null, '#57 canonicalizes remote_number');
$assertSame('Reminder: appointment tomorrow at 10am', $valOk['message'] ?? null, '#57 trims message');

$valAlpha = ScheduledMessageHelper::validateCreatePayload([
    'remote_number' => 'abc',
    'message' => 'Bad recipient',
    'scheduled_at' => '2025-12-25T18:00:00Z',
], '12065550100', $nowFixed);
$assertSame(false, $valAlpha['ok'], '#57 rejects non-numeric recipient abc');

$valMaxOk = ScheduledMessageHelper::validateCreatePayload([
    'remote_number' => '14255550199',
    'message' => str_repeat('a', 1600),
    'scheduled_at' => '2025-12-25T18:00:00Z',
], '12065550100', $nowFixed);
$assertSame(true, $valMaxOk['ok'], '#57 accepts exact 1600-char boundary');

$valGroup = ScheduledMessageHelper::validateCreatePayload([
    'remote_number' => '14255550199',
    'group_uuid' => '550e8400-e29b-41d4-a716-446655440000',
    'message' => 'Hello group',
    'scheduled_at' => '2025-12-25T18:00:00Z',
], '12065550100', $nowFixed);
$assertSame(false, $valGroup['ok'], '#57 rejects group_uuid cleanly');

$valSelf = ScheduledMessageHelper::validateCreatePayload([
    'remote_number' => '12065550100',
    'message' => 'Self test',
    'scheduled_at' => '2025-12-25T18:00:00Z',
], '12065550100', $nowFixed);
$assertSame(false, $valSelf['ok'], '#57 rejects scheduling to own number');

$valLong = ScheduledMessageHelper::validateCreatePayload([
    'remote_number' => '14255550199',
    'message' => str_repeat('a', 1601),
    'scheduled_at' => '2025-12-25T18:00:00Z',
], '12065550100', $nowFixed);
$assertSame(false, $valLong['ok'], '#57 rejects message > 1600 chars');

$claimSql = ScheduledMessageHelper::claimNextDueMessageSql();
$assertSame(true, str_contains($claimSql, 'LIMIT 1'), '#57 claim query claims one row per iteration');
$assertSame(true, str_contains($claimSql, 'FOR UPDATE SKIP LOCKED'), '#57 claim query uses FOR UPDATE SKIP LOCKED');
$assertSame(true, str_contains($claimSql, "SET status = 'processing'"), '#57 claim query marks rows processing');
$stuckSql = ScheduledMessageHelper::markStuckProcessingFailedSql(15);
$assertSame(true, str_contains($stuckSql, "SET status = 'failed'"), '#57 stuck processing query marks failed (never re-queues pending)');

$schedRow = [
    'scheduled_message_uuid' => '550e8400-e29b-41d4-a716-446655440001',
    'domain_uuid' => 'dom-1',
    'extension_uuid' => 'ext-1',
    'local_number' => '12065550100',
    'remote_number' => '14255550199',
    'message' => 'Scheduled hello',
];
$ownerOk = static fn(string $dom, string $ext, string $num): bool => $dom === 'dom-1' && $ext === 'ext-1' && $num === '12065550100';
$procStatuses = [];
$procOk = ScheduledMessageHelper::processClaimedRow(
    $schedRow,
    static fn(string $from, string $to, string $body): string => json_encode(['statusCode' => 200, 'ReasonPhrase' => 'OK']),
    static fn() => 'saved-ok',
    static function (string $uuid, bool $ok, string $dom) use (&$procStatuses): void {
        $procStatuses[] = [$ok, $dom];
    },
    null,
    $ownerOk
);
$assertSame('sent', $procOk['status'], '#57 processClaimedRow returns sent on 200');
$assertSame([[true, 'dom-1']], $procStatuses, '#57 processClaimedRow calls updateStatus with (uuid, true, domainUUID)');

// Ownership re-check fails cleanly if number was reassigned to another tenant/extension
$reassignedSent = 0;
$procReassigned = ScheduledMessageHelper::processClaimedRow(
    $schedRow,
    static function () use (&$reassignedSent): string { $reassignedSent++; return json_encode(['statusCode' => 200]); },
    static fn() => 'saved-ok',
    static fn() => null,
    null,
    static fn(): bool => false
);
$assertSame('failed', $procReassigned['status'], '#57 reassigned number fails without sending');
$assertSame(0, $reassignedSent, '#57 reassigned number never invokes carrier sender');

$procFail = ScheduledMessageHelper::processClaimedRow(
    $schedRow,
    static fn(): string => json_encode(['statusCode' => 502, 'ReasonPhrase' => 'Bad Gateway']),
    static fn() => 'saved-ok',
    static function (string $uuid, bool $ok, string $dom) use (&$procStatuses): void {
        $procStatuses[] = [$ok, $dom];
    },
    null,
    $ownerOk
);
$assertSame('failed', $procFail['status'], '#57 processClaimedRow returns failed on 502');
$assertSame(false, $procStatuses[1][0], '#57 processClaimedRow updates message status to false on 502');

$procThrow = ScheduledMessageHelper::processClaimedRow(
    $schedRow,
    static function (): string { throw new \RuntimeException('boom'); },
    static fn() => 'saved-ok',
    static function (string $uuid, bool $ok, string $dom) use (&$procStatuses): void {
        $procStatuses[] = [$ok, $dom];
    },
    null,
    $ownerOk
);
$assertSame('failed', $procThrow['status'], '#57 processClaimedRow catches thrown sender exception cleanly');
$assertSame(false, $procStatuses[2][0], '#57 processClaimedRow updates message status to false on exception');

$workerSrc = file_get_contents(__DIR__ . '/../scripts/process-scheduled-messages.php');
$assertSame(true, str_contains($workerSrc, "PHP_SAPI !== 'cli'"), '#57 worker enforces CLI-only execution');
$assertSame(true, str_contains($workerSrc, 'dirname(__DIR__, 3)'), '#57 worker resolves FusionPBX root explicitly for CLI');
$assertSame(true, str_contains($workerSrc, "AND status = 'processing'"), '#57 worker guards final status UPDATE with AND status = processing');

$endpointSrc = file_get_contents(__DIR__ . '/../scheduled-messages.php');
$assertSame(true, str_contains($endpointSrc, 'ScheduledMessageHelper::isJsonContentType'), '#57 endpoint enforces exact application/json media type on POST');
$assertSame(true, str_contains($endpointSrc, 'utcIsoColumnExpr'), '#57 endpoint emits UTC ISO-8601 scheduled_at from SQL');
$assertSame(true, ScheduledMessageHelper::isJsonContentType('application/json; charset=utf-8'), '#57 isJsonContentType accepts application/json with charset');
$assertSame(false, ScheduledMessageHelper::isJsonContentType('text/plain; a=application/json'), '#57 isJsonContentType rejects text/plain CSRF bypass');

// ---- MissedCallResponderHelper (#35) ----
require_once __DIR__ . '/../src/MissedCallResponderHelper.php';

$assertSame(true, MissedCallResponderHelper::isJsonContentType('application/json'), '#35 isJsonContentType accepts application/json');
$assertSame(true, MissedCallResponderHelper::isJsonContentType('APPLICATION/JSON; charset=utf-8'), '#35 isJsonContentType accepts uppercase with charset');
$assertSame(false, MissedCallResponderHelper::isJsonContentType('text/plain; a=application/json'), '#35 isJsonContentType rejects text/plain CSRF bypass');
$assertSame(false, MissedCallResponderHelper::isJsonContentType(''), '#35 isJsonContentType rejects empty header');

$mcOk = MissedCallResponderHelper::validateCallerForSms('(425) 555-0199', '12065550100');
$assertSame(true, $mcOk['ok'], '#35 accepts external 10/11-digit NANP caller');
$assertSame('14255550199', $mcOk['canonical'], '#35 canonicalizes caller to 1NXXNXXXXXX');
$assertSame(false, MissedCallResponderHelper::validateCallerForSms('anonymous', '12065550100')['ok'], '#35 rejects anonymous caller');
$assertSame(false, MissedCallResponderHelper::validateCallerForSms('Restricted', '12065550100')['ok'], '#35 rejects restricted caller');
$assertSame(false, MissedCallResponderHelper::validateCallerForSms('101', '12065550100')['ok'], '#35 rejects 3-digit internal extension');
$assertSame(false, MissedCallResponderHelper::validateCallerForSms('12065550100', '12065550100')['ok'], '#35 rejects self-call');
$assertSame(false, MissedCallResponderHelper::validateCallerForSms('442071234567', '12065550100')['ok'], '#35 rejects non-NANP international caller');
$assertSame(false, MissedCallResponderHelper::validateCallerForSms('1234567890', '12065550100')['ok'], '#35 rejects invalid NANP 10-digit caller');
$assertSame(false, MissedCallResponderHelper::validateCallerForSms('18005551212', '12065550100')['ok'], '#35 rejects 800 toll-free caller');
$assertSame(false, MissedCallResponderHelper::validateCallerForSms('888-555-1212', '12065550100')['ok'], '#35 rejects 888 toll-free caller');
$assertSame(false, MissedCallResponderHelper::validateCallerForSms('19005551212', '12065550100')['ok'], '#35 rejects 900 premium caller');

$ruleBad = MissedCallResponderHelper::validateRulePayload(['enabled' => true, 'cooldown_minutes' => 60, 'template_uuid' => '', 'custom_message' => '   '], '12065550100');
$assertSame(false, $ruleBad['ok'], '#35 rejects enabling without custom message');
$ruleNoFallback = MissedCallResponderHelper::validateRulePayload(['enabled' => true, 'cooldown_minutes' => 60, 'template_uuid' => '550e8400-e29b-41d4-a716-446655440000', 'custom_message' => ''], '12065550100');
$assertSame(false, $ruleNoFallback['ok'], '#35 requires non-empty fallback when template linked and enabled');
$ruleCoolBad = MissedCallResponderHelper::validateRulePayload(['enabled' => true, 'cooldown_minutes' => 2, 'custom_message' => 'Hi'], '12065550100');
$assertSame(false, $ruleCoolBad['ok'], '#35 rejects cooldown < 5 minutes');
$ruleOk = MissedCallResponderHelper::validateRulePayload(['enabled' => true, 'cooldown_minutes' => 60, 'template_uuid' => '550e8400-e29b-41d4-a716-446655440000', 'custom_message' => 'Fallback'], '(206) 555-0100');
$assertSame(true, $ruleOk['ok'], '#35 accepts valid rule payload');
$assertSame('12065550100', $ruleOk['local_number'] ?? null, '#35 canonicalizes rule local_number');

$assertSame('Live Template Body', MissedCallResponderHelper::resolveReplyBody([
    'template_uuid' => '550e8400-e29b-41d4-a716-446655440000',
    'template_enabled' => 'true',
    'template_type' => 'Quick Response',
    'template_body' => 'Live Template Body',
    'custom_message' => 'Fallback',
]), '#35 prefers live enabled template body');
$assertSame('Fallback', MissedCallResponderHelper::resolveReplyBody([
    'template_uuid' => '550e8400-e29b-41d4-a716-446655440000',
    'template_enabled' => 'false',
    'template_body' => 'Disabled Body',
    'custom_message' => 'Fallback',
]), '#35 falls back to custom_message if linked template disabled');
$assertSame('Fallback', MissedCallResponderHelper::resolveReplyBody([
    'template_uuid' => '550e8400-e29b-41d4-a716-446655440000',
    'template_enabled' => null,
    'template_body' => null,
    'custom_message' => 'Fallback',
]), '#35 falls back to custom_message when linked template was deleted');
$assertSame('Fallback', MissedCallResponderHelper::resolveReplyBody([
    'template_uuid' => '550e8400-e29b-41d4-a716-446655440000',
    'template_enabled' => 'true',
    'template_type' => 'Keyword Auto-Response',
    'template_body' => 'STOP reply',
    'custom_message' => 'Fallback',
]), '#35 ignores Keyword Auto-Response template and falls back');

$cdrSql = MissedCallResponderHelper::findUnprocessedMissedCdrsSql(10, 50);
$assertSame(true, str_contains($cdrSql, 'FROM v_xml_cdr c'), '#35 CDR query reads v_xml_cdr');
$assertSame(true, str_contains($cdrSql, "COALESCE(NULLIF(c.caller_destination, ''), c.destination_number, '')"), '#35 CDR query matches caller_destination first with destination_number fallback');
$assertSame(true, str_contains($cdrSql, 'substr(r.local_number, 2)'), '#35 CDR query matches both 11-digit and 10-digit DIDs');
$assertSame(true, str_contains($cdrSql, 'c.originating_leg_uuid IS NULL'), '#35 CDR query restricts to A-leg rows');
$assertSame(true, str_contains($cdrSql, 'c.missed_call = true'), '#35 CDR query filters missed_call = true');
$assertSame(true, str_contains($cdrSql, "c.direction = 'inbound'"), '#35 CDR query filters inbound direction');
$assertSame(true, str_contains($cdrSql, 'c.start_stamp >= (NOW() - INTERVAL'), '#35 CDR query bounds indexed start_stamp');
$assertSame(true, str_contains($cdrSql, 'c.end_stamp >= r.updated_at'), '#35 CDR query never texts callers from before rule enabled');
$assertSame(true, str_contains($cdrSql, 'INNER JOIN webtexting_destinations d'), '#35 CDR query joins active webtexting_destinations');
$assertSame(true, str_contains($cdrSql, 'DISTINCT ON (c.xml_cdr_uuid)'), '#35 CDR query deterministically deduplicates shared-number rules');
$assertSame(true, str_contains($cdrSql, "COALESCE(c.hangup_cause, '') <> 'CALL_REJECTED'"), '#35 CDR query excludes CALL_REJECTED');
$assertSame(true, str_contains(MissedCallResponderHelper::claimCdrLogSql(), 'ON CONFLICT (xml_cdr_uuid) DO NOTHING'), '#35 claim SQL deduplicates on xml_cdr_uuid');
$cdSql = MissedCallResponderHelper::cooldownCheckSql(60);
$assertSame(true, str_contains($cdSql, "status IN ('sent', 'processing')"), '#35 cooldown SQL counts both sent and processing rows');
$assertSame(true, str_contains($cdSql, "status = 'failed' AND sent_message_uuid IS NOT NULL"), '#35 cooldown SQL counts failed rows that already created a message');
$assertSame(true, str_contains($cdSql, 'xml_cdr_uuid <> :xml_cdr_uuid'), '#35 cooldown SQL excludes self claim row');
$rateSql = MissedCallResponderHelper::numberRateLimitCheckSql(20, 100);
$assertSame(true, str_contains($rateSql, 'hour_count >= 20 OR counts.day_count >= 100'), '#35 per-number rate limit SQL enforces hourly and daily caps');
$assertSame(true, str_contains(MissedCallResponderHelper::markStuckProcessingFailedSql(15), "SET status = 'failed'"), '#35 stuck processing sweep marks failed without re-queueing');
$assertSame(true, str_contains(MissedCallResponderHelper::pruneOldLogRowsSql(90), 'DELETE FROM webtexting_missed_call_log'), '#35 log retention SQL prunes old rows');

$cdrRow = [
    'xml_cdr_uuid' => '550e8400-e29b-41d4-a716-446655440099',
    'domain_uuid' => 'dom-1',
    'extension_uuid' => 'ext-1',
    'local_number' => '12065550100',
    'caller_id_number' => '(425) 555-0199',
    'cooldown_minutes' => 60,
    'template_uuid' => null,
    'custom_message' => 'Sorry we missed your call!',
];
$mcSent = [];
$mcStatuses = [];
$mcRes = MissedCallResponderHelper::processCandidateCdr(
    $cdrRow,
    static function (string $from, string $to, string $body) use (&$mcSent): string {
        $mcSent[] = [$from, $to, $body];
        return json_encode(['statusCode' => 200, 'ReasonPhrase' => 'OK']);
    },
    static fn(): bool => true,
    static fn(): bool => false,
    static fn(): bool => true,
    static fn() => 'saved-ok',
    static function (string $uuid, bool $ok, string $dom) use (&$mcStatuses): void {
        $mcStatuses[] = [$ok, $dom];
    }
);
$assertSame('sent', $mcRes['status'], '#35 processCandidateCdr sends SMS on eligible missed call');
$assertSame([['12065550100', '14255550199', 'Sorry we missed your call!']], $mcSent, '#35 sends from local_number to canonical caller');
$assertSame([[true, 'dom-1']], $mcStatuses, '#35 updates delivery status with (uuid, true, domainUUID)');

// Cooldown hit skips without sending
$cdSent = 0;
$mcCooldown = MissedCallResponderHelper::processCandidateCdr(
    $cdrRow,
    static function () use (&$cdSent): string { $cdSent++; return json_encode(['statusCode' => 200]); },
    static fn(): bool => true,
    static fn(): bool => true,
    static fn(): bool => true,
    static fn() => 'saved-ok',
    static fn() => null
);
$assertSame('skipped', $mcCooldown['status'], '#35 cooldown active skips sending');
$assertSame('cooldown_active', $mcCooldown['error_message'], '#35 records cooldown_active reason');
$assertSame(0, $cdSent, '#35 cooldown does not invoke sender');

// Per-number hourly/daily rate cap skips without sending
$capSent = 0;
$mcCap = MissedCallResponderHelper::processCandidateCdr(
    $cdrRow,
    static function () use (&$capSent): string { $capSent++; return json_encode(['statusCode' => 200]); },
    static fn(): bool => true,
    static fn(): bool => false,
    static fn(): bool => true,
    static fn() => 'saved-ok',
    static fn() => null,
    null,
    static fn(): bool => true
);
$assertSame('skipped', $mcCap['status'], '#35 rate cap skips sending');
$assertSame('rate_capped', $mcCap['error_message'], '#35 records rate_capped reason');
$assertSame(0, $capSent, '#35 rate cap does not invoke sender');

// Already claimed CDR does not send
$dupSent = 0;
$mcDup = MissedCallResponderHelper::processCandidateCdr(
    $cdrRow,
    static function () use (&$dupSent): string { $dupSent++; return json_encode(['statusCode' => 200]); },
    static fn(): bool => false,
    static fn(): bool => false,
    static fn(): bool => true,
    static fn() => 'saved-ok',
    static fn() => null
);
$assertSame(false, $mcDup['claimed'], '#35 duplicate claim returns claimed=false');
$assertSame(0, $dupSent, '#35 duplicate claim never invokes sender');

// Ownership revoked fails without sending
$ownSent = 0;
$mcOwn = MissedCallResponderHelper::processCandidateCdr(
    $cdrRow,
    static function () use (&$ownSent): string { $ownSent++; return json_encode(['statusCode' => 200]); },
    static fn(): bool => true,
    static fn(): bool => false,
    static fn(): bool => false,
    static fn() => 'saved-ok',
    static fn() => null
);
$assertSame('failed', $mcOwn['status'], '#35 revoked ownership fails cleanly');
$assertSame(0, $ownSent, '#35 revoked ownership never invokes sender');

// Anonymous caller is claimed & logged as skipped (never re-scanned every minute)
$anonClaimed = 0;
$mcAnon = MissedCallResponderHelper::processCandidateCdr(
    array_merge($cdrRow, ['caller_id_number' => 'anonymous']),
    static fn(): string => json_encode(['statusCode' => 200]),
    static function () use (&$anonClaimed): bool { $anonClaimed++; return true; },
    static fn(): bool => false,
    static fn(): bool => true,
    static fn() => 'saved-ok',
    static fn() => null
);
$assertSame(1, $anonClaimed, '#35 anonymous caller still claims log row so it is not re-scanned');
$assertSame('skipped', $mcAnon['status'], '#35 anonymous caller returns skipped');
$assertSame('anonymous_caller', $mcAnon['error_message'], '#35 anonymous caller logs anonymous_caller');

// Empty reply body skips cleanly without invoking sender
$emptySent = 0;
$mcEmpty = MissedCallResponderHelper::processCandidateCdr(
    array_merge($cdrRow, ['custom_message' => '   ']),
    static function () use (&$emptySent): string { $emptySent++; return json_encode(['statusCode' => 200]); },
    static fn(): bool => true,
    static fn(): bool => false,
    static fn(): bool => true,
    static fn() => 'saved-ok',
    static fn() => null
);
$assertSame('skipped', $mcEmpty['status'], '#35 empty reply body returns skipped');
$assertSame('empty_reply_body', $mcEmpty['error_message'], '#35 empty reply body logs empty_reply_body');
$assertSame(0, $emptySent, '#35 empty reply body never invokes sender');

// Non-2xx send returns failed & updates status to false
$failStatuses = [];
$mc502 = MissedCallResponderHelper::processCandidateCdr(
    $cdrRow,
    static fn(): string => json_encode(['statusCode' => 502, 'ReasonPhrase' => 'Bad Gateway']),
    static fn(): bool => true,
    static fn(): bool => false,
    static fn(): bool => true,
    static fn() => 'saved-ok',
    static function (string $uuid, bool $ok, string $dom) use (&$failStatuses): void {
        $failStatuses[] = [$ok, $dom];
    }
);
$assertSame('failed', $mc502['status'], '#35 non-2xx send marks failed');
$assertSame([[false, 'dom-1']], $failStatuses, '#35 non-2xx send persists delivered=false');

// OutgoingSMS returning false fails cleanly without invoking sender
$saveFalseSent = 0;
$mcSaveFalse = MissedCallResponderHelper::processCandidateCdr(
    $cdrRow,
    static function () use (&$saveFalseSent): string { $saveFalseSent++; return json_encode(['statusCode' => 200]); },
    static fn(): bool => true,
    static fn(): bool => false,
    static fn(): bool => true,
    static fn() => false,
    static fn() => null
);
$assertSame('failed', $mcSaveFalse['status'], '#35 OutgoingSMS=false fails cleanly');
$assertSame(0, $saveFalseSent, '#35 OutgoingSMS=false never invokes sender');

// Thrown sender exception is caught cleanly & updates status to false
$excStatuses = [];
$mcExc = MissedCallResponderHelper::processCandidateCdr(
    $cdrRow,
    static function (): string { throw new \RuntimeException('gateway boom'); },
    static fn(): bool => true,
    static fn(): bool => false,
    static fn(): bool => true,
    static fn() => 'saved-ok',
    static function (string $uuid, bool $ok, string $dom) use (&$excStatuses): void {
        $excStatuses[] = [$ok, $dom];
    }
);
$assertSame('failed', $mcExc['status'], '#35 thrown sender exception caught cleanly');
$assertSame([[false, 'dom-1']], $excStatuses, '#35 thrown sender exception persists delivered=false');

// Non-string local_number never throws TypeError
$mcNonStr = MissedCallResponderHelper::processCandidateCdr(
    array_merge($cdrRow, ['local_number' => 12345]),
    static fn(): string => json_encode(['statusCode' => 200]),
    static fn(): bool => true,
    static fn(): bool => false,
    static fn(): bool => true,
    static fn() => 'saved-ok',
    static fn() => null
);
$assertSame(false, $mcNonStr['claimed'], '#35 non-string local_number returns cleanly without TypeError');

$mcWorkerSrc = file_get_contents(__DIR__ . '/../scripts/process-missed-call-responses.php');
$assertSame(true, str_contains($mcWorkerSrc, "PHP_SAPI !== 'cli'"), '#35 worker enforces CLI-only execution');
$assertSame(true, str_contains($mcWorkerSrc, 'dirname(__DIR__, 3)'), '#35 worker resolves FusionPBX root explicitly for CLI');
$assertSame(true, str_contains($mcWorkerSrc, 'pg_try_advisory_lock'), '#35 worker takes PostgreSQL advisory lock');
$assertSame(true, str_contains($mcWorkerSrc, 'markStuckProcessingFailedSql'), '#35 worker sweeps stuck processing rows');
$assertSame(true, str_contains($mcWorkerSrc, 'pruneOldLogRowsSql'), '#35 worker prunes old log rows');
$assertSame(true, str_contains($mcWorkerSrc, 'exit(1)'), '#35 worker exits non-zero on query errors');

$mcEndpointSrc = file_get_contents(__DIR__ . '/../missed-call-auto-response.php');
$assertSame(true, str_contains($mcEndpointSrc, 'MissedCallResponderHelper::isJsonContentType'), '#35 endpoint uses exact JSON media-type check');
$assertSame(true, str_contains($mcEndpointSrc, 'isKeywordAutoResponseTemplate'), '#35 endpoint rejects keyword templates');
$assertSame(true, str_contains($mcEndpointSrc, 'template_missing'), '#35 endpoint returns template_missing flag');

// ---- VoicemailAutoProvisioner (#53) & UnansweredAlertHelper (#54) ----
require_once __DIR__ . '/../src/LocalNumber.php';
require_once __DIR__ . '/../src/VoicemailAutoProvisioner.php';
require_once __DIR__ . '/../src/UnansweredAlertHelper.php';

$assertSame(true, VoicemailAutoProvisioner::isEmailSendSuccess(true), '#53 isEmailSendSuccess accepts boolean true');
$assertSame(true, VoicemailAutoProvisioner::isEmailSendSuccess('Added to queue'), '#53 isEmailSendSuccess accepts FusionPBX Added to queue string');
$assertSame(false, VoicemailAutoProvisioner::isEmailSendSuccess('SQLSTATE[23505]: duplicate key'), '#53 isEmailSendSuccess rejects SQL error strings');
$assertSame(false, VoicemailAutoProvisioner::isEmailSendSuccess(false), '#53 isEmailSendSuccess rejects boolean false');
$assertSame(false, VoicemailAutoProvisioner::isEmailSendSuccess(''), '#53 isEmailSendSuccess rejects empty string');

$assertSame(['alice@example.com', 'bob@example.com'], VoicemailAutoProvisioner::parseValidEmails('alice@example.com; bob@example.com, ALICE@example.com'), '#53 parses, trims, deduplicates valid voicemail emails');
$assertSame([], VoicemailAutoProvisioner::parseValidEmails("bad@example.com\r\nBcc: evil@example.com"), '#53 rejects CR/LF header injection in voicemail_mail_to');
$assertSame([], VoicemailAutoProvisioner::parseValidEmails('not-an-email'), '#53 rejects malformed voicemail email');

$vmCandSql = VoicemailAutoProvisioner::findVoicemailCandidateSql();
$assertSame(true, str_contains($vmCandSql, 'INNER JOIN v_destinations vd'), '#53 candidate query requires enabled v_destinations in same domain_uuid');
$assertSame(true, str_contains($vmCandSql, 'vd.domain_uuid = e.domain_uuid'), '#53 candidate query blocks cross-tenant caller ID capture');
$assertSame(true, str_contains($vmCandSql, "e.enabled = 'true'"), '#53 candidate query uses text-and-bool-safe enabled check');

$welcome = VoicemailAutoProvisioner::buildWelcomeEmail('customer.callpipe.com', '12065550100', '14255550199', 'Hi <script>alert(1)</script>');
$assertSame(true, str_contains($welcome['subject'], '(425) 555-0199'), '#53 welcome email subject formats sender');
$assertSame(false, str_contains($welcome['subject'], "\xE2\x80\x94"), '#53 welcome email subject uses plain ASCII hyphen for ISO-8859-1 safety');
$assertSame(false, str_contains($welcome['html'], '<script>'), '#53 welcome email HTML-escapes SMS preview');
$assertSame(true, str_contains($welcome['html'], 'https://customer.callpipe.com/app/webtexting/threadlist.php'), '#53 welcome email includes Web Texting link');

// Ambiguous match (>1 extensions share caller ID) must NEVER auto-register
$ambigDb = new class {
    public function select($sql, $params, $mode) {
        return [
            ['extension_uuid' => 'e1', 'domain_uuid' => 'd1', 'extension' => '101', 'domain_name' => 'a.test', 'voicemail_mail_to' => 'a@a.test'],
            ['extension_uuid' => 'e2', 'domain_uuid' => 'd1', 'extension' => '102', 'domain_name' => 'a.test', 'voicemail_mail_to' => 'b@a.test'],
        ];
    }
};
$ambigRes = VoicemailAutoProvisioner::tryAutoRegister('12065550100', '14255550199', 'Hello', $ambigDb, true);
$assertSame(null, $ambigRes, '#53 ambiguous DID (>1 extension match) does not auto-register');

// Opt-in feature flag off by default: never auto-registers when setting is disabled
$offDb = new class {
    public function select($sql, $params, $mode) {
        if ($mode === 'all') {
            return [[
                'extension_uuid' => 'ext-vm-1',
                'domain_uuid' => 'dom-vm-1',
                'extension' => '101',
                'domain_name' => 'cust.callpipe.com',
                'voicemail_mail_to' => 'owner@cust.test',
            ]];
        }
        return null;
    }
};
$assertSame(null, VoicemailAutoProvisioner::tryAutoRegister('(206) 555-0100', '425-555-0199', 'Hi', $offDb), '#53 opt-in setting defaults to off');

// Unique match with feature enabled returns properly initialized LocalNumber + deferred welcomeEmail
$uniqDb = new class {
    public int $calls = 0;
    public function select($sql, $params, $mode) {
        $this->calls++;
        if ($this->calls === 1) {
            return [[
                'extension_uuid' => 'ext-vm-1',
                'domain_uuid' => 'dom-vm-1',
                'extension' => '101',
                'domain_name' => 'cust.callpipe.com',
                'voicemail_mail_to' => 'owner@cust.test',
            ]];
        }
        return ['phone_number' => '12065550100', 'extension_uuid' => 'ext-vm-1', 'domain_uuid' => 'dom-vm-1'];
    }
};
$uniqRes = VoicemailAutoProvisioner::tryAutoRegister('(206) 555-0100', '425-555-0199', 'Are you open today?', $uniqDb, true);
$assertSame(true, is_array($uniqRes) && ($uniqRes['destination'] ?? null) instanceof LocalNumber, '#53 unique match returns initialized LocalNumber');
$assertSame('ext-vm-1', $uniqRes['destination']->extensionUUID ?? null, '#53 LocalNumber carries extensionUUID');
$assertSame('101', $uniqRes['destination']->extension ?? null, '#53 LocalNumber carries extension');
$assertSame('dom-vm-1', $uniqRes['destination']->domainUUID ?? null, '#53 LocalNumber carries domainUUID');
$assertSame('cust.callpipe.com', $uniqRes['destination']->domainName ?? null, '#53 LocalNumber carries domainName');
$assertSame('owner@cust.test', $uniqRes['welcomeEmail']['recipients'] ?? null, '#53 welcomeEmail targets voicemail_mail_to');

$dispatched = [];
$assertSame(true, VoicemailAutoProvisioner::dispatchWelcomeEmail(
    $uniqRes['welcomeEmail'],
    static function (string $dom, string $rcpt, string $subj, string $html) use (&$dispatched) {
        $dispatched[] = [$dom, $rcpt];
        return 'Added to queue';
    }
), '#53 dispatchWelcomeEmail accepts Added to queue');
$assertSame(false, VoicemailAutoProvisioner::dispatchWelcomeEmail(
    $uniqRes['welcomeEmail'],
    static fn() => 'SQL error: permission denied'
), '#53 dispatchWelcomeEmail rejects error string');

// #54 UnansweredAlertHelper validation, SQL & processor
$assertSame(true, UnansweredAlertHelper::isJsonContentType('application/json; charset=utf-8'), '#54 isJsonContentType accepts application/json');
$assertSame(false, UnansweredAlertHelper::isJsonContentType('text/plain; a=application/json'), '#54 isJsonContentType rejects CSRF bypass');
$assertSame(true, UnansweredAlertHelper::isEmailSendSuccess(true), '#54 isEmailSendSuccess accepts true');
$assertSame(true, UnansweredAlertHelper::isEmailSendSuccess('Added to queue'), '#54 isEmailSendSuccess accepts Added to queue');
$assertSame(false, UnansweredAlertHelper::isEmailSendSuccess('ERROR: insert failed'), '#54 isEmailSendSuccess rejects SQL error string');
$assertSame(false, UnansweredAlertHelper::validateSettingsPayload(['enabled' => true, 'email_address' => '', 'delay_minutes' => 15, 'cooldown_minutes' => 60], '12065550100')['ok'], '#54 requires valid email when enabled');
$assertSame(false, UnansweredAlertHelper::validateSettingsPayload(['enabled' => true, 'email_address' => "a@b.com\r\nX: y", 'delay_minutes' => 15, 'cooldown_minutes' => 60], '12065550100')['ok'], '#54 rejects CR/LF in alert email');
$assertSame(false, UnansweredAlertHelper::validateSettingsPayload(['enabled' => true, 'email_address' => 'a@b.com', 'delay_minutes' => 2, 'cooldown_minutes' => 60], '12065550100')['ok'], '#54 rejects delay < 5 min');
$assertSame(false, UnansweredAlertHelper::validateSettingsPayload(['enabled' => true, 'email_address' => 'a@b.com', 'delay_minutes' => 1440, 'cooldown_minutes' => 60], '12065550100')['ok'], '#54 rejects delay > 720 min so it never collides with 24h lookback');
$uaOk = UnansweredAlertHelper::validateSettingsPayload(['enabled' => true, 'email_address' => 'team@example.com', 'delay_minutes' => 15, 'cooldown_minutes' => 60], '(206) 555-0100');
$assertSame(true, $uaOk['ok'], '#54 accepts valid settings payload');
$assertSame('12065550100', $uaOk['local_number'] ?? null, '#54 canonicalizes local_number');

$uaSql = UnansweredAlertHelper::findUnansweredInboundMessagesSql();
$assertSame(true, str_contains($uaSql, 'DISTINCT ON (m.domain_uuid, s.extension_uuid, s.local_number, m.from_number)'), '#54 query deduplicates per conversation');
$assertSame(true, str_contains($uaSql, 'COALESCE(s.enabled_at, s.updated_at)'), '#54 query uses enabled_at so edits do not drop pending alerts');
$assertSame(true, str_contains($uaSql, 'm.from_number <> m.to_number'), '#54 query excludes self-sent texts');
$assertSame(true, str_contains($uaSql, "m.from_number ~ '^1[2-9][0-9]{2}[2-9][0-9]{6}$'"), '#54 query excludes short-code 2FA senders');
$assertSame(true, str_contains($uaSql, 't.archived_at IS NULL'), '#54 query excludes archived threads');
$assertSame(true, str_contains($uaSql, 't.deleted_at IS NULL'), '#54 query excludes soft-deleted threads');
$assertSame(true, str_contains($uaSql, 'webtexting_threads_last_seen ls'), '#54 query excludes already-seen threads');
$assertSame(true, str_contains($uaSql, 'NOT EXISTS'), '#54 query excludes messages already answered by an outgoing reply');
$assertSame(true, str_contains(UnansweredAlertHelper::cooldownCheckSql(60), "status IN ('sent', 'processing')"), '#54 cooldown SQL counts sent and processing');

$uaRow = [
    'message_uuid' => '550e8400-e29b-41d4-a716-446655440554',
    'domain_uuid' => 'dom-1',
    'extension_uuid' => 'ext-1',
    'local_number' => '12065550100',
    'remote_number' => '14255550199',
    'email_address' => 'team@example.com',
    'domain_name' => 'cust.callpipe.com',
    'message' => 'Hello, is anyone there?',
    'content_type' => 'text/plain',
    'delay_minutes' => 15,
    'cooldown_minutes' => 60,
];
$uaEmails = [];
$uaRes = UnansweredAlertHelper::processCandidateMessage(
    $uaRow,
    static function (string $dom, string $rcpt, string $subj, string $html) use (&$uaEmails) {
        $uaEmails[] = [$dom, $rcpt, $subj, $html];
        return 'Added to queue';
    },
    static fn(): bool => true,
    static fn(): bool => false
);
$assertSame('sent', $uaRes['status'], '#54 processCandidateMessage records sent on Added to queue');
$assertSame(1, count($uaEmails), '#54 invokes email sender once');
$assertSame(true, str_contains($uaEmails[0][3] ?? '', 'Do not reply directly to this reminder email'), '#54 alert email clarifies not to reply to reminder directly');

// SQL error string from email::send() MUST be recorded as failed, NOT sent
$uaSqlErr = UnansweredAlertHelper::processCandidateMessage(
    $uaRow,
    static fn() => 'SQLSTATE[42P01]: relation does not exist',
    static fn(): bool => true,
    static fn(): bool => false
);
$assertSame('failed', $uaSqlErr['status'], '#54 email::send() SQL error string recorded as failed');

$uaCool = UnansweredAlertHelper::processCandidateMessage(
    $uaRow,
    static fn() => 'Added to queue',
    static fn(): bool => true,
    static fn(): bool => true
);
$assertSame('skipped', $uaCool['status'], '#54 cooldown active skips alert');
$assertSame('cooldown_active', $uaCool['error_message'], '#54 logs cooldown_active');

$uaWorkerSrc = file_get_contents(__DIR__ . '/../scripts/process-unanswered-email-alerts.php');
$assertSame(true, str_contains($uaWorkerSrc, "PHP_SAPI !== 'cli'"), '#54 worker enforces CLI-only execution');
$assertSame(true, str_contains($uaWorkerSrc, 'pg_try_advisory_lock'), '#54 worker takes PostgreSQL advisory lock');
$assertSame(true, str_contains($uaWorkerSrc, 'WORKER_HEARTBEAT_SETTING'), '#54 worker records heartbeat in webtexting_settings');

$uaEndpointSrc = file_get_contents(__DIR__ . '/../unanswered-alerts.php');
$assertSame(true, str_contains($uaEndpointSrc, 'UnansweredAlertHelper::isJsonContentType'), '#54 endpoint enforces exact JSON media type');
$assertSame(true, str_contains($uaEndpointSrc, 'enabled_at'), '#54 endpoint preserves enabled_at on edits');
$assertSame(true, str_contains($uaEndpointSrc, 'worker_last_run_at'), '#54 endpoint exposes worker_last_run_at');

// ---- MessageSyncHelper (#106 Cross-Channel Sync, Non-Deleted Backfill & Synced Delete) ----
require_once __DIR__ . '/../src/MessageSyncHelper.php';

$assertSame(true, MessageSyncHelper::isJsonContentType('application/json; charset=utf-8'), '#106 isJsonContentType accepts application/json');
$assertSame(false, MessageSyncHelper::isJsonContentType('text/plain; a=application/json'), '#106 isJsonContentType rejects CSRF bypass');
$assertSame('tok-1', MessageSyncHelper::extractServiceToken(['HTTP_AUTHORIZATION' => 'Bearer tok-1']), '#106 extracts Bearer token');
$assertSame('tok-redir', MessageSyncHelper::extractServiceToken(['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer tok-redir']), '#106 extracts REDIRECT_HTTP_AUTHORIZATION fallback');
$assertSame('sec-2', MessageSyncHelper::extractServiceToken(['HTTP_X_CLIENT_SECRET' => 'sec-2']), '#106 extracts X-Client-Secret header');
$assertSame(null, MessageSyncHelper::extractServiceToken([]), '#106 returns null when no service token');
$assertSame(true, MessageSyncHelper::verifyServiceToken('secret123', 'secret123'), '#106 verifies matching token');
$assertSame(false, MessageSyncHelper::verifyServiceToken('', 'secret123'), '#106 fails closed on empty expected token');
$assertSame(false, MessageSyncHelper::verifyServiceToken('secret123', 'wrong'), '#106 rejects mismatched token');
$assertSame(false, MessageSyncHelper::isDbError(false, ['code' => '200']), '#106 treats 0-row false with code 200 as not-found (not 500)');
$assertSame(true, MessageSyncHelper::isDbError(false, ['code' => '500', 'message' => 'SQLSTATE']), '#106 detects real DB error');

$sinceNull = MessageSyncHelper::parseSinceCursor('');
$assertSame(true, $sinceNull['ok'] && $sinceNull['utc'] === null, '#106 empty since returns null utc');
$sinceNoTz = MessageSyncHelper::parseSinceCursor('2026-12-25T10:00:00');
$assertSame(false, $sinceNoTz['ok'], '#106 rejects since without timezone');
$sinceLoose = MessageSyncHelper::parseSinceCursor('yesterday Z');
$assertSame(false, $sinceLoose['ok'], '#106 rejects loose relative timestamp yesterday Z');
$sinceOffset = MessageSyncHelper::parseSinceCursor('2026-12-25T10:00:00-08:00');
$assertSame(true, $sinceOffset['ok'], '#106 accepts since with explicit timezone offset');
$assertSame('2026-12-25T18:00:00.000000Z', $sinceOffset['utc'] ?? null, '#106 normalizes since to UTC with microseconds');

$assertSame(1, MessageSyncHelper::clampLimit(0), '#106 clamps limit min to 1');
$assertSame(200, MessageSyncHelper::clampLimit(999), '#106 clamps limit max to 200');
$assertSame(100, MessageSyncHelper::clampLimit('bad'), '#106 defaults non-numeric limit to 100');

$syncSql = MessageSyncHelper::buildBackfillMessagesSql(true, true, 50);
$assertSame(true, str_contains($syncSql, 'AND NOT EXISTS'), '#106 backfill SQL uses NOT EXISTS (safe against duplicate thread rows)');
$assertSame(true, str_contains($syncSql, "m.start_stamp <= (t.deleted_at AT TIME ZONE 'UTC')"), '#106 backfill SQL strictly excludes messages at/before deleted_at');
$assertSame(true, str_contains($syncSql, 'm.message_uuid > :after_uuid::uuid'), '#106 backfill SQL uses deterministic keyset pagination');
$assertSame(true, str_contains($syncSql, 'LIMIT 51'), '#106 backfill SQL fetches limit+1 for has_more');
$delSql = MessageSyncHelper::buildDeletedThreadsSql(true);
$assertSame(true, str_contains($delSql, 'deleted_at >= :since_utc::timestamptz'), '#106 deleted tombstones SQL filters by since');
$assertSame(true, str_contains($delSql, 'AS revived'), '#106 deleted tombstones SQL exposes revived flag');

$delDto = MessageSyncHelper::formatDeletedThreadRow([
    'thread_uuid' => 't-1',
    'local_number' => '12065550100',
    'remote_number' => '14255550199',
    'group_uuid' => null,
    'deleted_at' => '2026-12-25T10:00:00.000000Z',
    'last_message' => '2026-12-25T10:05:00.000000Z',
    'revived' => 't',
]);
$assertSame(true, $delDto['revived'], '#106 formatDeletedThreadRow normalizes revived=t to true');

$syncDto = MessageSyncHelper::formatMessageRow([
    'message_uuid' => 'm-1',
    'direction' => 'outgoing',
    'from_number' => '12065550100',
    'to_number' => '14255550199',
    'group_uuid' => null,
    'group_members' => '12065550100, 14255550199',
    'content_type' => 'text/plain',
    'message' => 'Sent from web or email',
    'delivered' => 't',
    'sent_at' => '2026-12-25T18:00:00.000000Z',
], ['filename' => 'photo.jpg', 'content_type' => 'image/jpeg', 'size' => 1234, 'url' => 'https://example.com/signed']);
$assertSame('14255550199', $syncDto['remote_number'], '#106 outgoing message computes remote_number = to_number');
$assertSame(true, $syncDto['delivered'], '#106 normalizes postgres t boolean to true');
$assertSame(['12065550100', '14255550199'], $syncDto['group_members'], '#106 parses group_members list');
$assertSame('photo.jpg', $syncDto['media']['filename'] ?? null, '#106 carries structured media metadata');

$syncEndpointSrc = file_get_contents(__DIR__ . '/../sync-messages.php');
$assertSame(true, str_contains($syncEndpointSrc, 'MessageSyncHelper::SYNC_SECRET_SETTING'), '#106 endpoint uses dedicated webtexting_sync_token (not carrier inbound token)');
$assertSame(true, str_contains($syncEndpointSrc, 'MessageSyncHelper::isDbError'), '#106 endpoint distinguishes 404 from 500 DB errors');
$assertSame(true, str_contains($syncEndpointSrc, 'LEAST(:watermark_utc::timestamptz, NOW())'), '#106 endpoint supports clamped client delete watermark');
$assertSame(true, str_contains($syncEndpointSrc, 'INSERT INTO webtexting_threads'), '#106 endpoint inserts tombstone when deleting unmatched remote_number/group_uuid');
$assertSame(true, str_contains($syncEndpointSrc, 'MessageSyncHelper::isJsonContentType'), '#106 endpoint enforces exact JSON media type on POST');
$assertSame(true, str_contains($syncEndpointSrc, 'CPIM::fromString'), '#106 endpoint parses CPIM via CPIM::fromString');
$assertSame(true, str_contains($syncEndpointSrc, 'S3Helper::GetDownloadURL'), '#106 endpoint re-signs CPIM media URLs on read');

$secretsSrc = file_get_contents(__DIR__ . '/../src/WebtextingSecrets.php');
$assertSame(true, str_contains($secretsSrc, "'webtexting_sync_token'"), '#106 WebtextingSecrets loads dedicated webtexting_sync_token');

$threadActionSrc = file_get_contents(__DIR__ . '/../thread-action.php');
$assertSame(true, str_contains($threadActionSrc, 'MessageSyncHelper::isJsonContentType'), '#106 thread-action.php tightened to exact JSON media type');

if ($failures > 0) {
    fwrite(STDERR, sprintf("FAILED: %d failures, %d passed\n", $failures, $passed));
    exit(1);
}

echo sprintf("OK: %d Canonical + AdminRouting + MessageSearch + ThreadLifecycle + EmailReply + UploadHelper + Dashboard + OutboundDelivery + KeywordAutoResponder + ScheduledMessages + MissedCallResponder + VoicemailAutoProvisioner + UnansweredAlerts + MessageSync assertions passed (PHP %s)\n", $passed, PHP_VERSION);
