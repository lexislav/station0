<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;
use Symfony\Component\Yaml\Yaml;

/**
 * Per-file image defaults (0.49, `_media.yaml`): the admin route the image
 * field's lightbox uses, access by the owner's roles, the image field's
 * settings, the Twig `image_meta()` fallback, and the file never being an
 * asset.
 */
final class MediaMetaAppTest extends TestCase
{
    use BootsApp;

    private function app(?int $role = Role::EDITOR, array $config = []): App
    {
        return $this->boot([], $role, null, function (TestSite $site) use ($config): void {
            if ($config !== []) {
                $site->configure($config);
            }
            $site->write('site/templates/page.blocks.yaml', <<<'YAML'
                fields:
                  hero: { type: image, label: Hero }
                  hero_alt: { type: text, label: Hero alt }
                  shots:
                    type: list
                    label: Shots
                    item:
                      src: { type: image, label: Image }
                      alt: { type: text, label: Alt }
                YAML);
            $site->write('site/templates/page.twig', <<<'TWIG'
                {% set m = fields.hero|image_meta({alt: fields.hero_alt}) %}<img src="{{ fields.hero }}" alt="{{ m.alt }}" title="{{ m.title }}"><small>{{ m.copyright }}</small>
                {% for s in fields.shots %}{% set sm = image_meta(s.src, s) %}<i data-alt="{{ sm.alt }}"></i>{% endfor %}
                TWIG);
            $site->write('site/content/pages/about/page.txt', "Title: About\nStatus: published\nHero: team.png\nShots:\n  - src: team.png\n    alt: Own alt\n---\nAbout\n");
            $site->write('site/content/pages/about/team.png', 'png');
            $site->write('site/content/pages/about/_media.yaml', Yaml::dump(['team.png' => ['alt' => 'The team', 'title' => 'Our team', 'copyright' => 'Photo JN']]));
            $site->write('site/content/collections/products/_collection.yaml', "label: Products\ngroup: Shop\nroles: [admin]\nfields:\n  photo: { type: image, label: Photo }\n");
            $site->write('site/content/collections/products/chair/item.txt', "Title: Chair\nStatus: published\n---\n");
            $site->write('site/content/collections/products/chair/chair.png', 'png');
        });
    }

    public function testShowAnswersTheStoredDefaults(): void
    {
        $app  = $this->app();
        $res  = $this->get($app, '/admin/media-meta?url=' . rawurlencode('/media/about/team.png'));
        self::assertSame(200, $res->getStatusCode());
        self::assertStringContainsString('no-store', $res->getHeaderLine('Cache-Control'));
        $json = json_decode((string) $res->getBody(), true);
        self::assertSame('team.png', $json['file']);
        self::assertSame(['alt' => 'The team', 'title' => 'Our team', 'caption' => '', 'copyright' => 'Photo JN'], $json['defaults']);

        self::assertSame(404, $this->get($app, '/admin/media-meta?url=' . rawurlencode('/media/about/nope.png'))->getStatusCode());
        self::assertSame(404, $this->get($app, '/admin/media-meta?url=' . rawurlencode('/media/about/_media.yaml'))->getStatusCode());
        self::assertSame(404, $this->get($app, '/admin/media-meta?url=' . rawurlencode('https://example.com/a.png'))->getStatusCode());
    }

    public function testSaveWritesTheFileAndAnswersTheNewValues(): void
    {
        $app = $this->app();
        $res = $this->post($app, '/admin/media-meta', [
            'url'    => '/media/about/team.png',
            'values' => ['alt' => 'Team at work', 'caption' => 'Spring 2026', 'title' => '', 'evil' => 'x'],
        ], '/admin/pages/about/edit');
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $json = json_decode((string) $res->getBody(), true);
        self::assertTrue($json['saved']);
        self::assertSame('Team at work', $json['defaults']['alt']);

        $stored = Yaml::parseFile($this->site->dir . '/site/content/pages/about/_media.yaml');
        self::assertSame(['alt' => 'Team at work', 'caption' => 'Spring 2026', 'copyright' => 'Photo JN'], $stored['team.png']);
    }

    public function testAccessFollowsTheOwner(): void
    {
        // The products collection is limited to admins.
        $app = $this->app(Role::EDITOR);
        $url = rawurlencode('/media/_collections/products/chair/chair.png');
        self::assertSame(403, $this->get($app, '/admin/media-meta?url=' . $url)->getStatusCode());
        $res = $this->post($app, '/admin/media-meta', ['url' => '/media/_collections/products/chair/chair.png', 'values' => ['alt' => 'x']], '/admin/pages/about/edit');
        self::assertSame(403, $res->getStatusCode());
        self::assertFileDoesNotExist($this->site->dir . '/site/content/collections/products/chair/_media.yaml');

        $app = $this->app(Role::ADMIN);
        $res = $this->post($app, '/admin/media-meta', ['url' => '/media/_collections/products/chair/chair.png', 'values' => ['alt' => 'A chair']], '/admin/pages/about/edit');
        self::assertSame(200, $res->getStatusCode());
        self::assertSame('A chair', Yaml::parseFile($this->site->dir . '/site/content/collections/products/chair/_media.yaml')['chair.png']['alt']);

        $app = $this->app(null);
        self::assertSame(302, $this->get($app, '/admin/media-meta?url=' . rawurlencode('/media/about/team.png'))->getStatusCode());
    }

    public function testEditFormPassesTheEndpointAndLanguage(): void
    {
        $html = (string) $this->get($this->app(), '/admin/pages/about/edit')->getBody();
        self::assertStringContainsString('"url":"\/admin\/media-meta"', $html);
        self::assertStringContainsString('"metaSave":"Save defaults"', $html);
    }

    public function testTemplatesFallBackToTheDefaultsWhereTheirOwnValueIsEmpty(): void
    {
        $html = (string) $this->get($this->app(), '/about')->getBody();
        self::assertStringContainsString('alt="The team" title="Our team"', $html);
        self::assertStringContainsString('<small>Photo JN</small>', $html);
        // The row's own alt wins.
        self::assertStringContainsString('data-alt="Own alt"', $html);
    }

    public function testTranslationsReadTheirOwnLanguage(): void
    {
        $app = $this->app(Role::EDITOR, ['languages' => ['cs' => [], 'en' => []]]);
        file_put_contents($this->site->dir . '/site/content/pages/about/_media.yaml', Yaml::dump(['team.png' => ['alt' => ['cs' => 'Tým', 'en' => 'The team']]]));
        file_put_contents($this->site->dir . '/site/content/pages/about/page.en.txt', "Title: About EN\nStatus: published\n---\nAbout\n");

        $json = json_decode((string) $this->get($app, '/admin/media-meta?lang=en&url=' . rawurlencode('/media/about/team.png'))->getBody(), true);
        self::assertSame('The team', $json['defaults']['alt']);
        self::assertSame(['cs', 'en'], $json['languages']);

        $res = $this->post($app, '/admin/media-meta', ['url' => '/media/about/team.png', 'lang' => 'en', 'values' => ['alt' => 'Our team']], '/admin/pages/about/edit');
        self::assertSame(200, $res->getStatusCode());
        $stored = Yaml::parseFile($this->site->dir . '/site/content/pages/about/_media.yaml');
        self::assertSame(['cs' => 'Tým', 'en' => 'Our team'], $stored['team.png']['alt']);

        self::assertStringContainsString('alt="Tým"', (string) $this->get($this->reboot(Role::EDITOR), '/about')->getBody());
        self::assertStringContainsString('alt="Our team"', (string) $this->get($this->reboot(Role::EDITOR), '/en/about')->getBody());
    }

    public function testTheFileIsNeitherServedNorListed(): void
    {
        $app = $this->app();
        self::assertSame(404, $this->get($app, '/media/about/_media.yaml')->getStatusCode());
        $html = (string) $this->get($app, '/admin/pages/about/edit')->getBody();
        self::assertStringNotContainsString('data-name="_media.yaml"', $html);
    }
}
