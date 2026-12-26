<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Fixtures;

use Station0\Plugin\BasePlugin;
use Station0\Plugin\Registrar;

/** Dashboard widgets with settings per box, next to one written before they existed. */
final class BoxSettingsPlugin extends BasePlugin
{
    public function name(): string
    {
        return 'boxes';
    }

    public function register(Registrar $r): void
    {
        $r->templates('boxes', __DIR__ . '/widgets');
        $show = static fn (array $set): array => ['text' => 'set ' . json_encode($set, JSON_UNESCAPED_SLASHES)];
        $fields = [
            'stream' => ['type' => 'select', 'label' => 'Section', 'options_from' => 'streams', 'placeholder' => 'All sections'],
            'count'  => ['type' => 'number', 'label' => 'Rows', 'default' => 5, 'min' => 1, 'max' => 9, 'step' => 1],
            'kind'   => ['type' => 'select', 'label' => 'Kind', 'options' => ['a' => 'First', 'b' => 'Second']],
            'dates'  => ['type' => 'boolean', 'label' => 'Dates'],
            'note'   => ['type' => 'text', 'label' => 'Note'],
        ];
        // Before box settings: its second parameter is its own business.
        $r->dashboardWidget('old', 'Old', '@boxes/widget.twig', fn (array $user, string $own = 'untouched'): array => ['text' => $own]);
        $r->dashboardWidget('list', 'List', '@boxes/widget.twig', fn (array $user, array $set): array => $show($set), settings: $fields);
        $r->dashboardWidget('late', 'Late', '@boxes/widget.twig', fn (array $user, array $set): array => $show($set), lazy: true, settings: $fields, optional: true);
    }
}
