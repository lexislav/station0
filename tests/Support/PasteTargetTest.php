<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PHPUnit\Framework\TestCase;
use Station0\Support\FieldSchema;
use Station0\Support\PasteTarget;

final class PasteTargetTest extends TestCase
{
    private const GALLERY = [
        'columns' => ['type' => 'number'],
        'images'  => ['type' => 'list', 'item' => [
            'src'     => ['type' => 'image'],
            'caption' => ['type' => 'text'],
            'alt'     => ['type' => 'text'],
        ]],
    ];

    private static function of(mixed $paste, array $fields): ?array
    {
        return PasteTarget::of($paste, FieldSchema::normalize($fields));
    }

    public function testShortFormMapsByType(): void
    {
        $this->assertSame(['list' => 'images', 'src' => 'src', 'alt' => 'alt', 'caption' => 'caption'], self::of('images', self::GALLERY));
        $this->assertSame(['list' => null, 'src' => 'photo', 'alt' => null, 'caption' => 'caption'], self::of('images', [
            'photo' => ['type' => 'image'], 'caption' => ['type' => 'textarea'], 'alt' => ['type' => 'number'],
        ]), 'single image field; an `alt` that is no text field is left out');
        $this->assertNull(self::of('images', ['body' => ['type' => 'text']]), 'no image field');
    }

    public function testNoHintNoTarget(): void
    {
        $this->assertNull(self::of(null, self::GALLERY));
        $this->assertNull(self::of('text', self::GALLERY));
    }

    public function testLongFormNamesTheFields(): void
    {
        $fields = ['pics' => ['type' => 'list', 'item' => [
            'thumb' => ['type' => 'image'], 'file' => ['type' => 'image'], 'desc' => ['type' => 'text'],
        ]]];
        $this->assertSame(['list' => 'pics', 'src' => 'file', 'alt' => null, 'caption' => 'desc'],
            self::of(['images' => 'pics', 'src' => 'file', 'caption' => 'desc'], $fields));
        $this->assertNull(self::of(['images' => 'pics', 'src' => 'desc'], $fields), 'src is not an image');
        $this->assertNull(self::of(['images' => 'nope'], $fields), 'unknown field');
        $this->assertNull(self::of(['images' => 'pics', 'alt' => 'missing'], $fields), 'a named alt must exist');
        $this->assertSame(['list' => null, 'src' => 'hero', 'alt' => 'hero_alt', 'caption' => null],
            self::of(['images' => 'hero', 'alt' => 'hero_alt'], ['hero' => ['type' => 'image'], 'hero_alt' => ['type' => 'text']]));
    }
}
