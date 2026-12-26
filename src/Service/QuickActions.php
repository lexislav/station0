<?php

declare(strict_types=1);

namespace Station0\Service;

use Station0\Support\Slug;

/**
 * The cards on top of the admin dashboard (0.65): "New article", "New
 * banner", the built-in ones, links of the site.
 *
 * A section names its card itself — `NewLabel:` in the page's front matter,
 * `new_label:` in _collection.yaml, a text or one per admin language — so the
 * card moves with it. Which cards show, in what order, is UserDashboard;
 * without it: the labelled pages, the labelled collections, then the built-in
 * cards. Without any label either: the built-in cards alone.
 *
 * Every card is checked for the signed-in user; a section they may not add to,
 * or one that is gone, gives no card.
 */
final class QuickActions
{
    public function __construct(
        private readonly UserDashboard $layout,
        private readonly ContentRepository $pages,
        private readonly CollectionRepository $collections,
        private readonly NavGroups $groups,
        private readonly ContentRights $rights,
        private readonly string $adminPath,
        /** Language of the admin (`admin_locale`). */
        private readonly string $locale = 'en',
    ) {}

    /**
     * Cards in order: `type` page | collection | link | new-page | page-count |
     * users; the first three with `url` and `label`, a link with `external`.
     *
     * @return list<array<string, mixed>>
     */
    public function cards(bool $mayManageUsers = false): array
    {
        $cards = [];
        foreach ($this->layout->actions() ?? $this->defaults() as $action) {
            $card = $this->card($action, $mayManageUsers);
            if ($card !== null) {
                $cards[] = $card;
            }
        }
        return $cards;
    }

    /**
     * The card of one entry (DashboardLayout::readActions()) for the signed-in
     * user; null = gone, or not for them.
     *
     * @return array<string, mixed>|null
     */
    public function card(array $action, bool $mayManageUsers): ?array
    {
        return match ($action['type']) {
            'page'       => $this->pageCard($action['path']),
            'collection' => $this->collectionCard($action['name']),
            'link'       => $this->linkCard($action),
            'users'      => $mayManageUsers ? $action : null,
            default      => $action,
        };
    }

    /**
     * Entries to choose from in the edit mode: streams and labelled pages,
     * every collection, the built-in cards. (Any other page works in the file.)
     *
     * @return list<array<string, mixed>>
     */
    public function choices(): array
    {
        $out = [];
        foreach ($this->pages->in('')->all() as $page) {
            if ($page->allowedChildTemplates !== [] || self::text($page->newLabel, $this->locale) !== null) {
                $out[] = ['type' => 'page', 'path' => $page->urlPath];
            }
        }
        foreach ($this->collections->names() as $name) {
            $out[] = ['type' => 'collection', 'name' => $name];
        }
        return [...$out, ...array_map(static fn (string $type): array => ['type' => $type], DashboardLayout::BUILT_IN)];
    }

    /** @return list<array<string, mixed>> the cards without any layout */
    public function defaults(): array
    {
        $out = [];
        foreach ($this->pages->in('')->all() as $page) {
            if (self::text($page->newLabel, $this->locale) !== null) {
                $out[] = ['type' => 'page', 'path' => $page->urlPath];
            }
        }
        foreach ($this->collections->names() as $name) {
            if (self::text($this->collections->schema($name)['new_label'] ?? null, $this->locale) !== null) {
                $out[] = ['type' => 'collection', 'name' => $name];
            }
        }
        return [...$out, ['type' => 'page-count'], ['type' => 'new-page'], ['type' => 'users']];
    }

    /** @return array<string, mixed>|null */
    private function pageCard(string $path): ?array
    {
        $page = $this->pages->in('')->find($path);
        if ($page === null || !$this->groups->canCreateUnder($page->urlPath) || !$this->rights->maySeePage($page)) {
            return null;
        }
        return [
            'type'  => 'page',
            'url'   => $this->adminPath . '/pages/new?parent=' . rawurlencode($page->urlPath),
            'label' => self::text($page->newLabel, $this->locale) ?? $page->title,
        ];
    }

    /** @return array<string, mixed>|null */
    private function collectionCard(string $name): ?array
    {
        if (!in_array($name, $this->collections->names(), true) || !$this->groups->canAccessCollection($name)) {
            return null;
        }
        $schema = $this->collections->schema($name);
        return [
            'type'  => 'collection',
            'url'   => $this->adminPath . '/collections/' . rawurlencode($name) . '/new',
            'label' => self::text($schema['new_label'] ?? null, $this->locale)
                ?? self::text($schema['label'] ?? null, $this->locale) ?? Slug::label($name),
        ];
    }

    /** @return array<string, mixed> */
    private function linkCard(array $action): array
    {
        $external = !str_starts_with($action['url'], '/');
        return [
            'type'     => 'link',
            'url'      => $action['url'],
            'label'    => self::text($action['label'], $this->locale) ?? (string) preg_replace('#^https?://#i', '', $action['url']),
            'external' => $external,
        ];
    }

    /**
     * A label for $locale from a text or a map language ⇒ text: the exact
     * code, its language (`cs` for `cs_CZ`), else the first text there is.
     */
    public static function text(mixed $label, string $locale): ?string
    {
        $clean = static fn (mixed $v): string => is_scalar($v) && !is_bool($v)
            ? trim((string) preg_replace('/\s+/u', ' ', (string) $v)) : '';
        if (!is_array($label)) {
            $text = $clean($label);
            return $text !== '' ? $text : null;
        }
        $texts = [];
        foreach ($label as $code => $value) {
            if (($text = $clean($value)) !== '') {
                $texts[strtolower(str_replace('_', '-', (string) $code))] = $text;
            }
        }
        $code = strtolower(str_replace('_', '-', $locale));
        return $texts[$code] ?? $texts[explode('-', $code)[0]] ?? (array_values($texts)[0] ?? null);
    }
}
