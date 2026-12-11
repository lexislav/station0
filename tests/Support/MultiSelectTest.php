<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PHPUnit\Framework\TestCase;
use Station0\Service\BlockRegistry;
use Station0\Service\PageFields;
use Station0\Support\FieldSchema;
use Station0\Support\RequiredFields;

/** `select` + `multiple: true`: schema helpers, typed values, defaults, required count. */
final class MultiSelectTest extends TestCase
{
    private const MULTI  = ['name' => 'tags', 'type' => 'select', 'multiple' => true, 'options' => ['a', 'b', 'c']];
    private const SINGLE = ['name' => 'tag', 'type' => 'select', 'options' => ['a', 'b', 'c']];

    public function testIsMultiple(): void
    {
        self::assertTrue(FieldSchema::isMultiple(self::MULTI));
        self::assertTrue(FieldSchema::isMultiple(['type' => 'select', 'multiple' => 'true']));
        self::assertFalse(FieldSchema::isMultiple(self::SINGLE));
        self::assertFalse(FieldSchema::isMultiple(['type' => 'select', 'multiple' => false]));
        self::assertFalse(FieldSchema::isMultiple(['type' => 'text', 'multiple' => true]), 'only selects');
    }

    public function testMultiValuesReadsEveryStoredShape(): void
    {
        self::assertSame(['a', 'b'], FieldSchema::multiValues(['a', ' b ', '', 'a']), 'trimmed, unique, no empties');
        self::assertSame(['b', 'a'], FieldSchema::multiValues(['b', 'a']), 'stored order kept');
        self::assertSame(['a'], FieldSchema::multiValues('a'), 'a single select switched to multiple');
        self::assertSame([], FieldSchema::multiValues(''));
        self::assertSame([], FieldSchema::multiValues(null));
        self::assertSame(['beh', 'vyziva'], FieldSchema::multiValues([['rubrika' => 'beh'], ['rubrika' => 'vyziva']]),
            'rows of a list with one select');
        self::assertSame([], FieldSchema::multiValues([['a' => 'x', 'b' => 'y'], [true], [[]]]), 'ambiguous rows dropped');
        self::assertSame(['12'], FieldSchema::multiValues([12, false]));
    }

    public function testTypedValues(): void
    {
        self::assertSame(['a', 'c'], PageFields::typed(self::MULTI, ['a', 'c', 'a']));
        self::assertSame(['a'], PageFields::typed(self::MULTI, 'a'));
        self::assertSame([], PageFields::typed(self::MULTI, null));
        self::assertSame('b', PageFields::typed(self::SINGLE, ['b', 'c']), 'a multiple switched back to single: the first');
        self::assertSame('b', PageFields::typed(self::SINGLE, 'b'));
    }

    public function testDefaults(): void
    {
        self::assertSame([], BlockRegistry::fieldDefault(self::MULTI));
        self::assertSame(['b'], BlockRegistry::fieldDefault(self::MULTI + ['default' => 'b']));
        self::assertSame(['a', 'b'], BlockRegistry::fieldDefault(self::MULTI + ['default' => ['a', 'b']]));
        self::assertSame('a', BlockRegistry::fieldDefault(self::SINGLE), 'single unchanged');
    }

    public function testRequiredCountsValues(): void
    {
        $required = [self::MULTI + ['label' => 'Tags', 'required' => true]];
        self::assertSame([['field' => 'tags', 'label' => 'Tags', 'min' => 1]], RequiredFields::missing($required, ['tags' => []]));
        self::assertSame([], RequiredFields::missing($required, ['tags' => ['a']]));
        self::assertSame([], RequiredFields::missing($required, ['tags' => [['tag' => 'a']]]), 'old row shape counts');

        $min = [self::MULTI + ['label' => 'Tags', 'min' => 2]];
        self::assertSame([['field' => 'tags', 'label' => 'Tags', 'min' => 2]], RequiredFields::missing($min, ['tags' => ['a']]));
        self::assertSame([], RequiredFields::missing($min, ['tags' => ['a', 'b']]));
        self::assertSame([], RequiredFields::missing([self::MULTI], ['tags' => []]), 'optional');
    }
}
