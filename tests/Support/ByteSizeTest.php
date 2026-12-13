<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PHPUnit\Framework\TestCase;
use Station0\Support\ByteSize;

final class ByteSizeTest extends TestCase
{
    public function testParsesWhatSchemasWrite(): void
    {
        self::assertSame(45 * 1048576, ByteSize::parse('45MB'));
        self::assertSame(45 * 1048576, ByteSize::parse('45 mb'));
        self::assertSame(45 * 1048576, ByteSize::parse('45M'));
        self::assertSame(45 * 1048576, ByteSize::parse('45MiB'));
        self::assertSame(512 * 1024, ByteSize::parse('512KB'));
        self::assertSame((int) (1.5 * 1073741824), ByteSize::parse('1.5GB'));
        self::assertSame((int) (2.5 * 1048576), ByteSize::parse('2,5 MB'));
        self::assertSame(20000000, ByteSize::parse('20000000'));
        self::assertSame(1234, ByteSize::parse(1234));
        self::assertSame(100, ByteSize::parse('100B'));
    }

    public function testUnreadableIsNull(): void
    {
        foreach ([null, '', 'big', '-5MB', '0', 0, '5 TB', [], true] as $v) {
            self::assertNull(ByteSize::parse($v), var_export($v, true));
        }
    }

    public function testFormats(): void
    {
        self::assertSame('45 MB', ByteSize::format(45 * 1048576));
        self::assertSame('8 MB', ByteSize::format(8 * 1048576));
        self::assertSame('1.5 GB', ByteSize::format((int) (1.5 * 1073741824)));
        self::assertSame('2.5 MB', ByteSize::format((int) (2.5 * 1048576)));
        self::assertSame('3 kB', ByteSize::format(3 * 1024));
        self::assertSame('1 kB', ByteSize::format(10));
    }
}
