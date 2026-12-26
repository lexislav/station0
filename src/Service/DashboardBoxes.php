<?php

declare(strict_types=1);

namespace Station0\Service;

/**
 * The boxes of the admin dashboard, core and plugin ones alike (0.66), in the
 * order of the user's layout (UserDashboard) — exactly those — or,
 * without it, the core boxes and then every plugin widget.
 *
 * A box's id is `core:<name>` or `<plugin>:<widget>`. Core boxes come with their
 * data; a plugin's is rendered by the caller (TwigExtension::renderWidget()).
 * A box the user may not see, or one with nothing to show, is left out.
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
    ) {}

    /**
     * @param list<array{plugin: string, id: string, label: string, size: string, lazy: bool}> $widgets
     *        plugin widgets the user may see (TwigExtension::widgets())
     * @return list<array<string, mixed>> `box` (id), `size`, and `rows` (core) or `widget` (plugin)
     */
    public function all(array $widgets): array
    {
        $byId = [];
        foreach ($widgets as $widget) {
            $byId[$widget['plugin'] . ':' . $widget['id']] = $widget;
        }
        $order = $this->layout->boxes()
            ?? array_map(static fn (string $id): array => ['box' => $id, 'size' => null], [...array_keys(self::CORE), ...array_keys($byId)]);

        $out = [];
        foreach ($order as ['box' => $id, 'size' => $size]) {
            if (isset(self::CORE[$id])) {
                $rows = $this->rows($id);
                if ($rows !== null) {
                    $out[] = ['box' => $id, 'size' => $size ?? self::CORE[$id], 'rows' => $rows];
                }
            } elseif (isset($byId[$id])) {
                $size ??= $byId[$id]['size'];
                $out[] = ['box' => $id, 'size' => $size, 'widget' => ['size' => $size] + $byId[$id]];
            }
        }
        return $out;
    }

    /**
     * Boxes to choose from in the edit mode, in the default order.
     *
     * @param list<array{plugin: string, id: string, label: string, size: string, lazy: bool}> $widgets
     * @param bool $everyRole also core boxes the signed-in user never gets (an admin arranges for others)
     * @return array<string, array{label: string, size: string, plugin: ?string}> label = lang key or text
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
                $out[$id] = ['label' => self::TITLES[$id], 'size' => $size, 'plugin' => null];
            }
        }
        foreach ($widgets as $widget) {
            $out[$widget['plugin'] . ':' . $widget['id']] = ['label' => $widget['label'], 'size' => $widget['size'], 'plugin' => $widget['plugin']];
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
