<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/Canonical.php';

final class CanonicalTest extends TestCase
{
    public function testSharedWireCanonicalizationVectors(): void
    {
        $raw = file_get_contents(__DIR__ . '/vectors/numbers.json');
        $this->assertNotFalse($raw, 'Failed to read shared test vectors');
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        foreach ($data['wire_canonicalization'] as $case) {
            $actual = Canonical::wire($case['input']);
            $this->assertSame(
                $case['expected'],
                $actual,
                sprintf('Input %s (%s): expected %s, got %s', $case['input'], $case['note'], $case['expected'], var_export($actual, true))
            );
        }
    }

    public function testNullEmptyNbspAndUrlEncodedWhitespace(): void
    {
        $this->assertNull(Canonical::wire(null));
        $this->assertSame('', Canonical::wire(''));
        $this->assertSame('12068588757', Canonical::wire("\u{00A0}206-858-8757\u{00A0}"));
        $this->assertSame('12068588757', Canonical::wire('2068588757%20'));
        $this->assertSame('206+8588757', Canonical::wire('206+8588757'));
    }

    public function testWireListHandlesNullMissingAndArray(): void
    {
        $this->assertSame([], Canonical::wireList(null));
        $this->assertSame([], Canonical::wireList(''));
        $this->assertSame([], Canonical::wireList([]));
        $this->assertSame(
            ['12068588757', '14253338358', '22395'],
            Canonical::wireList(['(206) 858-8757', '+1 425-333-8358', '22395'])
        );
    }
}
