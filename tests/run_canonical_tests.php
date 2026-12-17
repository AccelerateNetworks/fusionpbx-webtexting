<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Canonical.php';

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

if ($failures > 0) {
    fwrite(STDERR, sprintf("FAILED: %d failures, %d passed\n", $failures, $passed));
    exit(1);
}

echo sprintf("OK: %d Canonical assertions passed (PHP %s)\n", $passed, PHP_VERSION);
