<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PHPUnit\Framework\TestCase;
use Station0\Support\SecretBox;

final class SecretBoxTest extends TestCase
{
    public function testSealsAndOpens(): void
    {
        $box    = new SecretBox(str_repeat('a1', 32));
        $sealed = $box->seal('JBSWY3DPEHPK3PXP');
        self::assertTrue(SecretBox::isSealed($sealed));
        self::assertStringNotContainsString('JBSWY3DPEHPK3PXP', $sealed);
        self::assertLessThanOrEqual(255, strlen($box->seal(str_repeat('A', 103))), 'fits Delight\'s seed column');
        self::assertNotSame($sealed, $box->seal('JBSWY3DPEHPK3PXP'), 'random nonce');
        self::assertSame('JBSWY3DPEHPK3PXP', $box->open($sealed));
    }

    public function testAnotherKeyOrDamageGivesNull(): void
    {
        $sealed = (new SecretBox(str_repeat('a1', 32)))->seal('secret');
        self::assertNull((new SecretBox(str_repeat('b2', 32)))->open($sealed));
        self::assertNull((new SecretBox(str_repeat('a1', 32), 'other-context'))->open($sealed), 'context separates uses');
        $box = new SecretBox(str_repeat('a1', 32));
        self::assertNull($box->open(substr($sealed, 0, -2) . 'AA'));
        self::assertNull($box->open('s0e1:%%%'));
        self::assertNull($box->open('JBSWY3DPEHPK3PXP'), 'plain text is not opened');
        self::assertFalse(SecretBox::isSealed('JBSWY3DPEHPK3PXP'));
    }

    public function testShortKeysAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SecretBox('short');
    }
}
