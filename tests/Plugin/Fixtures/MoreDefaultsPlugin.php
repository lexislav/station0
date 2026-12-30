<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Fixtures;

/** A second plugin with field defaults. */
final class MoreDefaultsPlugin extends DefaultsPlugin
{
    public function name(): string
    {
        return 'more-defaults';
    }
}
