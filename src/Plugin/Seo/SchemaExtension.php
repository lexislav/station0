<?php

declare(strict_types=1);

namespace Station0\Plugin\Seo;

use Station0\Service\Page;

/**
 * Implemented by another plugin's class (the one listed in `plugins`) to
 * extend the `seo` plugin's JSON-LD graph of a page. Called only for pages
 * that get a graph (indexable, own canonical), after the built-in nodes and
 * before the template's `seo_schema` and the page's `Seo_jsonld`.
 *
 *   public function extendSchema(array $graph, Page $page, Resolver $seo, array $context): array
 *   {
 *       $graph[] = ['@type' => 'Event', '@id' => $seo->canonical($page) . '#event', …];
 *       return $graph;
 *   }
 */
interface SchemaExtension
{
    /**
     * @param list<array<string, mixed>> $graph   the nodes so far (`@id`s absolute)
     * @param array<string, mixed>       $context head_tags() context (Registrar::head())
     * @return list<array<string, mixed>> the graph to use
     */
    public function extendSchema(array $graph, Page $page, Resolver $seo, array $context): array;
}
