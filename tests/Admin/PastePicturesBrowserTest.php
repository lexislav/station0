<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * Cut / copy and paste of a page's own pictures between its texts
 * (admin/assets/paste.js), in headless Chrome with the real ToastUI bundle and
 * the real answers of `POST /admin/paste`: a first run collects the requests,
 * the app answers them, the second run gets the answers.
 */
final class PastePicturesBrowserTest extends TestCase
{
    use BootsApp;
    use HeadlessChrome;

    private function chromeRun(array $answers): array
    {
        $page = (string) file_get_contents(dirname(__DIR__) . '/js/browser/paste-pictures.html');
        $page = str_replace('../../../admin/', 'file://' . dirname(__DIR__, 2) . '/admin/', $page);
        $json = json_encode((object) $answers, JSON_THROW_ON_ERROR | JSON_HEX_TAG);
        $this->site->write('paste.html', str_replace('/*SERVER*/', 'window.SERVER = ' . $json . ';', $page));
        $dom = $this->dumpDom('file://' . $this->site->dir . '/paste.html');
        self::assertSame(1, preg_match('~<pre id="result">(.*?)</pre>~s', $dom, $m), 'no result from Chrome');
        $out = json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true);
        self::assertIsArray($out, $m[1]);
        return $out;
    }

    public function testAPagesOwnPicturesStayForeignOnesDoNot(): void
    {
        $this->boot([], Role::ADMIN, null, static function (TestSite $site): void {
            $site->write('site/content/pages/about/page.txt', "Title: About\nStatus: published\n---\nHi\n");
        });
        $answers = [];
        foreach ($this->chromeRun([])['asked'] as $key => $request) {
            self::assertSame('/admin/paste', $request['url']);
            unset($request['fields']['n'], $request['fields']['v']);
            $res = $this->post($this->reboot(), '/admin/paste', $request['fields'], '/admin/pages/about/edit');
            self::assertSame(200, $res->getStatusCode());
            $answers[$key] = json_decode((string) $res->getBody(), true, flags: JSON_THROW_ON_ERROR);
        }
        self::assertGreaterThan(50, count($answers));

        $rows = $this->chromeRun($answers)['rows'];
        self::assertGreaterThan(300, count($rows));
        self::assertSame([], array_values(array_filter($rows, static fn (array $r): bool => !$r['ok'])));
    }
}
