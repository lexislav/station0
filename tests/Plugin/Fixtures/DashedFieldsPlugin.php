<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Fixtures;

/** `my-plugin` + field `x` is `my_plugin_x`, like `my` + `plugin_x`. */
final class DashedFieldsPlugin extends FieldsPlugin
{
    public function name(): string
    {
        return 'my-plugin';
    }

    protected function defaults(): array
    {
        return ['fields' => ['X']];
    }
}
