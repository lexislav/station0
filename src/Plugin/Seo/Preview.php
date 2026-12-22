<?php

declare(strict_types=1);

namespace Station0\Plugin\Seo;

use Station0\Plugin\PluginFields;
use Station0\Service\ContentRepository;
use Station0\Service\Languages;
use Station0\Service\Page;
use Station0\Service\PageRenderer;
use Station0\Support\Text;

/**
 * What the page form's SEO previews show (`/admin/seo/resolve`): the values
 * `Head` would print for a page, with the form's unsaved title, metatitle,
 * summary and `Seo_*` fields laid over the saved page. The body is the
 * saved one — a description or share image taken from the text follows a
 * changed body after the save. Every value comes from Resolver; the admin
 * JS only displays it.
 */
final class Preview
{
    /** Google cuts titles / descriptions at about this width (Arial 20 px / 14 px). */
    public const TITLE_PX       = 580;
    public const DESCRIPTION_PX = 920;

    /** Own fields whose empty value falls back to something (placeholders). */
    private const OWN = ['description', 'og_title', 'og_description', 'image', 'image_alt', 'canonical'];

    public function __construct(
        private readonly Resolver $seo,
        private readonly ContentRepository $pages,
        private readonly Languages $languages,
        private readonly PageRenderer $renderer,
        private readonly PluginFields $fields,
    ) {}

    /**
     * Resolved values of the page at $path in $lang ('' = default), null
     * when there is no such page. $input: the form's `title`, `metatitle`
     * and `fields` (prefixed name ⇒ value, as the form posts them); keys
     * left out keep the saved value.
     *
     * @param array{title?: mixed, metatitle?: mixed, fields?: mixed} $input
     * @return array<string, mixed>|null
     */
    public function resolve(string $path, string $lang = '', array $input = []): ?array
    {
        $lang = $this->languages->enabled() && $this->languages->has($lang) ? $lang : '';
        $repo = $this->pages->in($lang, true);
        $saved = $repo->find($path);
        if ($saved === null) {
            return null;
        }
        $html = $this->renderer->render($saved, $repo->mtime($saved->urlPath));
        $page = $this->overlay($saved, $input);

        $bare = clone $page;
        $prefix = PluginFields::prefix('seo');
        foreach (self::OWN as $name) {
            unset($bare->extra[$prefix . $name]);
        }

        $image    = $this->seo->image($page, $html);
        $fallback = $this->seo->image($bare, $html);
        $own      = $this->seo->values($page);
        $max      = (int) $this->seo->option('descriptionLength');
        $typed    = Text::plain((string) ($own['description'] ?? ''));

        return [
            'path'             => $page->urlPath,
            'lang'             => $this->seo->lang($page),
            'url'              => $this->seo->canonical($page),
            'siteName'         => $this->seo->siteName($this->seo->lang($page)),
            'title'            => $this->seo->title($page),
            'description'      => $this->seo->description($page, $html),
            'shareTitle'       => $this->seo->shareTitle($page),
            'shareDescription' => $this->seo->shareDescription($page, $html),
            'image'            => $image === null ? null : $image + ['src' => $this->local($image['url'])],
            'robots'           => $this->seo->robots($page),
            'indexable'        => $this->seo->indexable($page),
            'descriptionCut'   => $typed !== '' && mb_strlen($typed) > $max,
            'placeholders'     => [
                $prefix . 'description'    => $this->seo->description($bare, $html),
                $prefix . 'og_title'       => $this->seo->shareTitle($bare),
                $prefix . 'og_description' => $this->seo->description($page, $html),
                $prefix . 'image'          => $fallback === null ? '' : $this->local($fallback['source']),
                $prefix . 'image_alt'      => $this->seo->shareTitle($page),
                $prefix . 'canonical'      => $this->seo->canonical($bare),
            ],
            'limits'           => [
                'titlePx'           => self::TITLE_PX,
                'descriptionPx'     => self::DESCRIPTION_PX,
                'descriptionLength' => $max,
            ],
        ];
    }

    /** A copy of $page with the form's unsaved values. */
    private function overlay(Page $saved, array $input): Page
    {
        $page = clone $saved;
        foreach (['title', 'metatitle'] as $key) {
            if (is_string($input[$key] ?? null)) {
                $page->{$key} = trim($input[$key]);
            }
        }
        $fields = $input['fields'] ?? null;
        if (is_string($fields)) {
            $fields = json_decode($fields, true);
        }
        if (is_array($fields)) {
            $translation = $this->languages->enabled() && !$this->languages->isDefault($this->seo->lang($page));
            // Only the sections this user sees in the form (roles, translation).
            $this->fields->apply($page, $fields, $translation);
            // A template page field named `summary` is a description fallback.
            if (is_string($fields['summary'] ?? null)) {
                $page->extra['summary'] = $fields['summary'];
            }
        }
        return $page;
    }

    /** Same-site absolute URL ⇒ its path (the admin may run on another host than canonicalBase). */
    private function local(string $url): string
    {
        $base = $this->seo->base();
        return $base !== '' && str_starts_with($url, $base . '/') ? substr($url, strlen($base)) : $url;
    }
}
