<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Station0\Support\ClientIp;

/** Client address behind trusted proxies: spoofed and multi-hop X-Forwarded-For, Forwarded, https. */
final class ClientIpTest extends TestCase
{
    private function request(string $peer, array $headers = [], string $url = 'http://example.org/'): \Psr\Http\Message\ServerRequestInterface
    {
        $r = (new ServerRequestFactory())->createServerRequest('GET', $url, ['REMOTE_ADDR' => $peer]);
        foreach ($headers as $k => $v) {
            $r = $r->withHeader($k, $v);
        }
        return $r;
    }

    public function testNothingTrustedByDefault(): void
    {
        $ip = ClientIp::fromConfig([]);
        self::assertFalse($ip->configured());
        self::assertSame('10.0.0.1', $ip->of($this->request('10.0.0.1', ['X-Forwarded-For' => '198.51.100.7'])));
        self::assertSame('10.0.0.1', ClientIp::fromRequest($this->request('10.0.0.1', ['X-Forwarded-For' => '198.51.100.7'])));
    }

    public function testRightMostUntrustedAddressWins(): void
    {
        $ip = ClientIp::fromConfig(['proxy' => ['trusted' => 'auto']]);
        self::assertTrue($ip->configured());
        // Single hop.
        self::assertSame('198.51.100.7', $ip->of($this->request('10.0.0.1', ['X-Forwarded-For' => '198.51.100.7'])));
        // The client prepended a fake address: our proxy appended the real one on the right.
        self::assertSame('198.51.100.7', $ip->of($this->request('10.0.0.1', ['X-Forwarded-For' => '1.2.3.4, 198.51.100.7'])));
        // Two of our proxies (CDN edge → internal LB): skip both.
        self::assertSame('198.51.100.7', $ip->of($this->request('10.0.0.1', ['X-Forwarded-For' => '6.6.6.6, 198.51.100.7, 10.0.0.2'])));
        // Every hop ours: the left-most.
        self::assertSame('192.168.1.10', $ip->of($this->request('127.0.0.1', ['X-Forwarded-For' => '192.168.1.10, 10.0.0.2'])));
        // A direct visitor (public peer) can't choose its address with the header.
        self::assertSame('203.0.113.5', $ip->of($this->request('203.0.113.5', ['X-Forwarded-For' => '198.51.100.7'])));
        // Garbage stops the walk: nothing left of it is believed.
        self::assertSame('10.0.0.2', $ip->of($this->request('10.0.0.1', ['X-Forwarded-For' => '6.6.6.6, unknown, 10.0.0.2'])));
        self::assertSame('10.0.0.1', $ip->of($this->request('10.0.0.1', ['X-Forwarded-For' => 'nonsense'])));
        // Ports and brackets.
        self::assertSame('198.51.100.7', $ip->of($this->request('10.0.0.1', ['X-Forwarded-For' => '198.51.100.7:51234'])));
        self::assertSame('2001:db8::7', $ip->of($this->request('::1', ['X-Forwarded-For' => '[2001:DB8::7]:443'])));
    }

    public function testExplicitListAndAnyPeer(): void
    {
        $ip = ClientIp::fromConfig(['proxy' => ['trusted' => ['203.0.113.0/24', 'bogus', '2001:db8:aa::/48']]]);
        self::assertSame('198.51.100.7', $ip->of($this->request('203.0.113.200', ['X-Forwarded-For' => '198.51.100.7'])));
        self::assertSame('10.0.0.1', $ip->of($this->request('10.0.0.1', ['X-Forwarded-For' => '198.51.100.7'])), 'auto ranges are not implied');
        self::assertSame('198.51.100.7', $ip->of($this->request('2001:db8:aa::1', ['X-Forwarded-For' => '198.51.100.7'])));

        $any = ClientIp::fromConfig(['proxy' => ['trusted' => '*']]);
        // One hop: the right-most value, never the client-supplied left part.
        self::assertSame('198.51.100.7', $any->of($this->request('203.0.113.1', ['X-Forwarded-For' => '1.2.3.4, 198.51.100.7'])));
    }

    public function testOtherHeaders(): void
    {
        $cf = ClientIp::fromConfig(['proxy' => ['trusted' => 'auto', 'ipHeader' => 'CF-Connecting-IP']]);
        self::assertSame('198.51.100.7', $cf->of($this->request('10.0.0.1', ['CF-Connecting-IP' => '198.51.100.7', 'X-Forwarded-For' => '1.2.3.4'])));

        $fwd = ClientIp::fromConfig(['proxy' => ['trusted' => 'auto', 'ipHeader' => 'Forwarded', 'protoHeader' => 'Forwarded']]);
        $req = $this->request('10.0.0.1', ['Forwarded' => 'for=1.2.3.4, for="[2001:db8::9]:4711";proto=https;by=10.0.0.1']);
        self::assertSame('2001:db8::9', $fwd->of($req));
        self::assertTrue($fwd->forwardedHttps($req));

        // $_SERVER form (Auth, Visitor).
        $ip = ClientIp::fromConfig(['proxy' => ['trusted' => 'auto']]);
        self::assertSame('198.51.100.7', $ip->fromServer(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '9.9.9.9, 198.51.100.7']));
        self::assertSame('', $ip->fromServer([]));
    }

    public function testApplySetsAttributesAndHttps(): void
    {
        $ip = ClientIp::fromConfig(['proxy' => ['trusted' => 'auto']]);
        $req = $ip->apply($this->request('10.0.0.1', ['X-Forwarded-For' => '198.51.100.7', 'X-Forwarded-Proto' => 'https'], 'http://example.org:80/a?b=1'));
        self::assertSame('198.51.100.7', ClientIp::fromRequest($req));
        self::assertSame('10.0.0.1', $req->getAttribute(ClientIp::PEER_ATTRIBUTE));
        self::assertSame('https://example.org/a?b=1', (string) $req->getUri());

        // An untrusted peer can't claim https.
        $req = $ip->apply($this->request('203.0.113.5', ['X-Forwarded-Proto' => 'https']));
        self::assertSame('http', $req->getUri()->getScheme());
        // protoHeader '' = ignore.
        $off = ClientIp::fromConfig(['proxy' => ['trusted' => 'auto', 'protoHeader' => '']]);
        self::assertSame('http', $off->apply($this->request('10.0.0.1', ['X-Forwarded-Proto' => 'https']))->getUri()->getScheme());
    }

    public function testRanges(): void
    {
        self::assertTrue(ClientIp::inRange('172.31.255.1', '172.16.0.0/12'));
        self::assertFalse(ClientIp::inRange('172.32.0.1', '172.16.0.0/12'));
        self::assertTrue(ClientIp::inRange('fd12::1', 'fc00::/7'));
        self::assertFalse(ClientIp::inRange('10.0.0.1', 'fc00::/7'));
        self::assertTrue(ClientIp::inRange('8.8.8.8', '8.8.8.8'));
        self::assertTrue(ClientIp::isPrivate('100.64.3.2'));
        self::assertFalse(ClientIp::isPrivate('198.51.100.7'));
        self::assertNull(ClientIp::normalize('300.1.1.1'));
    }
}
