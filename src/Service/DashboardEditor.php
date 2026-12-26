<?php

declare(strict_types=1);

namespace Station0\Service;

use Station0\Plugin\WidgetSettings;

/**
 * What the dashboard's edit mode shows and saves (0.67), for one of:
 * `everyone` and a role name (DashboardLayout, admins only), `me`
 * (UserDashboard). Rights are the controller's business.
 *
 * A saved part equal to what would show without it is not stored, so it goes
 * on following the layout it came from.
 */
final class DashboardEditor
{
    public const EVERYONE = 'everyone';
    public const ME       = 'me';
    /** Entries per list. */
    private const MAX = 100;
    private const MAX_LABEL = 120;

    public function __construct(
        private readonly DashboardLayout $site,
        private readonly UserDashboard $mine,
        private readonly QuickActions $actions,
        private readonly DashboardBoxes $boxes,
        /** @var list<string> admin roles of the site, highest first */
        private readonly array $roles,
    ) {}

    /** @return list<string> */
    public function roles(): array
    {
        return $this->roles;
    }

    public function version(string $for): string
    {
        return $for === self::ME ? $this->mine->version() : $this->site->version(self::role($for));
    }

    /** Does $for have a layout of its own (not one it only follows)? */
    public function isSet(string $for): bool
    {
        return $for === self::ME ? $this->mine->own() !== null : $this->site->isSet(self::role($for));
    }

    /**
     * The layout to edit: posted, stored or followed.
     *
     * @param list<array<string, mixed>> $widgets plugin widgets the user may see (TwigExtension::widgets())
     * @param array{actions: list<array<string, mixed>>, boxes: list<array{box: string, size: ?string, settings?: array<string, scalar>}>}|null $posted read()
     * @return array{actions: list<array<string, mixed>>, boxes: list<array<string, mixed>>, moreActions: list<array<string, mixed>>, moreBoxes: list<array<string, mixed>>}
     *         a box with settings is always among moreBoxes: it can be placed again
     */
    public function view(string $for, bool $mayManageUsers, array $widgets, ?array $posted = null): array
    {
        $choices = $this->boxes->choices($widgets, $for !== self::ME);
        $shown   = $posted ?? $this->shown($for, $mayManageUsers, $choices);

        $actions = array_map(fn (array $a): array => $this->actionTile($a, $mayManageUsers), $shown['actions']);
        $listed  = array_map(DashboardLayout::key(...), $shown['actions']);
        $more    = [];
        foreach ($this->actions->choices() as $action) {
            $tile = $this->actionTile($action, $mayManageUsers);
            if ($tile['found'] && !in_array(DashboardLayout::key($action), $listed, true)) {
                $more[] = $tile;
            }
        }

        $hidden   = $this->hidden($for);
        $boxes    = array_map(static fn (array $b): array => self::boxTile($b['box'], $b['size'], $choices[$b['box']] ?? null, $b['settings'] ?? []), $shown['boxes']);
        $listed   = array_column($shown['boxes'], 'box');
        $moreBoxes = [];
        foreach ($choices as $id => $choice) {
            $placed = in_array($id, $listed, true);
            if (!$placed || $choice['fields'] !== []) {
                $moreBoxes[] = ['new' => !$placed && $hidden !== null && !in_array($id, $hidden, true)] + self::boxTile($id, null, $choice);
            }
        }
        // New ones first: the reason somebody opened the list.
        usort($moreBoxes, static fn (array $a, array $b): int => $b['new'] <=> $a['new']);
        return ['actions' => $actions, 'boxes' => $boxes, 'moreActions' => $more, 'moreBoxes' => $moreBoxes];
    }

    /**
     * The posted layout; null = not one the edit mode could have sent.
     *
     * @return array{actions: list<array<string, mixed>>, boxes: list<array{box: string, size: ?string, settings?: array<string, scalar>}>}|null
     */
    public static function read(string $json): ?array
    {
        $data = json_decode($json, true, 16);
        $bad  = false;
        $note = static function () use (&$bad): void { $bad = true; };
        if (!is_array($data)) {
            return null;
        }
        $actions = DashboardLayout::readActions($data['actions'] ?? null, $note);
        $boxes   = DashboardLayout::readBoxes($data['boxes'] ?? null, $note);
        if ($bad || $actions === null || $boxes === null || count($actions) > self::MAX || count($boxes) > self::MAX) {
            return null;
        }
        foreach ($actions as $i => $action) {
            if (is_string($action['label'] ?? null)) {
                $label = mb_substr(trim($action['label']), 0, self::MAX_LABEL);
                $actions[$i]['label'] = $label !== '' ? $label : null;
            }
        }
        return ['actions' => $actions, 'boxes' => $boxes];
    }

    /**
     * @param array{actions: list<array<string, mixed>>, boxes: list<array{box: string, size: ?string, settings?: array<string, scalar>}>} $posted read()
     * @param list<string>|null $mayAdjust only with `everyone`; null = unchanged
     * @param string|null $version version() the form was opened with; null = overwrite
     * @return bool false = changed meanwhile, nothing stored
     * @throws \RuntimeException the site's file can't be read or written
     */
    public function save(string $for, bool $mayManageUsers, array $widgets, array $posted, ?array $mayAdjust, ?string $version): bool
    {
        $choices = $this->boxes->choices($widgets, $for !== self::ME);
        $base    = $this->followed($for, $mayManageUsers, $choices);
        $clean   = static fn (array $list): array => (array) DashboardLayout::readBoxes(array_map(static function (array $b) use ($choices): array {
            // A box of a plugin that is off keeps what it has.
            return isset($choices[$b['box']]) ? ['settings' => WidgetSettings::changed($choices[$b['box']]['fields'], $b['settings'] ?? [])] + $b : $b;
        }, $list));
        $same    = static fn (array $list): array => array_map(
            static fn (array $b): array => [$b['box'], $b['size'] ?? $choices[$b['box']]['size'] ?? null, $b['settings'] ?? []], $clean($list));

        $boxes  = $same($posted['boxes']) === $same($base['boxes']) ? null : $clean($posted['boxes']);
        $layout = [
            'actions' => $posted['actions'] == $base['actions'] ? null : $posted['actions'],
            'boxes'   => $boxes,
            'hidden'  => $boxes === null ? null : array_values(array_diff(array_keys($choices), array_column($boxes, 'box'))),
        ];
        return $for === self::ME
            ? $this->mine->save($layout, $version)
            : $this->site->save(self::role($for), $layout, $for === self::EVERYONE ? $mayAdjust : null, $version);
    }

    /** Back to what $for would follow. @throws \RuntimeException */
    public function reset(string $for): void
    {
        $for === self::ME
            ? $this->mine->reset()
            : $this->site->save(self::role($for), ['actions' => null, 'boxes' => null, 'hidden' => null]);
    }

    /** The stored layout, a missing part as followed. */
    private function shown(string $for, bool $mayManageUsers, array $choices): array
    {
        $own  = $for === self::ME ? $this->mine->own() : ['actions' => null, 'boxes' => null];
        $base = $this->followed($for, $mayManageUsers, $choices);
        if ($for !== self::ME) {
            $role = self::role($for);
            // actions() / boxes() fall back to everyone's, which is $base already.
            $own  = ['actions' => $this->site->actions($role), 'boxes' => $this->site->boxes($role)];
        }
        return ['actions' => $own['actions'] ?? $base['actions'], 'boxes' => $own['boxes'] ?? $base['boxes']];
    }

    /**
     * What shows for $for without a layout of its own. For `me` only what the
     * user may use: the site's layout may name sections closed to them.
     */
    private function followed(string $for, bool $mayManageUsers, array $choices): array
    {
        $site = match ($for) {
            self::ME       => $this->mine->inherited(),
            self::EVERYONE => ['actions' => null, 'boxes' => null],
            default        => ['actions' => $this->site->actions(), 'boxes' => $this->site->boxes()],
        };
        $actions = $site['actions'] ?? $this->actions->defaults();
        $boxes   = $site['boxes'] ?? array_map(static fn (string $id): array => ['box' => $id, 'size' => null], array_keys(array_filter($choices, static fn (array $c): bool => !$c['optional'])));
        if ($for === self::ME) {
            $actions = array_values(array_filter($actions, fn (array $a): bool => $this->actions->card($a, $mayManageUsers) !== null));
            $boxes   = array_values(array_filter($boxes, static fn (array $b): bool => isset($choices[$b['box']])
                && WidgetSettings::usable($choices[$b['box']]['fields'], $b['settings'] ?? [])));
        }
        return ['actions' => $actions, 'boxes' => $boxes];
    }

    /** @return list<string>|null */
    private function hidden(string $for): ?array
    {
        if ($for !== self::ME) {
            return $this->site->hidden(self::role($for));
        }
        $own = $this->mine->own();
        return $own !== null && $own['boxes'] !== null ? $own['hidden'] : $this->mine->inherited()['hidden'];
    }

    /** @return array<string, mixed> `entry` as stored, `type`, `label` (null = built-in or gone), `sub`, `found` */
    private function actionTile(array $action, bool $mayManageUsers): array
    {
        $card = $this->actions->card($action, $mayManageUsers);
        return [
            'entry' => DashboardLayout::raw(['actions' => [$action]])['actions'][0],
            'type'  => $action['type'],
            'label' => $card['label'] ?? null,
            'sub'   => $action['path'] ?? $action['name'] ?? $action['url'] ?? '',
            'found' => $card !== null,
        ];
    }

    /** @return array<string, mixed> */
    private static function boxTile(string $id, ?string $size, ?array $choice, array $settings = []): array
    {
        $own = $choice['size'] ?? 'half';
        return [
            'box'     => $id,
            'size'    => $size ?? $own,
            'default' => $own,
            'label'   => $choice['label'] ?? $id,
            'plugin'  => $choice['plugin'] ?? null,
            'found'   => $choice !== null,
            'settings' => $settings,
            'fields'  => array_map(static fn (array $f): array => $f + [
                'value' => WidgetSettings::values([$f], $settings)[$f['name']],
                'unset' => WidgetSettings::default($f),
            ], $choice['fields'] ?? []),
        ];
    }

    private static function role(string $for): ?string
    {
        return $for === self::EVERYONE ? null : $for;
    }
}
