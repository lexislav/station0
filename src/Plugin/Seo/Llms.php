<?php

declare(strict_types=1);

namespace Station0\Plugin\Seo;

use Psr\Log\LoggerInterface;
use Station0\Service\ContentRepository;
use Station0\Service\FileCache;
use Station0\Service\Languages;
use Station0\Service\Page;

/**
 * `/llms.txt` (llmstxt.org) and `/llms-full.txt`. The pages are exactly the
 * sitemap's (Resolver::discoverable()); llms.txt lists them in sections of
 * the page tree, llms-full.txt holds their Markdown versions (Markdown).
 * Both are cached in FileCache, so they are rebuilt after any content save,
 * `cache:clear` or scheduled visibility change.
 */
final class Llms
{
    /** Heading of the section with the home page and the single top-level pages. */
    private const PAGES = ['cs' => 'Stránky', 'sk' => 'Stránky', 'de' => 'Seiten', 'pl' => 'Strony', 'fr' => 'Pages', 'es' => 'Páginas'];

    /**
     * @param array{summary: mixed, intro: mixed, sections: array<string, ?string>, newestFirst: list<string>,
     *   full: bool, fullExclude: list<string>, fullPages: ?int, fullBytes: ?int, perLanguage: bool, links: string} $o
     *   the `llms` option (Plugin::llms())
     */
    public function __construct(
        private readonly array $o,
        private readonly Resolver $seo,
        private readonly ContentRepository $pages,
        private readonly Languages $languages,
        private readonly Markdown $markdown,
        private readonly ?FileCache $cache = null,
        private readonly ?LoggerInterface $logger = null,
    ) {}

    public function option(string $key): mixed
    {
        return $this->o[$key] ?? null;
    }

    /**
     * Which language a request for the files in $current gets: '' = every
     * language in one file; a code = that language only (`perLanguage`);
     * null = no such file (a language prefix without `perLanguage`).
     */
    public function languageFor(string $current): ?string
    {
        if (!$this->languages->enabled()) {
            return '';
        }
        if ($this->o['perLanguage']) {
            return $current !== '' ? $current : $this->languages->default();
        }
        return $this->languages->isDefault($current) ? '' : null;
    }

    // ── llms.txt ─────────────────────────────────────────────────────────

    /** @param string $lang '' = all languages (default first), else one language */
    public function text(string $lang = ''): string
    {
        $key = 'seo:llms:' . $this->seo->base() . ':' . $lang;
        if (($hit = $this->cache?->get($key)) !== null) {
            return $hit;
        }
        $txt = $this->buildText($lang);
        $this->cache?->set($key, $txt);
        return $txt;
    }

    private function buildText(string $lang): string
    {
        $first = $lang !== '' ? $lang : $this->languages->default();
        $out   = $this->preamble($first);
        $home  = $this->home($first);
        $intro = $this->intro($first, $home);
        if ($intro !== '') {
            $out[] = Markdown::demote($home !== null ? $this->markdown->absolutize($intro, $home) : $intro, 3);
        }

        $codes = $lang !== '' || !$this->languages->enabled() ? [$lang] : $this->languages->codes();
        foreach ($codes as $i => $code) {
            $level    = 2;
            $sections = $this->sections($code);
            if ($i > 0) {
                if ($sections === []) {
                    continue;
                }
                $out[] = '## ' . $this->languages->label($code);
                $level = 3;
            }
            foreach ($sections as $section) {
                $lines = array_map(fn (Page $p): string => $this->line($p), $section['pages']);
                $out[] = str_repeat('#', $level) . ' ' . $section['heading'] . "\n\n" . implode("\n", $lines);
            }
        }
        return Markdown::tidy(implode("\n\n", $out)) . "\n";
    }

    /** `# Site name` and the `> summary`. @return list<string> */
    private function preamble(string $lang): array
    {
        $out     = ['# ' . (Text::plain($this->seo->siteName($lang)) ?: 'Site')];
        $summary = Text::plain($this->seo->pick($this->o['summary'], $lang));
        if ($summary === '' && ($home = $this->home($lang)) !== null) {
            $summary = $this->seo->ownDescription($home);
        }
        if ($summary === '') {
            $summary = Text::plain($this->seo->pick($this->seo->option('description'), $lang));
        }
        if ($summary !== '') {
            $out[] = '> ' . $summary;
        }
        return $out;
    }

    /** The intro: the home page's `Seo_llms_intro` field, else option `llms.intro`. */
    private function intro(string $lang, ?Page $home): string
    {
        $own = $home !== null ? trim((string) ($this->seo->values($home)['llms_intro'] ?? '')) : '';
        return $own !== '' ? $own : trim($this->seo->pick($this->o['intro'], $lang));
    }

    /** `- [Title](url): description` — the description only when one was written for the page. */
    private function line(Page $page): string
    {
        $url = $this->o['links'] === 'markdown' && $this->seo->option('markdown')
            ? $this->seo->markdownUrl($page)
            : $this->seo->url($page);
        $title = str_replace(['[', ']'], ['\[', '\]'], Text::plain($page->title) ?: $page->urlPath);
        $line  = '- [' . $title . '](' . $url . ')';
        $description = $this->seo->ownDescription($page);
        return $description !== '' ? $line . ': ' . $description : $line;
    }

    /** The home page, when visitors may read it (its description and intro go into a public file). */
    private function home(string $lang): ?Page
    {
        $home = $this->pages->in($lang)->find('/');
        return $home !== null && $this->seo->isPublic($home) ? $home : null;
    }

    // ── Sections ─────────────────────────────────────────────────────────

    /**
     * The included pages of one language, grouped: option `sections` (path ⇒
     * heading, in that order; `/` = the home page and top-level pages without
     * sub-pages), else one section for the home page and single top-level
     * pages, then one per top-level page with included sub-pages.
     *
     * @return list<array{heading: string, path: string, pages: list<Page>}>
     */
    public function sections(string $lang): array
    {
        $repo     = $this->pages->in($lang);
        $included = array_values(array_filter($repo->all(false), fn (Page $p): bool => $this->seo->discoverable($p)));
        if ($included === []) {
            return [];
        }
        $top = static fn (Page $p): string => $p->urlPath === '/' ? '/' : '/' . explode('/', trim($p->urlPath, '/'))[0];

        // Top-level paths that have included sub-pages get a section of their own.
        $deep = [];
        foreach ($included as $p) {
            if (substr_count(trim($p->urlPath, '/'), '/') > 0) {
                $deep[$top($p)] = true;
            }
        }
        $general = fn (Page $p): bool => $p->urlPath === '/' || ($top($p) === $p->urlPath && !isset($deep[$p->urlPath]));

        $wanted = $this->o['sections'];
        if ($wanted === []) {
            $wanted = ['/' => null];
            foreach ($repo->children('/', true) as $child) {
                if (isset($deep[$child->urlPath])) {
                    $wanted[$child->urlPath] = null;
                }
            }
            // Sub-pages under a top-level page that is not live in this language.
            foreach (array_keys($deep) as $path) {
                $wanted[$path] ??= null;
            }
        }

        $out = [];
        foreach ($wanted as $path => $heading) {
            $pages = array_values(array_filter($included, $path === '/'
                ? $general
                : static fn (Page $p): bool => $p->urlPath === $path || str_starts_with($p->urlPath, $path . '/')));
            if ($pages === []) {
                continue;
            }
            if (in_array($path, $this->o['newestFirst'], true)) {
                $pages = $this->newestFirst($pages, $path);
            }
            $out[] = [
                'heading' => $heading ?? $this->heading($path, $lang),
                'path'    => $path,
                'pages'   => $pages,
            ];
        }
        return $out;
    }

    private function heading(string $path, string $lang): string
    {
        if ($path === '/') {
            return self::PAGES[strtolower(substr($lang, 0, 2))] ?? 'Pages';
        }
        $page = $this->pages->in($lang)->find($path) ?? $this->pages->in($lang, true)->find($path);
        // A draft or members-only section keeps its title to itself.
        return $page !== null && $this->seo->isPublic($page) ? (Text::plain($page->title) ?: $path) : $path;
    }

    /**
     * The section's own page first, then the rest by publication date,
     * newest first; undated pages last, in their tree order.
     *
     * @param list<Page> $pages
     * @return list<Page>
     */
    private function newestFirst(array $pages, string $path): array
    {
        $head = array_values(array_filter($pages, static fn (Page $p) => $p->urlPath === $path));
        $rest = array_values(array_filter($pages, static fn (Page $p) => $p->urlPath !== $path));
        $keyed = [];
        foreach ($rest as $i => $p) {
            $ts = ($iso = $this->seo->published($p)) !== null ? (int) strtotime($iso) : null;
            $keyed[] = [$p, $ts, $i];
        }
        usort($keyed, static function (array $a, array $b): int {
            if ($a[1] === null || $b[1] === null) {
                return [$a[1] === null, $a[2]] <=> [$b[1] === null, $b[2]];
            }
            return [$b[1], $a[2]] <=> [$a[1], $b[2]];
        });
        return [...$head, ...array_column($keyed, 0)];
    }

    // ── llms-full.txt ────────────────────────────────────────────────────

    /**
     * Every included page as Markdown, in llms.txt order, without the
     * `fullExclude` templates, up to `fullLimit`. A page that fails to
     * render is logged and left out.
     *
     * @param string $variant visitor kind (blocks may list members-only pages)
     */
    public function full(string $lang = '', string $variant = 'anonymous'): string
    {
        $key = 'seo:llms-full:' . $this->seo->base() . ':' . $lang . ':' . $variant . $this->markdown->renderSignature();
        if (($hit = $this->cache?->get($key)) !== null) {
            return $hit;
        }
        $txt = $this->buildFull($lang);
        $this->cache?->set($key, $txt);
        return $txt;
    }

    private function buildFull(string $lang): string
    {
        $first = $lang !== '' ? $lang : $this->languages->default();
        $head  = Markdown::tidy(implode("\n\n", $this->preamble($first)));
        $parts = [];
        $bytes = strlen($head);
        $codes = $lang !== '' || !$this->languages->enabled() ? [$lang] : $this->languages->codes();
        foreach ($codes as $code) {
            foreach ($this->sections($code) as $section) {
                foreach ($section['pages'] as $page) {
                    if (in_array($page->template, $this->o['fullExclude'], true)) {
                        continue;
                    }
                    if ($this->o['fullPages'] !== null && count($parts) >= $this->o['fullPages']) {
                        break 3;
                    }
                    try {
                        $md = $this->markdown->page($page, 2);
                    } catch (\Throwable $e) {
                        $this->logger?->warning(sprintf('seo: llms-full.txt skipped %s: %s', $page->urlPath, $e->getMessage()), ['exception' => $e]);
                        continue;
                    }
                    if ($this->o['fullBytes'] !== null && $bytes + strlen($md) > $this->o['fullBytes']) {
                        break 3;
                    }
                    $bytes  += strlen($md) + 7;
                    $parts[] = trim($md);
                }
            }
        }
        return $head . "\n\n" . ($parts === [] ? '' : implode("\n\n* * *\n\n", $parts) . "\n");
    }
}
