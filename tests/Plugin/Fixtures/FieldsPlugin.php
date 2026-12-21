<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Fixtures;

use Station0\Plugin\BasePlugin;
use Station0\Plugin\Registrar;

/** `my` with page fields named in the options: a stored key can meet another plugin's. */
class FieldsPlugin extends BasePlugin
{
    public function name(): string
    {
        return 'my';
    }

    protected function defaults(): array
    {
        return ['fields' => ['plugin_x']];
    }

    public function register(Registrar $r): void
    {
        $r->pageFields('page', 'own', 'Own', array_fill_keys($this->config('fields'), ['type' => 'text']));
    }
}
