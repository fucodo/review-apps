<?php

declare(strict_types=1);

namespace App\Security;

use App\Docker\Card;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Issues and verifies the short-lived HS256 tokens (JWT) the Docker gateway accepts.
 *
 * Every token is limited to one scope (list, logs, stop, start) and – except for the listing –
 * to one card. The secret (GATEWAY_SECRET) is shared with the gateway only.
 */
final class TokenSigner
{
    public const string ISSUER = 'review-dashboard';
    public const string AUDIENCE = 'review-gateway';
    private const int LEEWAY = 5;

    public function __construct(
        #[Autowire(env: 'GATEWAY_SECRET')] private readonly string $secret,
    ) {
    }

    public function sign(string $scope, ?Card $card, ?string $user, int $ttl): string
    {
        $this->assertConfigured();
        $now = time();
        $claims = [
            'iss' => self::ISSUER,
            'aud' => self::AUDIENCE,
            'iat' => $now,
            'exp' => $now + $ttl,
            'jti' => bin2hex(random_bytes(8)),
            'scope' => $scope,
        ];
        if (null !== $user && '' !== $user) {
            $claims['sub'] = $user;
        }
        if (null !== $card) {
            $claims['card'] = $card->toArray();
        }

        return self::jwt($claims, $this->secret);
    }

    /**
     * Encodes and signs (HS256) any claims, e.g. Mercure publisher tokens (type "at+jwt").
     *
     * @param array<string, mixed> $claims
     */
    public static function jwt(array $claims, string $secret, string $type = 'JWT'): string
    {
        $data = self::encode(['alg' => 'HS256', 'typ' => $type]).'.'.self::encode($claims);

        return $data.'.'.self::b64(hash_hmac('sha256', $data, $secret, true));
    }

    /**
     * @return array<string, mixed> the verified claims
     *
     * @throws InvalidTokenException
     */
    public function verify(string $jwt, string $scope): array
    {
        $this->assertConfigured();
        $parts = explode('.', $jwt);
        if (3 !== \count($parts)) {
            throw new InvalidTokenException('Invalid token');
        }
        [$head, $payload, $signature] = $parts;

        if (!hash_equals(self::b64(hash_hmac('sha256', $head.'.'.$payload, $this->secret, true)), $signature)) {
            throw new InvalidTokenException('Invalid token');
        }
        $header = json_decode(self::unb64($head), true);
        $claims = json_decode(self::unb64($payload), true);
        if (!\is_array($header) || 'HS256' !== ($header['alg'] ?? null) || !\is_array($claims)
            || self::ISSUER !== ($claims['iss'] ?? null) || self::AUDIENCE !== ($claims['aud'] ?? null)
            || !\is_int($claims['iat'] ?? null) || !\is_int($claims['exp'] ?? null)) {
            throw new InvalidTokenException('Invalid token');
        }
        if ($claims['exp'] < time() - self::LEEWAY) {
            throw new InvalidTokenException('Token expired');
        }
        if (($claims['scope'] ?? null) !== $scope) {
            throw new InvalidTokenException('Token not valid for this action');
        }

        return $claims;
    }

    private function assertConfigured(): void
    {
        if (\strlen($this->secret) < 32) {
            throw new \LogicException('GATEWAY_SECRET is missing or shorter than 32 characters – run ./install.sh.');
        }
    }

    private static function encode(array $data): string
    {
        return self::b64(json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
    }

    private static function b64(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function unb64(string $data): string
    {
        return base64_decode(strtr($data, '-_', '+/'), true) ?: '';
    }
}
