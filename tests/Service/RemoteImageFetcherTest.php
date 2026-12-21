<?php

declare(strict_types=1);

namespace Station0\Tests\Service;

use PHPUnit\Framework\TestCase;
use Station0\Service\RemoteImageException;
use Station0\Service\RemoteImageFetcher;

/**
 * The SSRF guard of the paste image import: addresses, redirects, size and
 * type — with a fake resolver and transport (no network).
 */
final class RemoteImageFetcherTest extends TestCase
{
    private const PNG = "\x89PNG\r\n\x1a\n\0\0\0\rIHDR\0\0\0\x01\0\0\0\x01\x08\x06\0\0\0\x1f\x15\xc4\x89\0\0\0\rIDATx\x9cc\xf8\x0f\0\0\x01\x01\0\x05\x18\xd8N\0\0\0\0IEND\xaeB`\x82";

    /** @var list<array{url: string, ip: string}> */
    private array $requests = [];

    /**
     * @param array<string, list<string>> $dns
     * @param array<string, array{status: int, headers?: array<string, string>, body?: string}> $responses by URL
     */
    private function fetcher(array $dns, array $responses, int $max = 1000): RemoteImageFetcher
    {
        return new RemoteImageFetcher(
            $max,
            fn (string $host): array => $dns[$host] ?? [],
            function (string $url, string $host, int $port, string $ip, int $maxBytes) use ($responses): array {
                $this->requests[] = ['url' => $url, 'ip' => $ip];
                $r = $responses[$url] ?? ['status' => 404];
                return ['status' => $r['status'], 'headers' => $r['headers'] ?? [], 'body' => $r['body'] ?? ''];
            },
        );
    }

    private function refused(RemoteImageFetcher $f, string $url, string $why): void
    {
        try {
            $f->fetch($url);
            $this->fail('fetched ' . $url);
        } catch (RemoteImageException $e) {
            $this->assertStringContainsString($why, $e->getMessage(), $url);
        }
    }

    public function testFetchesAPublicImagePinnedToTheResolvedAddress(): void
    {
        $f = $this->fetcher(['lh3.googleusercontent.com' => ['142.250.1.1']],
            ['https://lh3.googleusercontent.com/docsz/AD_4nX' => ['status' => 200, 'body' => self::PNG]]);
        $img = $f->fetch('https://lh3.googleusercontent.com/docsz/AD_4nX');
        $this->assertSame(['image/png', 'png', 'pasted-image.png'], [$img['mime'], $img['ext'], $img['name']]);
        $this->assertSame([['url' => 'https://lh3.googleusercontent.com/docsz/AD_4nX', 'ip' => '142.250.1.1']], $this->requests);

        $named = $this->fetcher(['cdn.example' => ['93.184.216.34']], ['https://cdn.example/a/Team%20photo.jpg' => ['status' => 200, 'body' => self::PNG]]);
        $this->assertSame('Team photo.png', $named->fetch('https://cdn.example/a/Team%20photo.jpg')['name'], 'own name, sniffed extension');
    }

    public function testPrivateAndReservedAddressesAreRefused(): void
    {
        $f = $this->fetcher([
            'intranet.example' => ['10.0.0.5'],
            'mixed.example'    => ['93.184.216.34', '127.0.0.1'],
            'metadata.example' => ['169.254.169.254'],
            'six.example'      => ['::ffff:192.168.1.1'],
        ], []);
        foreach (['http://127.0.0.1/x.png', 'http://[::1]/x.png', 'http://intranet.example/x.png', 'http://mixed.example/x.png',
            'http://metadata.example/latest', 'http://six.example/x.png', 'http://0.0.0.0/x.png', 'http://100.64.1.1/x.png',
            'http://224.0.0.1/x.png', 'http://[fe80::1]/x.png', 'http://[64:ff9b::a00:1]/x.png'] as $url) {
            $this->refused($f, $url, 'Address not allowed');
        }
        $this->assertSame([], $this->requests, 'no connection was made');
        $this->refused($f, 'http://nowhere.example/x.png', 'Host not found');
        foreach (['file:///etc/passwd', 'ftp://x.example/a.png', 'gopher://x.example/', 'http://user:pw@x.example/a.png', '/relative.png'] as $url) {
            try {
                $f->fetch($url);
                $this->fail('fetched ' . $url);
            } catch (RemoteImageException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testEveryRedirectTargetIsCheckedAgain(): void
    {
        $f = $this->fetcher(['a.example' => ['93.184.216.34'], 'internal.example' => ['192.168.0.10']], [
            'https://a.example/img'    => ['status' => 302, 'headers' => ['location' => 'http://internal.example/secret.png']],
            'https://a.example/rel'    => ['status' => 301, 'headers' => ['location' => '/ok.png']],
            'https://a.example/ok.png' => ['status' => 200, 'body' => self::PNG],
            'https://a.example/meta'   => ['status' => 307, 'headers' => ['location' => 'http://169.254.169.254/latest/meta-data']],
        ]);
        $this->refused($f, 'https://a.example/img', 'Address not allowed');
        $this->refused($f, 'https://a.example/meta', 'Address not allowed');
        $this->assertSame('ok.png', $f->fetch('https://a.example/rel')['name']);
        $this->assertNotContains('http://internal.example/secret.png', array_column($this->requests, 'url'));
    }

    public function testRedirectLoopsStop(): void
    {
        $loop = [];
        for ($i = 0; $i < 6; $i++) {
            $loop['https://a.example/' . $i] = ['status' => 302, 'headers' => ['location' => '/' . ($i + 1)]];
        }
        $f = $this->fetcher(['a.example' => ['93.184.216.34']], $loop);
        $this->refused($f, 'https://a.example/0', 'Too many redirects');
        $this->assertCount(RemoteImageFetcher::MAX_REDIRECTS + 1, $this->requests);
    }

    public function testOversizedAndNonImagesAreRefused(): void
    {
        $f = $this->fetcher(['a.example' => ['93.184.216.34']], [
            'https://a.example/big.png'  => ['status' => 200, 'body' => self::PNG . str_repeat("\0", 2000)],
            'https://a.example/says.png' => ['status' => 200, 'headers' => ['content-length' => '99999999'], 'body' => self::PNG],
            'https://a.example/page.png' => ['status' => 200, 'headers' => ['content-type' => 'image/png'], 'body' => '<html><body>hi</body></html>'],
            'https://a.example/x.php'    => ['status' => 200, 'body' => '<?php echo 1;'],
            'https://a.example/gone.png' => ['status' => 404],
        ]);
        $this->refused($f, 'https://a.example/big.png', 'too large');
        $this->refused($f, 'https://a.example/says.png', 'too large');
        $this->refused($f, 'https://a.example/page.png', 'Not an image');
        $this->refused($f, 'https://a.example/x.php', 'Not an image');
        $this->refused($f, 'https://a.example/gone.png', 'HTTP 404');
    }

    public function testSvgIsSanitized(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(2)</script><rect width="1" height="1"/></svg>';
        $f   = $this->fetcher(['a.example' => ['93.184.216.34']], ['https://a.example/i.svg' => ['status' => 200, 'body' => $svg]]);
        $img = $f->fetch('https://a.example/i.svg');
        $this->assertSame('image/svg+xml', $img['mime']);
        $this->assertStringNotContainsString('script', $img['bytes']);
        $this->assertStringNotContainsString('onload', $img['bytes']);
    }

    public function testTheRealResolverRefusesLocalhostBeforeConnecting(): void
    {
        $f = new RemoteImageFetcher(1000, null, function (): array {
            $this->fail('no request expected');
        });
        $this->refused($f, 'http://localhost/x.png', 'Address not allowed');
    }

    public function testPublicAddresses(): void
    {
        $this->assertTrue(RemoteImageFetcher::isPublic('8.8.8.8'));
        $this->assertTrue(RemoteImageFetcher::isPublic('2001:4860:4860::8888'));
        foreach (['127.0.0.1', '10.1.2.3', '172.16.0.1', '192.168.1.1', '169.254.1.1', '100.64.0.1', '0.0.0.0', '255.255.255.255',
            '198.18.0.1', '::1', '::', 'fc00::1', 'fe80::1', 'ff02::1', '::ffff:10.0.0.1', '2002:a00:1::', 'not-an-ip',
            '64:ff9b::a00:1', '64:ff9b:1::a00:1', '64:ff9b:1::808:808'] as $ip) {
            $this->assertFalse(RemoteImageFetcher::isPublic($ip), $ip);
        }
    }
}
