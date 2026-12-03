<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Fixtures;

use Station0\Plugin\BasePlugin;
use Station0\Plugin\Registrar;
use Station0\Plugin\Seo\Resolver;
use Station0\Plugin\Seo\SchemaExtension;
use Station0\Service\Page;

/** Extends the seo plugin's JSON-LD graph (SeoSchemaAppTest). */
final class SchemaPlugin extends BasePlugin implements SchemaExtension
{
    public function name(): string
    {
        return 'schema-sample';
    }

    public function register(Registrar $r): void {}

    public function extendSchema(array $graph, Page $page, Resolver $seo, array $context): array
    {
        $graph[] = ['@type' => 'Event', '@id' => $seo->canonical($page) . '#plugin-event', 'name' => 'From a plugin',
            'startDate' => '2026-12-24', 'location' => ['@type' => 'Place', 'name' => 'Hall']];
        return $graph;
    }
}
