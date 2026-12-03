<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Fixtures;

use Station0\Plugin\BasePlugin;
use Station0\Plugin\PluginFields;
use Station0\Plugin\Registrar;

/** head(), pageFields() and reservePaths() (PluginHeadFieldsAppTest). */
final class HeadFieldsPlugin extends BasePlugin
{
    public function name(): string
    {
        return 'sample-seo';
    }

    protected function defaults(): array
    {
        return ['throw' => false];
    }

    public function register(Registrar $r): void
    {
        $r->pageFields('page', 'meta', 'Sample SEO', [
            'description' => ['type' => 'textarea', 'label' => 'Description'],
            'noindex'     => ['type' => 'boolean', 'label' => 'Hide'],
            'canonical'   => ['type' => 'text', 'label' => 'Canonical', 'translate' => false],
        ]);
        $r->pageFields('page:/blog', 'blog', 'Blog extras', [
            'teaser' => ['type' => 'text', 'label' => 'Teaser'],
        ]);
        $r->pageFields('page', 'admins', 'Admins only', [
            'secret' => ['type' => 'text', 'label' => 'Secret', 'default' => 'seeded'],
        ], 'admin');

        if ($this->config('throw')) {
            $r->head(function (): string {
                throw new \RuntimeException('head boom');
            });
        }
        $r->head(function (array $c) use ($r): ?string {
            $desc = $c['page'] !== null ? (string) $r->get(PluginFields::class)->values('sample-seo', $c['page'])['description'] : '';
            return sprintf(
                '<meta name="x-head" content="%s|%d|%s|%s|%s">',
                htmlspecialchars($desc, ENT_QUOTES),
                $c['status'],
                htmlspecialchars($c['path'], ENT_QUOTES),
                htmlspecialchars($c['request']?->getUri()->getQuery() ?? '-', ENT_QUOTES),
                $c['lang'],
            );
        });
        $r->head(fn (): string => '<meta name="x-second" content="2">');

        $r->reservePaths('/robots.txt');
        $r->publicRoutes(function ($app) {
            $app->get('/robots.txt', function ($request, $response) {
                $response->getBody()->write("User-agent: *\n");
                return $response->withHeader('Content-Type', 'text/plain');
            });
        });
    }
}
