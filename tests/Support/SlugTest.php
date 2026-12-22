<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PHPUnit\Framework\TestCase;
use Station0\Support\Slug;

final class SlugTest extends TestCase
{
    public function testLabelReadsAFolderName(): void
    {
        self::assertSame('Team Members', Slug::label('team-members'));
        self::assertSame('Shared Blocks 2', Slug::label('shared_blocks-2'));
        self::assertSame('News', Slug::label('news'));
        self::assertSame('', Slug::label(''));
    }
}
