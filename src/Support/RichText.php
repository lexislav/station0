<?php

declare(strict_types=1);

namespace Station0\Support;

/**
 * The value of a `type: markdown` field in a template: the rendered HTML,
 * printed unescaped (`{{ fields.intro }}` — registered as a safe class for
 * the `html` strategy in Bootstrap), with the stored Markdown beside it
 * (`{{ fields.intro.markdown }}`). The `markdown` filter returns the HTML
 * unchanged, so `{{ fields.intro|markdown }}` keeps working.
 *
 * An empty field is never a RichText but `''` (falsy in `{% if %}`), see
 * PageRenderer::richText().
 */
final class RichText implements \Stringable, \Countable, \JsonSerializable
{
    public function __construct(
        public readonly string $markdown,
        public readonly string $html,
    ) {}

    public function __toString(): string
    {
        return $this->html;
    }

    /** Plain text of the HTML (no tags, entities decoded, whitespace collapsed). */
    public function text(): string
    {
        $html = preg_replace('~<(/?(?:p|div|li|h[1-6]|br|hr|tr|td|th|blockquote|pre|ul|ol|table)\b)~i', ' <$1', $this->html) ?? $this->html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    public function count(): int
    {
        return mb_strlen($this->html);
    }

    public function jsonSerialize(): string
    {
        return $this->html;
    }
}
