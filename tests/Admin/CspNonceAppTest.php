<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * Admin CSP without 'unsafe-inline': every admin response names a fresh
 * nonce, every inline script of a rendered admin page carries it, and no
 * template uses on…= handlers or javascript: URLs (they would never run).
 */
final class CspNonceAppTest extends TestCase
{
    use BootsApp;

    private const PLUGINS = ['redirects' => [], 'seo' => ['canonicalBase' => 'https://example.com'], 'analytics' => []];

    /** Screens with inline scripts or former inline handlers. */
    private const SCREENS = [
        '/admin',
        '/admin/pages',
        '/admin/pages/new',
        '/admin/pages/about/edit',
        '/admin/pages/blog/edit',
        '/admin/collections',
        '/admin/collections/news',
        '/admin/collections/news/new',
        '/admin/collections/news/chair/edit',
        '/admin/tasks',
        '/admin/tasks/hello',
        '/admin/profile',
        '/admin/settings',
        '/admin/search-log',
        '/admin/users',
        '/admin/users/new',
        '/admin/redirects',
        '/admin/redirects/404',
        '/admin/analytics',
        '/admin/seo/settings',
    ];

    private static function prepare(TestSite $site): void
    {
        $site->configure(['search' => ['log' => true]]);
        $site->write('site/content/pages/about/page.txt', "Title: About\nStatus: published\n---\nHello.\n");
        $site->write('site/content/pages/blog/page.txt', "Title: Blog\nStatus: published\nAllowedChildTemplates: page\n---\n");
        $site->write('site/content/pages/blog/one/page.txt', "Title: One\nStatus: published\n---\nPost.\n");
        $site->write('site/content/collections/news/_collection.yaml', "label: News\nfields:\n  photo:\n    type: image\n    label: Photo\n  tint:\n    type: color\n    label: Tint\n");
        $site->write('site/content/collections/news/chair/item.txt', "Title: Chair\nStatus: published\nPhoto: chair.jpg\nTint: '#ff0000'\n---\nBody.\n");
        $site->write('site/tasks/hello.php', "<?php return ['label' => 'Hello', 'confirm' => 'Sure?', 'run' => fn () => 0];\n");
    }

    private static function nonceOf(string $csp): string
    {
        self::assertMatchesRegularExpression("#^frame-ancestors 'none'; script-src 'self' 'nonce-[A-Za-z0-9+/]{22}=='; object-src 'none'; base-uri 'self'$#", $csp);
        self::assertStringNotContainsString('unsafe-inline', $csp);
        preg_match("#'nonce-([^']+)'#", $csp, $m);
        return $m[1];
    }

    public function testEveryInlineScriptCarriesTheRequestNonce(): void
    {
        $app = $this->boot(self::PLUGINS, Role::ADMIN, null, self::prepare(...));
        $seen = [];
        foreach (self::SCREENS as $path) {
            $res = $this->get($app, $path);
            self::assertSame(200, $res->getStatusCode(), $path);
            $nonce = self::nonceOf($res->getHeaderLine('Content-Security-Policy'));
            self::assertArrayNotHasKey($nonce, $seen, "{$path}: the nonce is new per request");
            $seen[$nonce] = true;

            $html = (string) $res->getBody();
            preg_match_all('#<script\b([^>]*)>#i', $html, $tags);
            $inline = 0;
            foreach ($tags[1] as $attrs) {
                if (preg_match('#\bsrc=#', $attrs) || preg_match('#type="application/(?:ld\+)?json"#', $attrs)) {
                    continue;
                }
                $inline++;
                self::assertStringContainsString('nonce="' . $nonce . '"', $attrs, "{$path}: <script{$attrs}>");
            }
            self::assertGreaterThan(0, $inline, $path);

            // Tags outside script bodies: no event-handler attributes, no javascript: URLs.
            $markup = preg_replace('#<script\b[^>]*>.*?</script>#is', '', $html) ?? '';
            self::assertDoesNotMatchRegularExpression('#<[a-z][^>]*\son[a-z]+\s*=#i', $markup, $path);
            self::assertStringNotContainsStringIgnoringCase('javascript:', $markup, $path);
        }
    }

    public function testSignInPagesGetANonceToo(): void
    {
        $app = $this->boot([], null);
        $a = $this->get($app, '/admin/login');
        $b = $this->get($app, '/admin/login');
        self::assertNotSame(self::nonceOf($a->getHeaderLine('Content-Security-Policy')), self::nonceOf($b->getHeaderLine('Content-Security-Policy')));
    }

    public function testFormerInlineHandlersBecameDataAttributes(): void
    {
        $app  = $this->boot(self::PLUGINS, Role::ADMIN, null, self::prepare(...));
        $form = (string) $this->get($app, '/admin/collections/news/chair/edit')->getBody();
        self::assertMatchesRegularExpression('#<form[^>]+id="delete-item-form"[^>]+data-confirm="[^"]+"#', $form);
        // A stored bare filename previews the item's own file (image field, 0.46: a broken
        // preview is handled by image-field.js — "File not found" — no inline onerror).
        self::assertMatchesRegularExpression('#class="img-field-img"[^>]+data-full="/media/_collections/news/chair/chair\.jpg"#', $form);
        self::assertStringContainsString('data-mirror="f-tint"', $form);
        self::assertStringContainsString('data-mirror="f-tint-picker"', $form);
        self::assertMatchesRegularExpression('#<script src="/admin/assets/admin\.js\?v=[0-9a-f]{10}"></script>#', $form);
    }

    public function testCmdSSavesBothEditForms(): void
    {
        $app = $this->boot(self::PLUGINS, Role::ADMIN, null, self::prepare(...));
        foreach (['/admin/pages/about/edit', '/admin/pages/new', '/admin/collections/news/chair/edit', '/admin/collections/news/new'] as $path) {
            $html = (string) $this->get($app, $path)->getBody();
            self::assertSame(1, preg_match_all('#<button[^>]+id="save-btn"[^>]+data-save-shortcut#', $html), $path);
        }
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/admin/assets/admin.js');
        self::assertStringContainsString("document.querySelector('[data-save-shortcut]')", $js);
    }

    /** A guard over the sources: an inline handler would be silently dead in the admin. */
    public function testTemplatesHaveNoInlineHandlersOrBareScripts(): void
    {
        $root  = dirname(__DIR__, 2);
        $files = array_merge(
            glob($root . '/admin/templates/{,*/,*/*/}*.twig', GLOB_BRACE) ?: [],
            glob($root . '/src/Plugin/*/templates/{,*/}*.twig', GLOB_BRACE) ?: [],
        );
        self::assertNotEmpty($files);
        foreach ($files as $file) {
            $src = (string) file_get_contents($file);
            $rel = substr($file, strlen($root) + 1);
            self::assertDoesNotMatchRegularExpression('#\son(?:[a-z]+)\s*=\s*["\']#i', $src, "{$rel}: inline on…= handler");
            self::assertStringNotContainsStringIgnoringCase('javascript:', $src, $rel);
            preg_match_all('#<script\b([^>]*)>#i', $src, $tags);
            foreach ($tags[1] as $attrs) {
                if (preg_match('#\bsrc=#', $attrs) || str_contains($attrs, 'application/json')) {
                    continue;
                }
                self::assertStringContainsString('nonce="{{ csp_nonce() }}"', $attrs, "{$rel}: <script{$attrs}>");
            }
        }
    }
}
