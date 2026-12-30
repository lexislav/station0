<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Fixtures;

use Station0\Plugin\BasePlugin;
use Station0\Plugin\Registrar;

/** Page fields of several roles and types (PluginFieldsSearchAppTest). */
final class SearchFieldsPlugin extends BasePlugin
{
    public function name(): string
    {
        return 'fields';
    }

    public function register(Registrar $r): void
    {
        $r->pageFields('page', 'open', 'Open', [
            'note'   => ['type' => 'text', 'label' => 'Note'],
            'secret' => ['type' => 'text', 'label' => 'Secret', 'search' => false],
            'pick'   => ['type' => 'select', 'label' => 'Pick', 'options' => static fn (): array => ['pickedvalue' => 'Picked']],
            'rows'   => ['type' => 'list', 'label' => 'Rows', 'item' => [
                'shown'  => ['type' => 'text', 'label' => 'Shown'],
                'hidden' => ['type' => 'text', 'label' => 'Hidden', 'search' => false],
            ]],
        ]);
        $r->pageFields('page', 'editors', 'Editors', ['about' => ['type' => 'textarea', 'label' => 'About']], 'editor');
        $r->pageFields('page', 'chief', 'Chief', [
            'login'  => ['type' => 'text', 'label' => 'Login'],
            'public' => ['type' => 'text', 'label' => 'Public', 'search' => true],
        ], 'chief-editor');
        $r->pageFields('page', 'admin', 'Admin', ['token' => ['type' => 'text', 'label' => 'Token']], 'admin');
    }
}
