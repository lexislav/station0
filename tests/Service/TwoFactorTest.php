<?php

declare(strict_types=1);

namespace Station0\Tests\Service;

use Delight\Auth\Auth;
use Delight\Auth\TokenHash;
use Delight\Otp\Otp;
use ParagonIE\ConstantTime\Base32;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Station0\Service\TwoFactor;

/** TOTP (RFC 6238) as Station0 checks it, and the TwoFactor store rules. */
final class TwoFactorTest extends TestCase
{
    /** RFC 6238 appendix B: time, expected 8-digit code, per hash. */
    public static function rfcVectors(): array
    {
        $rows = [
            [59,          '94287082', '46119246', '90693936'],
            [1111111109,  '07081804', '68084774', '25091201'],
            [1111111111,  '14050471', '67062674', '99943326'],
            [1234567890,  '89005924', '91819424', '93441116'],
            [2000000000,  '69279037', '90698825', '38618901'],
            [20000000000, '65353130', '77737706', '47863826'],
        ];
        $out = [];
        foreach ($rows as [$t, $sha1, $sha256, $sha512]) {
            $out["sha1 @{$t}"]   = [$t, '12345678901234567890', Otp::HASH_FUNCTION_SHA_1, $sha1];
            $out["sha256 @{$t}"] = [$t, '12345678901234567890123456789012', Otp::HASH_FUNCTION_SHA_256, $sha256];
            $out["sha512 @{$t}"] = [$t, str_repeat('1234567890', 6) . '1234', Otp::HASH_FUNCTION_SHA_512, $sha512];
        }
        return $out;
    }

    #[DataProvider('rfcVectors')]
    public function testRfc6238Vectors(int $t, string $seed, int $hash, string $expected): void
    {
        $secret = Base32::encodeUpperUnpadded($seed);
        self::assertSame($expected, Otp::generateTotp($secret, $t, 8, 30, 0, $hash));
    }

    public function testCodesAreAcceptedOneStepEitherSideOnly(): void
    {
        $secret = Base32::encodeUpperUnpadded('12345678901234567890');
        $now    = 1111111111;
        $at     = fn (int $t) => Otp::generateTotp($secret, $t);

        self::assertTrue(TwoFactor::codeMatches($secret, $at($now), $now));
        self::assertTrue(TwoFactor::codeMatches($secret, $at($now - 30), $now), 'previous step');
        self::assertTrue(TwoFactor::codeMatches($secret, $at($now + 30), $now), 'next step');
        self::assertFalse(TwoFactor::codeMatches($secret, $at($now - 60), $now), 'two steps back');
        self::assertFalse(TwoFactor::codeMatches($secret, $at($now + 60), $now), 'two steps ahead');
        self::assertTrue(TwoFactor::codeMatches($secret, substr($at($now), 0, 3) . ' ' . substr($at($now), 3), $now), 'spaces are fine');
        self::assertFalse(TwoFactor::codeMatches($secret, '12345', $now));
        self::assertFalse(TwoFactor::codeMatches('', $at($now), $now));
    }

    public function testPolicyFollowsTheRoleLadder(): void
    {
        $roles = require dirname(__DIR__, 2) . '/config/roles.php';
        $pdo   = new \PDO('sqlite::memory:');
        $auth  = fn () => throw new \LogicException('unused');

        $off = new TwoFactor($pdo, $auth, null, false, $roles);
        self::assertFalse($off->hasPolicy());
        self::assertFalse($off->required(['admin']));

        $all = new TwoFactor($pdo, $auth, null, true, $roles);
        self::assertTrue($all->required(['editor']));

        $chief = new TwoFactor($pdo, $auth, null, ['chief-editor'], $roles);
        self::assertTrue($chief->required(['admin']), 'admin is above chief editor');
        self::assertTrue($chief->required(['chief-editor']));
        self::assertFalse($chief->required(['editor']));
        self::assertFalse((new TwoFactor($pdo, $auth, null, ['nonsense'], $roles))->required(['admin']));
    }

    public function testVerifySpendsCodesAndDisableForgetsEverything(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec((string) file_get_contents(dirname(__DIR__, 2) . '/vendor/delight-im/auth/Database/SQLite.sql'));
        $secret = Otp::createSecret();
        $pdo->prepare('INSERT INTO users_2fa (user_id, mechanism, seed, created_at, expires_at) VALUES (7, ?, ?, ?, NULL)')
            ->execute([Auth::TWO_FACTOR_MECHANISM_TOTP, $secret, time()]);
        $selector = substr(sha1('7#ABCDEFGHIJKLMNOP'), 0, 24);
        $pdo->prepare('INSERT INTO users_otps (user_id, mechanism, single_factor, selector, token, expires_at) VALUES (7, ?, 0, ?, ?, NULL)')
            ->execute([Auth::TWO_FACTOR_MECHANISM_TOTP, $selector, TokenHash::from('ABCDEFGHIJKLMNOP')]);

        $tf = new TwoFactor($pdo, fn () => throw new \LogicException('unused'));
        self::assertTrue($tf->enabled(7));
        self::assertSame([7 => true], $tf->enabledIds());
        self::assertSame(1, $tf->recoveryLeft(7));

        $now  = time();
        $code = Otp::generateTotp($secret, $now);
        self::assertFalse($tf->verify(7, '000000' === $code ? '111111' : '000000', $now));
        self::assertTrue($tf->verify(7, $code, $now));
        self::assertFalse($tf->verify(7, $code, $now), 'a code works once');

        self::assertTrue($tf->verify(7, 'abcd-efgh-ijkl-mnop'), 'recovery code, any case and dashes');
        self::assertFalse($tf->verify(7, 'ABCDEFGHIJKLMNOP'), 'a recovery code works once');
        self::assertSame(0, $tf->recoveryLeft(7));

        self::assertTrue($tf->disable(7, 'test', 'unit'));
        self::assertFalse($tf->enabled(7));
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM users_otps WHERE user_id = 7')->fetchColumn());
        self::assertFalse($tf->disable(7, 'test', 'unit'), 'already off');
    }

    public function testRecoveryCodesAreShownInGroups(): void
    {
        self::assertSame('ABCD-EFGH-IJKL-MNOP', TwoFactor::format('ABCDEFGHIJKLMNOP'));
        self::assertSame('ABCDEFGHIJKLMNOP', TwoFactor::normalize(' abcd-efgh ijkl-mnop '));
    }
}
