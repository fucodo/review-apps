<?php

declare(strict_types=1);

namespace App\Tests\Gateway;

use App\Docker\Card;
use App\Security\TokenSigner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Functions of gateway/gateway.php. Run with the dashboard's PHPUnit (testsuite "gateway"),
 * which also provides the dashboard's TokenSigner: both sides must agree on the tokens.
 */
final class GatewayTest extends TestCase
{
    private const string SECRET = 'gateway-unit-test-secret-0123456789abcdef';

    private static ?string $previousSecret = null;

    public static function setUpBeforeClass(): void
    {
        require_once \dirname(__DIR__).'/gateway.php';
        self::$previousSecret = $_SERVER['GATEWAY_SECRET'] ?? null;
        $_SERVER['GATEWAY_SECRET'] = self::SECRET;
    }

    public static function tearDownAfterClass(): void
    {
        $_SERVER['GATEWAY_SECRET'] = self::$previousSecret;
    }

    private static function token(array $claims): string
    {
        return TokenSigner::jwt($claims + ['iss' => 'review-dashboard', 'aud' => 'review-gateway', 'iat' => time(), 'exp' => time() + 60], self::SECRET);
    }

    private static function assertHttpError(int $status, string $message, \Closure $call): void
    {
        try {
            $call();
            self::fail('No HttpError thrown');
        } catch (\HttpError $e) {
            self::assertSame($status, $e->getCode());
            self::assertSame($message, $e->getMessage());
        }
    }

    // --- Tokens --------------------------------------------------------------------------------

    public function testAcceptsTokensOfTheDashboard(): void
    {
        $card = Card::fromArray(['project' => 'group/app', 'mr' => 42]);
        $claims = \verify_token((new TokenSigner(self::SECRET))->sign('logs', $card, 'kay', 600), 'logs');

        self::assertSame('kay', $claims['sub']);
        self::assertSame(['type' => 'mr', 'project' => 'group/app', 'ref' => '42'], \card_from_claims($claims));
    }

    /**
     * @return iterable<string, array{\Closure(): string, int, string}>
     */
    public static function invalidTokens(): iterable
    {
        yield 'garbage' => [static fn (): string => 'abc', 401, 'Invalid token'];
        yield 'expired' => [static fn (): string => self::token(['scope' => 'logs', 'iat' => time() - 120, 'exp' => time() - 60]), 401, 'Token expired'];
        yield 'other scope' => [static fn (): string => self::token(['scope' => 'stop']), 403, 'Token not valid for this action'];
        yield 'other audience' => [static fn (): string => self::token(['scope' => 'logs', 'aud' => 'mercure']), 401, 'Invalid token'];
        yield 'other issuer' => [static fn (): string => self::token(['scope' => 'logs', 'iss' => 'someone']), 401, 'Invalid token'];
        yield 'issued in the future' => [static fn (): string => self::token(['scope' => 'logs', 'iat' => time() + 600, 'exp' => time() + 900]), 401, 'Invalid token'];
        yield 'lives too long' => [static fn (): string => self::token(['scope' => 'logs', 'exp' => time() + 7200]), 401, 'Invalid token'];
        yield 'other secret' => [static fn (): string => TokenSigner::jwt(['iss' => 'review-dashboard', 'aud' => 'review-gateway', 'iat' => time(), 'exp' => time() + 60, 'scope' => 'logs'], strrev(self::SECRET)), 401, 'Invalid token'];
        yield 'no signature' => [static fn (): string => preg_replace('/\.[^.]+$/', '.', self::token(['scope' => 'logs'])), 401, 'Invalid token'];
        yield 'alg none' => [static function (): string {
            $b64 = static fn (array $d): string => rtrim(strtr(base64_encode(json_encode($d)), '+/', '-_'), '=');

            return $b64(['alg' => 'none']).'.'.$b64(['iss' => 'review-dashboard', 'aud' => 'review-gateway', 'iat' => time(), 'exp' => time() + 60, 'scope' => 'logs']).'.';
        }, 401, 'Invalid token'];
    }

    #[DataProvider('invalidTokens')]
    public function testRejectsInvalidTokens(\Closure $token, int $status, string $message): void
    {
        self::assertHttpError($status, $message, static fn () => \verify_token($token(), 'logs'));
    }

    public function testRefusesToWorkWithAShortSecret(): void
    {
        $_SERVER['GATEWAY_SECRET'] = 'short';
        try {
            self::assertHttpError(500, 'Gateway not configured (GATEWAY_SECRET missing or too short)', static fn () => \verify_token(self::token(['scope' => 'logs']), 'logs'));
        } finally {
            $_SERVER['GATEWAY_SECRET'] = self::SECRET;
        }
    }

    public function testCardClaimIsValidated(): void
    {
        self::assertSame(['type' => 'branch', 'project' => '', 'ref' => 'main'], \card_from_claims(['card' => ['type' => 'branch', 'project' => '', 'ref' => 'main']]));
        foreach ([[], ['card' => 'x'], ['card' => ['type' => 'tag', 'project' => 'a', 'ref' => 'v1']], ['card' => ['type' => 'mr', 'project' => 'a', 'ref' => '0']], ['card' => ['type' => 'mr', 'project' => 'a', 'ref' => '1 OR 1']], ['card' => ['type' => 'branch', 'project' => 'a', 'ref' => '']]] as $claims) {
            self::assertHttpError(403, 'Token without valid card', static fn () => \card_from_claims($claims));
        }
    }

    // --- Which containers belong to a card -----------------------------------------------------

    /**
     * @return iterable<string, array{array<string, string>, array<string, string>, bool}>
     */
    public static function cards(): iterable
    {
        $mr = ['type' => 'mr', 'project' => 'group/app', 'ref' => '42'];
        $main = ['type' => 'branch', 'project' => 'group/app', 'ref' => 'main'];

        yield 'mr' => [['review.project' => 'group/app', 'review.mr' => '42'], $mr, true];
        yield 'mr, explicit type' => [['review.type' => 'mr', 'review.project' => 'group/app', 'review.mr' => '42'], $mr, true];
        yield 'other mr' => [['review.project' => 'group/app', 'review.mr' => '43'], $mr, false];
        yield 'other project' => [['review.project' => 'other/app', 'review.mr' => '42'], $mr, false];
        yield 'branch deployment with an mr label' => [['review.type' => 'branch', 'review.project' => 'group/app', 'review.mr' => '42', 'review.branch' => 'x'], $mr, false];
        yield 'no labels (e.g. traefik)' => [[], $mr, false];
        yield 'branch' => [['review.type' => 'branch', 'review.project' => 'group/app', 'review.branch' => 'main'], $main, true];
        yield 'mr container of that branch' => [['review.project' => 'group/app', 'review.mr' => '42', 'review.branch' => 'main'], $main, false];
        yield 'other branch' => [['review.type' => 'branch', 'review.project' => 'group/app', 'review.branch' => 'develop'], $main, false];
    }

    #[DataProvider('cards')]
    public function testCardMatches(array $labels, array $card, bool $expected): void
    {
        self::assertSame($expected, \card_matches($labels, $card));
    }

    public function testCardLabel(): void
    {
        self::assertSame('group/app !42', \card_label(['type' => 'mr', 'project' => 'group/app', 'ref' => '42']));
        self::assertSame('(no project) main', \card_label(['type' => 'branch', 'project' => '', 'ref' => 'main']));
    }

    public function testSlimKeepsOnlyWhatTheDashboardNeeds(): void
    {
        $slim = \slim([
            'Id' => 'abc', 'Names' => ['/x'], 'State' => 'running', 'Status' => 'Up', 'Created' => 1, 'Image' => 'secret/image',
            'Labels' => ['review.mr' => '1', 'com.docker.compose.project' => 'p', 'com.docker.compose.service' => 's', 'traefik.http.routers.x.rule' => 'Host(`x`)', 'com.docker.compose.config-hash' => 'h'],
        ]);

        self::assertSame(['Id', 'Names', 'Labels', 'State', 'Status', 'Created'], array_keys($slim));
        self::assertSame(['review.mr' => '1', 'com.docker.compose.project' => 'p', 'com.docker.compose.service' => 's'], $slim['Labels']);
    }

    // --- Logs ----------------------------------------------------------------------------------

    private static function frame(int $stream, string $payload): string
    {
        return pack('CxxxN', $stream, \strlen($payload)).$payload;
    }

    public function testParsesMultiplexedLogs(): void
    {
        $raw = self::frame(1, "2026-12-15T10:00:00.000000001Z hello\n")
            .self::frame(2, "2026-12-15T10:00:01.5Z oops\r\n")
            .self::frame(1, "2026-12-15T10:00:02Z multi\ncontinued\n");

        self::assertSame([
            ['ts' => '2026-12-15T10:00:00.000000001Z', 'stream' => 'stdout', 'text' => 'hello'],
            ['ts' => '2026-12-15T10:00:01.5Z', 'stream' => 'stderr', 'text' => 'oops'],
            ['ts' => '2026-12-15T10:00:02Z', 'stream' => 'stdout', 'text' => 'multi'],
            ['ts' => '2026-12-15T10:00:02Z', 'stream' => 'stdout', 'text' => 'continued'],
        ], \parse_logs($raw, false));
    }

    public function testIgnoresATruncatedFrame(): void
    {
        $raw = self::frame(1, "2026-12-15T10:00:00Z complete\n").substr(self::frame(1, "2026-12-15T10:00:01Z cut\n"), 0, 12);
        self::assertSame(['complete'], array_column(\parse_logs($raw, false), 'text'));
    }

    public function testParsesTtyLogs(): void
    {
        self::assertSame([
            ['ts' => '2026-12-15T10:00:00Z', 'stream' => 'stdout', 'text' => "\e[32mgreen\e[0m"],
            ['ts' => '2026-12-15T10:00:01Z', 'stream' => 'stdout', 'text' => ''],
        ], \parse_logs("2026-12-15T10:00:00Z \e[32mgreen\e[0m\r\n2026-12-15T10:00:01Z \n", true));
    }

    public function testParsesTimestamps(): void
    {
        self::assertSame([1797328800, 123456789], \parse_ts('2026-12-15T10:00:00.123456789Z'));
        self::assertSame([1797328800, 500000000], \parse_ts('2026-12-15T10:00:00.5Z'));
        self::assertSame([1797328800, 0], \parse_ts('2026-12-15T12:00:00+02:00'));
        self::assertNull(\parse_ts('yesterday'));
        self::assertNull(\parse_ts('2026-12-15T10:00:00.1234567891Z'));
    }

    public function testNewerThanDropsLinesTheClientAlreadyHas(): void
    {
        $lines = [
            ['ts' => '2026-12-15T10:00:00.1Z', 'stream' => 'stdout', 'text' => 'old'],
            ['ts' => '2026-12-15T10:00:00.2Z', 'stream' => 'stdout', 'text' => 'seen'],
            ['ts' => '2026-12-15T10:00:00.200000001Z', 'stream' => 'stdout', 'text' => 'new'],
            ['ts' => '', 'stream' => 'stdout', 'text' => 'no timestamp'],
        ];

        self::assertSame(['new', 'no timestamp'], array_column(\newer_than($lines, \parse_ts('2026-12-15T10:00:00.2Z')), 'text'));
        self::assertSame($lines, \newer_than($lines, null));
    }
}
