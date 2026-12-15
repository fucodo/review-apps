<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Docker\Card;
use App\Security\InvalidTokenException;
use App\Security\TokenSigner;
use App\Tests\Support\FakeHttp;
use PHPUnit\Framework\TestCase;

final class TokenSignerTest extends TestCase
{
    private const string SECRET = 'unit-test-secret-0123456789abcdef0123456789';

    private TokenSigner $signer;

    protected function setUp(): void
    {
        $this->signer = new TokenSigner(self::SECRET);
    }

    public function testSignAndVerify(): void
    {
        $card = Card::fromArray(['project' => 'group/app', 'mr' => 42]);
        $claims = $this->signer->verify($this->signer->sign('logs', $card, 'kay', 600), 'logs');

        self::assertSame('review-dashboard', $claims['iss']);
        self::assertSame('review-gateway', $claims['aud']);
        self::assertSame('logs', $claims['scope']);
        self::assertSame('kay', $claims['sub']);
        self::assertSame(['type' => 'mr', 'project' => 'group/app', 'ref' => '42'], $claims['card']);
        self::assertSame(600, $claims['exp'] - $claims['iat']);
    }

    public function testTokensWithoutUserOrCard(): void
    {
        $claims = $this->signer->verify($this->signer->sign('list', null, null, 30), 'list');
        self::assertArrayNotHasKey('sub', $claims);
        self::assertArrayNotHasKey('card', $claims);
    }

    public function testRejectsAnotherScope(): void
    {
        $this->expectException(InvalidTokenException::class);
        $this->expectExceptionMessage('Token not valid for this action');
        $this->signer->verify($this->signer->sign('logs', null, null, 60), 'stop');
    }

    public function testRejectsExpiredTokens(): void
    {
        $this->expectExceptionMessage('Token expired');
        $this->signer->verify($this->signer->sign('logs', null, null, -60), 'logs');
    }

    public function testRejectsTamperedPayload(): void
    {
        [$head, , $signature] = explode('.', $this->signer->sign('logs', null, null, 60));
        $payload = rtrim(strtr(base64_encode(json_encode(['iss' => 'review-dashboard', 'aud' => 'review-gateway', 'iat' => time(), 'exp' => time() + 60, 'scope' => 'stop'])), '+/', '-_'), '=');

        $this->expectExceptionMessage('Invalid token');
        $this->signer->verify("$head.$payload.$signature", 'stop');
    }

    public function testRejectsOtherSecretsAndUnsignedTokens(): void
    {
        $other = new TokenSigner(strrev(self::SECRET));
        try {
            $this->signer->verify($other->sign('logs', null, null, 60), 'logs');
            self::fail('Token of another secret accepted');
        } catch (InvalidTokenException) {
        }

        $none = TokenSigner::jwt(['iss' => 'review-dashboard', 'aud' => 'review-gateway', 'iat' => time(), 'exp' => time() + 60, 'scope' => 'logs'], self::SECRET);
        [$head, $payload] = explode('.', $none);
        $this->expectException(InvalidTokenException::class);
        $this->signer->verify("$head.$payload.", 'logs');
    }

    public function testRejectsGarbage(): void
    {
        $this->expectException(InvalidTokenException::class);
        $this->signer->verify('not-a-token', 'logs');
    }

    public function testRequiresALongSecret(): void
    {
        $this->expectException(\LogicException::class);
        (new TokenSigner('short'))->sign('logs', null, null, 60);
    }

    public function testJwtHelperSetsTheType(): void
    {
        self::assertSame(['alg' => 'HS256', 'typ' => 'at+jwt'], FakeHttp::claims(TokenSigner::jwt(['a' => 1], self::SECRET, 'at+jwt'), 0));
    }
}
