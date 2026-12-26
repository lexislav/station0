<?php

declare(strict_types=1);

namespace Station0\Service;

use Station0\Support\Visibility;

/**
 * "Coming up" on the dashboard (0.66): published pages and items that go live
 * (PublishAt) or expire (ExpireAt) by themselves in the next days, in every
 * language. Front matter only (ContentIndex), like VisibilityHorizon.
 */
final class Upcoming
{
    public const DAYS = 14;
    public const SHOW = 10;

    public function __construct(
        private readonly ContentRepository $pages,
        private readonly CollectionRepository $collections,
        private readonly NavGroups $groups,
        private readonly string $adminPath,
        private readonly ?Languages $languages = null,
    ) {}

    /**
     * Soonest first; only what the signed-in user may open. A translation with
     * the default language's date is not listed again.
     *
     * @return list<array{title: string, url: string, lang: string, context: string, transition: string, at: int}>
     */
    public function entries(?int $now = null): array
    {
        $now ??= time();
        $until  = $now + self::DAYS * 86400;
        $out    = [];
        $codes  = [''];
        foreach ($this->languages?->enabled() ? $this->languages->codes() : [] as $code) {
            if (!$this->languages->isDefault((string) $code)) {
                $codes[] = (string) $code;
            }
        }
        $add = static function (string $id, array $row, ?int $publish, ?int $expire) use (&$out, $now, $until): void {
            foreach (['publish' => $publish, 'expire' => $expire] as $transition => $at) {
                if ($at !== null && $at > $now && $at <= $until) {
                    $out["{$id} {$transition} {$at}"] ??= $row + ['transition' => $transition, 'at' => $at];
                }
            }
        };
        foreach ($codes as $code) {
            $langArg = $code !== '' ? '?lang=' . rawurlencode($code) : '';
            foreach ($this->pages->in($code, true)->all() as $page) {
                if ($page->status !== Visibility::PUBLISHED || ($code !== '' && !$page->translated)
                    || !self::parentAllows($page, $now) || !$this->groups->canAccessPage($page->urlPath)) {
                    continue;
                }
                $add('page:' . $page->urlPath, [
                    'title'   => $page->title,
                    'url'     => $this->adminPath . '/pages/' . ($page->urlPath === '/' ? '~' : ltrim($page->urlPath, '/')) . '/edit' . $langArg,
                    'lang'    => $code,
                    'context' => $page->urlPath,
                ], $page->publishTime(), $page->expireTime());
            }
            foreach ($this->collections->names() as $name) {
                if (!$this->groups->canAccessCollection($name)) {
                    continue;
                }
                $label = $this->collections->schema($name)['label'] ?? null;
                foreach ($this->collections->in($code, true)->items($name, true) as $item) {
                    if ($item->status !== Visibility::PUBLISHED || ($code !== '' && !$item->translated)) {
                        continue;
                    }
                    $add('item:' . $name . '/' . $item->slug, [
                        'title'   => $item->title,
                        'url'     => $this->adminPath . '/collections/' . rawurlencode($name) . '/' . rawurlencode($item->slug) . '/edit' . $langArg,
                        'lang'    => $code,
                        'context' => is_string($label) && $label !== '' ? $label : $name,
                    ], Visibility::timestamp($item->publishAt), Visibility::timestamp($item->expireAt));
                }
            }
        }
        $out = array_values($out);
        usort($out, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);
        return $out;
    }

    /** Under a draft or archived page nothing changes for visitors; a scheduled parent may open in time. */
    private static function parentAllows(Page $page, int $now): bool
    {
        $blocker = $page->blockingAncestor($now);
        return $blocker === null || $blocker->ownState($now) === Visibility::SCHEDULED;
    }
}
