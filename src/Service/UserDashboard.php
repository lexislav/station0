<?php

declare(strict_types=1);

namespace Station0\Service;

use Psr\Log\LoggerInterface;
use Station0\Support\Roles;

/**
 * The dashboard layout of the signed-in user (0.65): their own copy — only
 * while their highest role is in `may_adjust` —, else the layout of that role,
 * else the one for everyone (DashboardLayout), else null = the default. Cards
 * and boxes are decided apart, so a copy that changes the boxes only still
 * follows the site's cards.
 *
 * An own copy is the UserPrefs key `dashboard`: JSON with `actions`, `boxes`,
 * `hidden` as in the file, and `base` = a hash per part of the site's layout it
 * was made from. When that changes, outdated() lets the dashboard say so.
 */
final class UserDashboard
{
    public const KEY = 'dashboard';

    private const PARTS = ['actions', 'boxes'];

    public function __construct(
        private readonly DashboardLayout $site,
        private readonly UserPrefs $prefs,
        /** @var \Closure(): array<string, mixed> the signed-in admin user (`admin.user`) */
        private readonly \Closure $user,
        private readonly ?LoggerInterface $logger = null,
    ) {}

    /** May the signed-in user keep an own copy? */
    public function mayAdjust(): bool
    {
        return in_array($this->role(), $this->site->mayAdjust(), true);
    }

    /** @return list<array<string, mixed>>|null */
    public function actions(): ?array
    {
        return $this->own()['actions'] ?? $this->site->actions($this->role());
    }

    /** @return list<array{box: string, size: ?string, settings?: array<string, scalar>}>|null */
    public function boxes(): ?array
    {
        return $this->own()['boxes'] ?? $this->site->boxes($this->role());
    }

    /**
     * The own copy in use; null = none, or the role may not have one (any more).
     *
     * @return array{actions: ?list<array<string, mixed>>, boxes: ?list<array{box: string, size: ?string, settings?: array<string, scalar>}>, hidden: ?list<string>, base: array<string, string>}|null
     */
    public function own(): ?array
    {
        $id = $this->id();
        return $id !== null && $this->mayAdjust() ? self::decode($this->prefs->get($id, self::KEY)) : null;
    }

    /** What the user would see without an own copy. */
    public function inherited(): array
    {
        $role = $this->role();
        return ['actions' => $this->site->actions($role), 'boxes' => $this->site->boxes($role), 'hidden' => $this->site->hidden($role)];
    }

    /** Has the site's layout changed since the own copy was made (or last kept)? */
    public function outdated(): bool
    {
        $own = $this->own();
        if ($own === null) {
            return false;
        }
        $site = $this->inherited();
        $now  = $this->hashes($this->role());
        foreach (self::PARTS as $part) {
            if ($own[$part] !== null && $own[$part] !== $site[$part] && ($own['base'][$part] ?? '') !== $now[$part]) {
                return true;
            }
        }
        return false;
    }

    public function version(): string
    {
        $id = $this->id();
        return substr(sha1((string) ($id !== null ? $this->prefs->get($id, self::KEY) : '')), 0, 16);
    }

    /**
     * @param array{actions: ?list<array<string, mixed>>, boxes: ?list<array{box: string, size: ?string, settings?: array<string, scalar>}>, hidden: ?list<string>} $layout
     *        a part that is null follows the site; both null = no copy
     * @param string|null $version version() the change began from; null = whatever is there now
     * @return bool false = changed meanwhile (another tab or device), nothing written
     */
    public function save(array $layout, ?string $version = null): bool
    {
        $id = $this->id();
        if ($id === null || ($version !== null && $version !== $this->version())) {
            return false;
        }
        $this->store($id, DashboardLayout::raw($layout) + ['base' => $this->hashes($this->role())]);
        return true;
    }

    /** Back to the site's layout. */
    public function reset(): void
    {
        if (($id = $this->id()) !== null) {
            $this->prefs->set($id, self::KEY, null);
        }
    }

    /** "Keep mine": the site's layout as it is now has been seen. */
    public function keep(): void
    {
        $id  = $this->id();
        $own = $this->own();
        if ($id !== null && $own !== null) {
            $this->store($id, DashboardLayout::raw($own) + ['base' => $this->hashes($this->role())]);
        }
    }

    /**
     * A page was renamed or moved: its cards and boxes follow, in the site's file and in
     * every own copy. That is no change of the site's layout, so the copies
     * made from it stay up to date.
     *
     * @throws \RuntimeException the site's file can't be read or written
     */
    public function pageMoved(string $from, string $to): void
    {
        if ($from === $to || $from === '/') {
            return;
        }
        $contexts = [null, ...Roles::RANKED];
        $before   = array_map($this->hashes(...), $contexts);
        try {
            $this->site->pageMoved($from, $to);
        } finally {
            try {
                $this->copiesMoved($from, $to, $before, array_map($this->hashes(...), $contexts));
            } catch (\Throwable $e) {
                $this->logger?->warning('Dashboard copies not updated: ' . $e->getMessage());
            }
        }
    }

    /** @param list<array<string, string>> $before @param list<array<string, string>> $after hashes per role */
    private function copiesMoved(string $from, string $to, array $before, array $after): void
    {
        $renamed = [];
        foreach (self::PARTS as $part) {
            $renamed[$part] = array_combine(array_column($before, $part), array_column($after, $part));
        }
        foreach ($this->prefs->all(self::KEY) as $id => $json) {
            $data = json_decode($json, true);
            if (!is_array($data)) {
                continue;
            }
            $new = DashboardLayout::moved($data, $from, $to);
            foreach (self::PARTS as $part) {
                $base = $data['base'][$part] ?? null;
                if (is_string($base) && isset($renamed[$part][$base])) {
                    $new['base'][$part] = $renamed[$part][$base];
                }
            }
            if ($new !== $data) {
                $this->store((int) $id, $new);
            }
        }
    }

    /** @return array<string, string> part ⇒ hash of the site's layout for $role */
    private function hashes(?string $role): array
    {
        return [
            'actions' => substr(sha1(serialize($this->site->actions($role))), 0, 16),
            'boxes'   => substr(sha1(serialize($this->site->boxes($role))), 0, 16),
        ];
    }

    private function store(int $id, array $data): void
    {
        $empty = ($data['actions'] ?? null) === null && ($data['boxes'] ?? null) === null;
        $this->prefs->set($id, self::KEY, $empty ? null
            : json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    }

    private static function decode(?string $json): ?array
    {
        $data = json_decode((string) $json, true);
        if (!is_array($data)) {
            return null;
        }
        $own = [
            'actions' => DashboardLayout::readActions($data['actions'] ?? null),
            'boxes'   => DashboardLayout::readBoxes($data['boxes'] ?? null),
            'hidden'  => DashboardLayout::readHidden($data['hidden'] ?? null),
            'base'    => is_array($data['base'] ?? null) ? array_filter($data['base'], is_string(...)) : [],
        ];
        return $own['actions'] === null && $own['boxes'] === null ? null : $own;
    }

    private function id(): ?int
    {
        return ($this->user)()['id'] ?? null;
    }

    private function role(): ?string
    {
        return ($this->user)()['role'] ?? null;
    }
}
