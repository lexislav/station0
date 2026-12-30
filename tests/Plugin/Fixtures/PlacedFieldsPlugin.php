<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Fixtures;

use Station0\Plugin\BasePlugin;
use Station0\Plugin\Registrar;

/** pageFields() sections in every placement (PluginFieldPlacementAppTest). */
final class PlacedFieldsPlugin extends BasePlugin
{
    public function name(): string
    {
        return 'placed';
    }

    public function register(Registrar $r): void
    {
        $r->pageFields('page', 'account', 'Account', [
            'login' => ['type' => 'text', 'label' => 'Login', 'translate' => false],
            'photo' => ['type' => 'image', 'label' => 'Photo'],
        ], 'chief-editor', placement: 'meta');
        $r->pageFields('page', 'intro', 'Intro', ['lead' => ['type' => 'text', 'label' => 'Lead']], placement: 'content');
        $r->pageFields('page@author', 'bio', 'Bio', ['motto' => ['type' => 'text', 'label' => 'Motto']], placement: 'meta');
        $r->pageFields('page', 'plain', 'Plain', ['note' => ['type' => 'text', 'label' => 'Note']]);
        $r->pageFields('page', 'named', 'Named', ['other' => ['type' => 'text', 'label' => 'Other']], placement: 'seo');
    }
}
