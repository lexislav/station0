<?php

declare(strict_types=1);

namespace Station0\Service;

use Station0\Plugin\WidgetSettings;

/**
 * The boxes of the admin dashboard, core and plugin ones alike (0.65), in the
 * order of the user's layout (UserDashboard) — exactly those — or,
 * without it, the core boxes and then every plugin widget that is not optional.
 *
 * A box's id is `core:<name>` or `<plugin>:<widget>`. Core boxes come with their
 * data; a plugin's is rendered by the caller (TwigExtension::renderWidget()).
 * A box the user may not see, or one with nothing to show, is left out; so is
 * one set to a stream that is gone or closed to them (0.65).
 */
final class DashboardBoxes
{
    /** Core boxes in their default order ⇒ default width. */
    public const CORE = [
        'core:review'   => 'full',
        'core:drafts'   => 'full',
        'core:recent'   => 'half',
        'core:upcoming' => 'half',
    ];

    /** Core box ⇒ lang key of its title. */
    private const TITLES = [
        'core:review'   => 'review_queue_title',
        'core:drafts'   => 'review_mine_title',
        'core:recent'   => 'dashboard_recent',
        'core:upcoming' => 'dashboard_upcoming',
    ];

    public function __construct(
        private readonly UserDashboard $layout,
        private readonly ReviewQueue $reviews,
        private readonly ContentRights $rights,
        private readonly RecentEntries $recent,
        private readonly Upcoming $upcoming,
        private readonly ContentRepository $pages,
        private readonly NavGroups $groups,
    ) {}

    /** @var list<array{value: string, label: string}>|null streams the user may open (memo) */
    private ?array $streams = null;

    /**
     * @param list<array{plugin: string, id: string, label: string, size: string, lazy: bool, fields: list<array<string, mixed>>, optional: bool}> $widgets
     *        plugin widgets the user may see (TwigExtension::widgets())
     * @return list<array<string, mixed>> `box` (id), `size`, `n` (1 = the first of this id), and `rows` (core) or `widget` (plugin, see widget())
     */
    public function all(array $widgets): array
    {
        $byId = [];
        foreach ($widgets as $widget) {
            $byId[$widget['plugin'] . ':' . $widget['id']] = $widget;
        }
        $order = $this->layout->boxes()
            ?? array_map(static fn (string $id): array => ['box' => $id, 'size' => null], [
                ...array_keys(self::CORE),
                ...array_keys(array_filter($byId, static fn (array $w): bool => !$w['optional'])),
            ]);

        $out = [];
        $n   = [];
        foreach ($order as $entry) {
            ['box' => $id, 'size' => $size] = $entry;
            if (isset(self::CORE[$id])) {
                $rows = $this->rows($id);
                if ($rows !== null) {
                    $out[] = ['box' => $id, 'size' => $size ?? self::CORE[$id], 'rows' => $rows];
                }
            } elseif (isset($byId[$id])) {
                $size ??= $byId[$id]['size'];
                $widget = $this->widget(['size' => $size] + $byId[$id], $entry['settings'] ?? []);
                if ($widget !== null) {
                    $n[$id] = ($n[$id] ?? 0) + 1;
                    $out[]  = ['box' => $id, 'size' => $size, 'n' => $n[$id], 'widget' => $widget];
                }
            }
        }
        return $out;
    }

    /**
     * A plugin widget with the settings of one box: `settings` (what differs from
     * the defaults), `values` (all, typed), `about` (titles of the chosen
     * streams). null = set to a stream that is gone or not for this user.
     *
     * @param array<string, mixed> $widget one of TwigExtension::widgets()
     * @return array<string, mixed>|null
     */
    public function widget(array $widget, array $settings): ?array
    {
        $fields = $this->fields($widget['fields']);
        if (!WidgetSettings::usable($fields, $settings)) {
            return null;
        }
        $values = WidgetSettings::values($fields, $settings);
        $about  = [];
        foreach (array_filter($fields, WidgetSettings::isStream(...)) as $field) {
            $about[] = array_column($field['options'], 'label', 'value')[$values[$field['name']]] ?? '';
        }
        return ['settings' => WidgetSettings::changed($fields, $settings), 'values' => $values, 'about' => implode(', ', array_filter($about))] + $widget;
    }

    /** Settings with the options of `options_from: streams`: those the user may open, by address. */
    private function fields(array $fields): array
    {
        foreach ($fields as $i => $field) {
            if (WidgetSettings::isStream($field)) {
                $fields[$i]['options'] = $this->streams ??= $this->streams();
            }
        }
        return $fields;
    }

    private function streams(): array
    {
        $out = [];
        foreach ($this->pages->in('')->all() as $page) {
            if ($page->allowedChildTemplates !== [] && $this->groups->canAccessPage($page->urlPath) && $this->rights->maySeePage($page)) {
                $out[] = ['value' => $page->urlPath, 'label' => $page->title];
            }
        }
        return $out;
    }

    /**
     * Boxes to choose from in the edit mode, in the default order.
     *
     * @param list<array{plugin: string, id: string, label: string, size: string, lazy: bool, fields: list<array<string, mixed>>, optional: bool}> $widgets
     * @param bool $everyRole also core boxes the signed-in user never gets (an admin arranges for others)
     * @return array<string, array{label: string, size: string, plugin: ?string, fields: list<array<string, mixed>>, optional: bool}> label = lang key or text
     */
    public function choices(array $widgets, bool $everyRole): array
    {
        $out = [];
        foreach (self::CORE as $id => $size) {
            $mine = match ($id) {
                'core:review' => $this->rights->mayPublish(),
                'core:drafts' => $this->rights->restricted(),
                default       => true,
            };
            if ($mine || $everyRole) {
                $out[$id] = ['label' => self::TITLES[$id], 'size' => $size, 'plugin' => null, 'fields' => [], 'optional' => false];
            }
        }
        foreach ($widgets as $widget) {
            $out[$widget['plugin'] . ':' . $widget['id']] = ['label' => $widget['label'], 'size' => $widget['size'], 'plugin' => $widget['plugin'],
                'fields' => $this->fields($widget['fields']), 'optional' => $widget['optional']];
        }
        return $out;
    }

    /** @return list<array<string, mixed>>|null null = no box */
    private function rows(string $id): ?array
    {
        return match ($id) {
            // The review workflow (0.52): editors see the queue, also an empty one; contributors their drafts.
            'core:review'   => $this->rights->mayPublish() ? $this->reviews->pending() : null,
            'core:drafts'   => $this->rights->restricted() ? $this->reviews->mine($this->rights->userId()) : null,
            'core:recent'   => $this->recent->mine() ?: null,
            'core:upcoming' => $this->upcoming->entries() ?: null,
        };
    }
}
