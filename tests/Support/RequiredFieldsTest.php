<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PHPUnit\Framework\TestCase;
use Station0\Support\FieldSchema;
use Station0\Support\RequiredFields;

final class RequiredFieldsTest extends TestCase
{
    /** @return list<array<string, mixed>> */
    private static function fields(): array
    {
        return FieldSchema::normalize([
            'howto'   => ['type' => 'info', 'required' => true, 'text' => 'never counts'],
            'summary' => ['type' => 'text', 'label' => 'Summary', 'required' => true],
            'price'   => ['type' => 'number', 'label' => 'Price', 'required' => true],
            'agree'   => ['type' => 'boolean', 'label' => 'Agree', 'required' => true],
            'cat'     => ['type' => 'select', 'label' => 'Category', 'required' => true, 'translate' => false],
            'note'    => ['type' => 'text', 'label' => 'Note'],
            'images'  => ['type' => 'list', 'label' => 'Images', 'min' => 2, 'item' => [
                'src' => ['type' => 'image', 'label' => 'Image', 'required' => true, 'translate' => false],
                'alt' => ['type' => 'text', 'label' => 'Alt text', 'required' => true],
            ]],
            'tags'    => ['type' => 'list', 'label' => 'Tags', 'required' => true],
        ]);
    }

    public function testAppliesOnlyToPublished(): void
    {
        self::assertTrue(RequiredFields::applies('published'));
        self::assertFalse(RequiredFields::applies('draft'));
        self::assertFalse(RequiredFields::applies('archived'));
        self::assertFalse(RequiredFields::applies(null));
    }

    public function testComplete(): void
    {
        self::assertSame([], RequiredFields::missing(self::fields(), [
            'summary' => 'x', 'price' => 0, 'agree' => true, 'cat' => 'news',
            'images'  => [['src' => 'a.jpg', 'alt' => 'A'], ['src' => 'b.jpg', 'alt' => 'B']],
            'tags'    => ['one'],
        ]));
    }

    public function testMissingValues(): void
    {
        $missing = RequiredFields::missing(self::fields(), [
            'summary' => '   ', 'price' => null, 'agree' => false, 'cat' => '',
            'images'  => [['src' => 'a.jpg', 'alt' => '']],
            'tags'    => [],
        ]);
        self::assertSame([
            ['field' => 'summary', 'label' => 'Summary'],
            ['field' => 'price', 'label' => 'Price'],
            ['field' => 'agree', 'label' => 'Agree'],
            ['field' => 'cat', 'label' => 'Category'],
            ['field' => 'images', 'label' => 'Images', 'min' => 2],
            ['field' => 'images', 'label' => 'Images', 'item' => 1, 'sub' => 'Alt text'],
            ['field' => 'tags', 'label' => 'Tags', 'min' => 1],
        ], $missing);
    }

    public function testStoredStringsAndLowerCasedKeys(): void
    {
        $fields = FieldSchema::normalize([
            'heroImage' => ['type' => 'image', 'required' => true],
            'agree'     => ['type' => 'boolean', 'required' => true],
        ]);
        // Front matter keys are lower-cased; collection booleans are 'true' / 'false'.
        self::assertSame([], RequiredFields::missing($fields, ['heroimage' => 'a.jpg', 'agree' => 'true']));
        self::assertSame(
            [['field' => 'agree', 'label' => 'agree']],
            RequiredFields::missing($fields, ['heroimage' => 'a.jpg', 'agree' => 'false']),
        );
    }

    public function testSkipSharedLeavesTranslateFalseToTheDefaultLanguage(): void
    {
        $missing = RequiredFields::missing(self::fields(), [
            'summary' => 'x', 'price' => 1, 'agree' => true, 'cat' => '',
            'images'  => [['src' => '', 'alt' => 'A'], ['src' => '', 'alt' => 'B']],
            'tags'    => ['t'],
        ], true);
        self::assertSame([], $missing);
    }

    public function testBlocks(): void
    {
        $schemas = [
            'gallery' => ['label' => 'Gallery', 'fields' => FieldSchema::normalize([
                'images' => ['type' => 'list', 'label' => 'Images', 'item' => [
                    'alt' => ['type' => 'text', 'label' => 'Alt text', 'required' => true],
                ]],
            ])],
        ];
        $missing = RequiredFields::missingInBlocks(
            [['type' => 'text', 'body' => ''], ['type' => 'gallery', 'images' => [['alt' => 'ok'], ['alt' => '']]], ['type' => 'gone']],
            static fn (string $type): ?array => $schemas[$type] ?? null,
        );
        self::assertSame([
            ['field' => 'images', 'label' => 'Images', 'item' => 2, 'sub' => 'Alt text', 'block' => 2, 'blockLabel' => 'Gallery'],
        ], $missing);
    }

    public function testMinItems(): void
    {
        self::assertSame(0, RequiredFields::minItems(['type' => 'list']));
        self::assertSame(1, RequiredFields::minItems(['type' => 'list', 'required' => true]));
        self::assertSame(3, RequiredFields::minItems(['type' => 'list', 'min' => 3]));
        self::assertFalse(RequiredFields::isRequired(['type' => 'info', 'required' => true]));
    }
}
