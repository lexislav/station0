<?php

declare(strict_types=1);

namespace Station0\Service;

use Station0\Support\FieldSchema;
use Station0\Support\RequiredFields;

/**
 * Required fields of a page or collection item, by its schemas
 * ({@see RequiredFields}): page fields of the template manifest plus the
 * fields of every block of the body (builder templates only), or the fields
 * of `_collection.yaml`. Shared by the admin controllers (on a published
 * save) and `console fields:check` (stored content).
 *
 * The status is the caller's business ({@see RequiredFields::applies()}).
 * $translation = a translation file: `translate: false` fields and block
 * fields are left to the default language.
 */
final class RequiredCheck
{
    public function __construct(
        private readonly PageFields $pageFields,
        private readonly TemplateBlocks $templateBlocks,
        private readonly BlockRegistry $blocks,
        private readonly ?CollectionRepository $collections = null,
        /** The Layout block's name in messages (admin lang `block_columns`). */
        private readonly string $layoutLabel = 'Layout',
    ) {}

    /** @return list<array<string, mixed>> */
    public function page(Page $page, bool $translation = false): array
    {
        $fields  = $this->pageFields->definitions($page->template);
        $missing = RequiredFields::missing($fields, $this->pageFields->values($page, $fields), $translation);

        if ($this->templateBlocks->builderEnabled($page->template)) {
            $missing = [...$missing, ...RequiredFields::missingInBlocks(
                PageRenderer::blocksOf($page->body),
                fn (string $type): ?array => $this->blockSchema($type),
                $translation,
                $this->templateBlocks->columns($page->template)['allowed'],
                $this->layoutLabel,
            )];
        }
        return $missing;
    }

    /** @return list<array<string, mixed>> */
    public function item(CollectionItem $item, bool $translation = false): array
    {
        if ($this->collections === null) {
            return [];
        }
        return self::itemMissing($this->collections->schema($item->collection), $item, $translation);
    }

    /**
     * @param array<string, mixed> $schema  The collection's `_collection.yaml`.
     * @return list<array<string, mixed>>
     */
    public static function itemMissing(array $schema, CollectionItem $item, bool $translation = false): array
    {
        $fields = FieldSchema::normalize(is_array($schema['fields'] ?? null) ? $schema['fields'] : []);
        return RequiredFields::missing($fields, $item->extra, $translation);
    }

    /** @return array{label: string, fields: list<array<string, mixed>>}|null */
    private function blockSchema(string $type): ?array
    {
        $schema = $type === 'text' ? null : $this->blocks->schema($type);
        if ($schema === null) {
            return null;
        }
        return [
            'label'  => is_string($schema['label'] ?? null) ? $schema['label'] : $type,
            'fields' => FieldSchema::normalize(is_array($schema['fields'] ?? null) ? $schema['fields'] : []),
        ];
    }
}
