<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Station0\Support\TextState;

/** "This save changed nothing": what the content history counts as the same text. */
final class TextStateTest extends TestCase
{
    /** @return iterable<string, array{array, string, array, string, bool}> */
    public static function cases(): iterable
    {
        yield 'key order, ignored keys' => [['a' => '1', 'b' => 'x', 'updated' => '1'], '', ['b' => 'x', 'a' => '1', 'updated' => '2'], '', true];
        yield 'number and its text' => [['a' => 3], '', ['a' => '3'], '', true];
        yield 'absent and empty' => [[], '', ['a' => '', 'b' => [], 'c' => 'false', 'd' => null, 'e' => false], '', true];
        yield 'zero is a value' => [[], '', ['a' => '0'], '', false];
        yield 'line endings' => [['a' => "x\r\ny\r\n"], "One\r\n\r\nTwo", ['a' => "x\ny"], "One\n\nTwo\n", true];
        yield 'a changed field' => [['a' => 'x'], '', ['a' => 'y'], '', false];
        yield 'a new empty row' => [['a' => [['t' => 'x']]], '', ['a' => [['t' => 'x'], ['t' => '']]], '', false];
        yield 'rows swapped' => [['a' => ['x', 'y']], '', ['a' => ['y', 'x']], '', false];
        yield 'markdown and its text block' => [[], "# Hi\n\nText", [], "- type: text\n  body: |\n    # Hi\n\n    Text\n", true];
        yield 'nothing and an empty text block' => [[], '', [], "- type: text\n  body: ''\n", true];
        yield 'nothing and no blocks' => [[], '', [], '[]', true];
        yield 'markdown spelled otherwise' => [[], "* one\n* two\n\n__bold__", [], "- one\n- two\n\n**bold**", true];
        yield 'one word' => [[], 'Old text', [], 'New text', false];
        yield 'a space in code' => [[], "```\na  b\n```", [], "```\na b\n```", false];
        yield 'block keys filled in by the form' => [[], "- type: quote\n  text: Hi\n", [], "- text: Hi\n  type: quote\n  author: ''\n  points: []\n", true];
        yield 'block type' => [[], "- type: quote\n  text: Hi\n", [], "- type: note\n  text: Hi\n", false];
        yield 'block order' => [[], "- type: a\n- type: b\n", [], "- type: b\n- type: a\n", false];
        yield 'nested markdown' => [
            [], "- type: columns\n  layout: 1-1\n  columns:\n    - blocks: [{type: text, body: '*a*'}]\n    - blocks: []\n",
            [], "- type: columns\n  layout: 1-1\n  columns:\n    - blocks: [{type: text, body: _a_}]\n    - blocks: []\n", true,
        ];
        yield 'layout' => [
            [], "- type: columns\n  layout: 1-1\n  columns:\n    - blocks: [{type: text, body: a}]\n",
            [], "- type: columns\n  layout: 1-2\n  columns:\n    - blocks: [{type: text, body: a}]\n", false,
        ];
        yield 'elements that are no blocks' => [[], "- type: text\n  body: a\n- word\n", [], "- type: text\n  body: a\n- other\n", false];
    }

    #[DataProvider('cases')]
    public function testSame(array $metaA, string $bodyA, array $metaB, string $bodyB, bool $same): void
    {
        self::assertSame($same, TextState::same($metaA, $bodyA, $metaB, $bodyB, ['updated']));
        self::assertSame($same, TextState::same($metaB, $bodyB, $metaA, $bodyA, ['updated']));
    }
}
