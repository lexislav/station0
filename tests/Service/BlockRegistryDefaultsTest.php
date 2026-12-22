<?php

declare(strict_types=1);

namespace Station0\Tests\Service;

use PHPUnit\Framework\TestCase;
use Station0\Tests\Support\BlockFixtures;

final class BlockRegistryDefaultsTest extends TestCase
{
    private BlockFixtures $fx;

    protected function setUp(): void
    {
        $this->fx = new BlockFixtures();
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    public function testTextDefaultsMatchHistoricEmptyBlock(): void
    {
        $this->fx->addBlock('text', "fields:\n  body:\n    type: textarea\n    label: Text\n");

        self::assertSame(
            ['type' => 'text', 'body' => ''],
            $this->fx->registry()->defaults('text'),
        );
    }

    public function testSchemaDefaultsArePopulatedPerType(): void
    {
        $this->fx->addBlock(
            'gallery',
            "label: Gallery\n"
            . "fields:\n"
            . "  columns:\n    type: number\n    default: 3\n"
            . "  heading:\n    type: text\n"
            . "  framed:\n    type: boolean\n    default: true\n"
            . "  size:\n    type: select\n    options: [s, m, l]\n"
            . "  images:\n    type: list\n    item:\n      src:\n        type: image\n",
        );

        self::assertSame(
            [
                'type'    => 'gallery',
                'columns' => 3,       // explicit default
                'heading' => '',      // scalar with no default
                'framed'  => true,    // boolean default
                'size'    => 's',     // select falls back to first option
                'images'  => [],      // list starts empty
            ],
            $this->fx->registry()->defaults('gallery'),
        );
    }

    public function testUnknownTypeYieldsBareBlock(): void
    {
        self::assertSame(['type' => 'mystery'], $this->fx->registry()->defaults('mystery'));
    }

    public function testInfoFieldsGetNoDefault(): void
    {
        $this->fx->addBlock('note', "fields:\n  howto:\n    type: info\n    text: Read me\n  body:\n    type: text\n");

        self::assertSame(['type' => 'note', 'body' => ''], $this->fx->registry()->defaults('note'));
    }

    /** A schema may list its fields (`- {name: …}`) instead of keying them by name. */
    public function testListFormSchemaSeedsTheSameBlock(): void
    {
        $this->fx->addBlock('dict', "fields:\n  title: { type: text, default: Hi }\n  rows: { type: list, item: { a: { type: text } } }\n");
        $this->fx->addBlock('list', "fields:\n  - { name: title, type: text, default: Hi }\n  - { name: rows, type: list, item: [{ name: a, type: text }] }\n");
        $registry = $this->fx->registry();
        self::assertSame(['type' => 'dict', 'title' => 'Hi', 'rows' => []], $registry->defaults('dict'));
        self::assertSame(['type' => 'list', 'title' => 'Hi', 'rows' => []], $registry->defaults('list'));
        $fields = \Station0\Support\FieldSchema::normalize($registry->schema('list')['fields']);
        self::assertSame(['title', 'rows'], array_column($fields, 'name'));
        self::assertSame('a', $fields[1]['item_fields'][0]['name']);
    }
}
