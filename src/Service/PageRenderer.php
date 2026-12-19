<?php

declare(strict_types=1);

namespace Station0\Service;

use League\CommonMark\MarkdownConverter;
use League\CommonMark\Parser\MarkdownParser;
use League\CommonMark\Renderer\HtmlRenderer;
use Station0\Support\FieldSchema;
use Station0\Support\MarkdownFormat;
use Station0\Support\RichText;
use Station0\Support\Typography;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Renders a page body that is stored as a YAML list of typed blocks.
 *
 * Asset references inside blocks are stored *relative to the page* —
 * a bare filename like "team-photo.jpg" — and resolved at render time
 * to "/media/{page-url-path}/team-photo.jpg". This keeps stored content
 * stable across page moves: the directory rename takes the assets with it,
 * and the references never had an absolute path baked in.
 *
 * Block format:
 *
 *   - type: text
 *     body: |
 *       # Markdown content
 *
 *   - type: gallery
 *     columns: 3
 *     images:
 *       - src: photo.jpg
 *         alt: Photo
 */
final class PageRenderer
{
    /** Default max CSS width of markdown images (config `thumbs.markdown`, 0 = off). */
    public const MARKDOWN_THUMB_WIDTH = 1200;

    public function __construct(
        private readonly MarkdownConverter $converter,
        private readonly BlockRegistry $blocks,
        private readonly FileCache $cache,
        private readonly MediaService $media,
        private readonly ?ThumbService $thumbs = null,
        private readonly int $markdownThumbWidth = self::MARKDOWN_THUMB_WIDTH,
        private readonly ?VisibilityHorizon $horizon = null,
        /**
         * Extra cache-key part for output that differs per visitor — blocks
         * that list pages hide members-only ones from anonymous visitors
         * (see AccessPolicy::visiblePages()), so signed-in and anonymous
         * renders are cached apart.
         *
         * @var (\Closure(): string)|null
         */
        private readonly ?\Closure $variant = null,
        /** Config `typography` (null = off), applied to Markdown between parsing and rendering. */
        private readonly ?Typography $typography = null,
        /**
         * Language of the current request ('' = monolingual site), for typography.
         *
         * @var (\Closure(): string)|null
         */
        private readonly ?\Closure $language = null,
        /**
         * The text block's `format` / `tools` / `typography` on pages of a
         * template (TemplateBlocks::textBlock()); null = full, every tool,
         * typography on.
         *
         * @var (\Closure(string): array{format: string, tools: list<string>|null, typography?: bool})|null
         */
        private readonly ?\Closure $textBlock = null,
    ) {}

    private ?MarkdownParser $parser = null;
    private ?HtmlRenderer $htmlRenderer = null;

    private function language(): string
    {
        return $this->language !== null ? ($this->language)() : '';
    }

    public function render(Page $page, int $sourceMtime): string
    {
        // Drop cached HTML once a scheduled PublishAt / ExpireAt has passed.
        $this->horizon?->check();
        // $sourceMtime covers the translation file too (ContentRepository::mtime()).
        $key = 'page:' . sha1($page->filePath) . ':' . $sourceMtime
            . ($page->lang !== '' ? ':' . $page->lang : '')
            . ($this->variant !== null ? ':' . ($this->variant)() : '')
            . ($this->typography !== null ? ':t' . $this->typography->signature($this->language()) : '');
        $text = $this->textBlockOf($page->template);
        if ($text['format'] !== MarkdownFormat::FULL || $text['tools'] !== null || !$text['typography']) {
            $key .= ':x' . $text['format'] . '.' . implode(',', $text['tools'] ?? [])
                . ($text['typography'] ? '' : '.n');
        }
        // Block schemas decide how their fields render (format, tools,
        // typography): a schema edit is a new key, no cache:clear needed.
        $schemas = $this->blocks->signature();
        if ($schemas !== '') {
            $key .= ':s' . $schemas;
        }
        $hit = $this->cache->get($key);
        if ($hit !== null) {
            return $hit;
        }
        $html = $this->renderBody($page->body, $page->urlPath, $text);
        $this->cache->set($key, $html);
        return $html;
    }

    /** @return list<array<string, mixed>> */
    public function parseBlocks(string $body): array
    {
        return self::blocksOf($body);
    }

    /**
     * A page body as blocks: a YAML block list, else one `text` block
     * (plain Markdown), [] when empty.
     *
     * @return list<array<string, mixed>>
     */
    public static function blocksOf(string $body): array
    {
        $body = trim($body);
        if ($body === '') {
            return [];
        }
        try {
            $data = Yaml::parse($body);
            if (is_array($data) && array_is_list($data) && isset($data[0]['type'])) {
                return $data;
            }
        } catch (ParseException) {}

        // Legacy / plain markdown → treat as a single text block
        return [['type' => 'text', 'body' => $body]];
    }

    /** @return array{format: string, tools: list<string>|null, typography: bool} */
    private function textBlockOf(string $template): array
    {
        $spec = $this->textBlock !== null && $template !== '' ? ($this->textBlock)($template) : null;
        return [
            'format'     => MarkdownFormat::normalize($spec['format'] ?? null),
            'tools'      => MarkdownFormat::normalizeTools($spec['tools'] ?? null),
            'typography' => ($spec['typography'] ?? true) !== false,
        ];
    }

    /** @param array{format: string, tools: list<string>|null, typography: bool}|null $text */
    private function renderBody(string $body, string $pageUrlPath, ?array $text = null): string
    {
        $html = '';
        foreach ($this->parseBlocks($body) as $block) {
            $html .= $this->renderBlock($block, $pageUrlPath, $text);
        }
        return $html;
    }

    /**
     * @param array<string, mixed> $block
     * @param array{format: string, tools: list<string>|null, typography: bool}|null $text
     */
    private function renderBlock(array $block, string $pageUrlPath, ?array $text = null): string
    {
        $type = $block['type'] ?? 'text';

        if ($type === 'text') {
            return $this->markdown((string) ($block['body'] ?? ''), $pageUrlPath,
                $text['format'] ?? MarkdownFormat::FULL, $text['tools'] ?? null, $text['typography'] ?? true);
        }

        if ($this->blocks->exists($type)) {
            $resolved = $this->resolveBlockAssets($block, $pageUrlPath);
            return $this->blocks->render($type, $resolved, $pageUrlPath);
        }

        return '<!-- unknown block type: ' . htmlspecialchars($type) . ' -->';
    }

    /**
     * Markdown → HTML the way text blocks get it: bare image filenames resolved
     * against $pageUrlPath (skipped when null), then thumbnails. Also behind the
     * `markdown` Twig filter for block templates and page fields.
     *
     * $format = a `markdown` field's `format:` (MarkdownFormat), $tools its
     * `tools:` list: what they do not allow is rendered as text; `full` without
     * tools (default) renders everything. $typography false = no typography
     * (a field's `typography: false`, `|markdown(typography: false)`), even
     * when it is on for the language.
     *
     * @param list<string>|null $tools
     */
    public function markdown(string $markdown, ?string $pageUrlPath = null, string $format = MarkdownFormat::FULL, ?array $tools = null, bool $typography = true): string
    {
        if ($pageUrlPath !== null) {
            $markdown = $this->rewriteMarkdownAssets($markdown, $pageUrlPath);
        }
        return $this->thumbnailImages($this->toHtml($markdown, MarkdownFormat::normalize($format), $tools, $typography));
    }

    /**
     * CommonMark, with typography on the parsed text nodes when it is on for
     * the language and the field's format applied to the parsed document.
     */
    /** @param list<string>|null $tools */
    private function toHtml(string $markdown, string $format = MarkdownFormat::FULL, ?array $tools = null, bool $typography = true): string
    {
        $lang  = $this->language();
        $typo  = $typography && $this->typography !== null && $this->typography->rules($lang) !== null;
        if (!$typo && $format === MarkdownFormat::FULL && $tools === null) {
            return $this->converter->convert($markdown)->getContent();
        }
        $env = $this->converter->getEnvironment();
        $this->parser       ??= new MarkdownParser($env);
        $this->htmlRenderer ??= new HtmlRenderer($env);
        $document = $this->parser->parse($markdown);
        MarkdownFormat::restrict($document, $format, true, $tools);
        if ($typo) {
            $this->typography->document($document, $lang);
        }
        return $this->htmlRenderer->renderDocument($document)->getContent();
    }

    /** A plain string with the current language's typography (Twig `|typo`). */
    public function typo(?string $text): string
    {
        $text = (string) $text;
        return $this->typography === null ? $text : $this->typography->text($text, $this->language());
    }

    /**
     * The template value of a `type: markdown` field: a RichText (HTML via
     * markdown(), the source beside it), or '' when the field is empty — so
     * `{% if fields.intro %}` stays false for an empty field.
     */
    /** @param list<string>|null $tools */
    public function richText(mixed $markdown, ?string $pageUrlPath = null, string $format = MarkdownFormat::FULL, ?array $tools = null, bool $typography = true): RichText|string
    {
        if ($markdown instanceof RichText) {
            return $markdown;
        }
        $markdown = is_scalar($markdown) ? (string) $markdown : '';
        if (trim($markdown) === '') {
            return '';
        }
        return new RichText($markdown, $this->markdown($markdown, $pageUrlPath, $format, $tools, $typography));
    }

    /**
     * Schema-described values (a block, page fields) for a template: `image` /
     * `file` refs → /media URLs, `markdown` fields → RichText (a field's
     * `format:` / `tools:` / `typography: false` applied).
     *
     * @param array<string, mixed>       $data
     * @param list<array<string, mixed>> $fields
     * @return array<string, mixed>
     */
    public function resolveFields(array $data, array $fields, string $pageUrlPath): array
    {
        return $this->media->resolveFieldRefs($data, $fields, $pageUrlPath, $this->richText(...));
    }

    /**
     * Walk a block's data using its schema and resolve any value bound to
     * an `image` field (including images nested inside list items) from
     * a bare filename to a /media/... URL; `markdown` fields become RichText.
     *
     * @param array<string, mixed> $block
     * @return array<string, mixed>
     */
    private function resolveBlockAssets(array $block, string $pageUrlPath): array
    {
        $schema = $this->blocks->schema((string) $block['type']);
        if (!$schema) {
            return $block;
        }
        $fields = FieldSchema::normalize($schema['fields'] ?? []);
        return $this->resolveFields($block, $fields, $pageUrlPath);
    }

    /**
     * Rewrite markdown image references (![alt](src)) so that bare filenames
     * resolve against the current page. Absolute URLs and external URLs are
     * left untouched.
     */
    private function rewriteMarkdownAssets(string $markdown, string $pageUrlPath): string
    {
        // Matches ![alt](src "optional title")
        $pattern = '/(!\[[^\]]*\])\(\s*([^)\s]+)((?:\s+"[^"]*")?\s*)\)/';
        return (string) preg_replace_callback($pattern, function (array $m) use ($pageUrlPath) {
            $resolved = $this->media->resolveRef($m[2], $pageUrlPath);
            return $m[1] . '(' . $resolved . $m[3] . ')';
        }, $markdown);
    }

    /**
     * Point `<img>` tags of converted markdown at thumbnails: `src` capped at
     * the configured width, plus a 2x candidate for high-density screens and
     * lazy loading. Images the thumbnailer leaves alone (external, SVG, already
     * small enough) are not touched.
     */
    private function thumbnailImages(string $html): string
    {
        if ($this->thumbs === null || $this->markdownThumbWidth <= 0 || !str_contains($html, '<img')) {
            return $html;
        }
        $width = $this->markdownThumbWidth;
        return (string) preg_replace_callback('/<img\s[^>]*>/i', function (array $m) use ($width) {
            $tag = $m[0];
            if (!preg_match('/\ssrc="([^"]*)"/i', $tag, $src)) {
                return $tag;
            }
            $original = html_entity_decode($src[1], ENT_QUOTES | ENT_HTML5);
            $x1 = $this->thumbs->url($original, $width);
            if ($x1 === $original) {
                return $tag;
            }
            $x2  = $this->thumbs->url($original, $width * 2);
            $esc = fn (string $v) => htmlspecialchars($v, ENT_QUOTES | ENT_HTML5);
            $attrs = ' src="' . $esc($x1) . '" srcset="' . $esc($x1) . ' 1x, ' . $esc($x2) . ' 2x"';
            if (!preg_match('/\sloading=/i', $tag)) {
                $attrs .= ' loading="lazy"';
            }
            return (string) preg_replace_callback('/\ssrc="[^"]*"/i', fn () => $attrs, $tag, 1);
        }, $html);
    }
}
