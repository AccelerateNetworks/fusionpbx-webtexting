<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Canonical.php';
require_once __DIR__ . '/../src/AccelerateNetworks.php';
require_once __DIR__ . '/../src/MessageSearchHelper.php';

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

if ($failures > 0) {
    fwrite(STDERR, sprintf("FAILED: %d failures, %d passed\n", $failures, $passed));
    exit(1);
}

echo sprintf("OK: %d Canonical + AdminRouting + MessageSearch assertions passed (PHP %s)\n", $passed, PHP_VERSION);
