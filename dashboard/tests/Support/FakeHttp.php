<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Answers all outgoing HTTP requests in the test environment (Docker gateway, Mercure hub), see
 * config/packages/framework.yaml. State is static because the test client reboots the kernel
 * between requests.
 */
final class FakeHttp
{
    /** @var ?\Closure(string, string, array): ResponseInterface */
    private static ?\Closure $handler = null;

    /** @var list<array{method: string, url: string, options: array}> */
    public static array $requests = [];

    /**
     * @param \Closure(string $method, string $url, array $options): ResponseInterface $handler
     */
    public static function answer(\Closure $handler): void
    {
        self::$handler = $handler;
    }

    /** Answers every request with JSON. */
    public static function json(mixed $data, int $status = 200): MockResponse
    {
        return new MockResponse(json_encode($data, \JSON_THROW_ON_ERROR), [
            'http_code' => $status,
            'response_headers' => ['content-type' => 'application/json'],
        ]);
    }

    public static function reset(): void
    {
        self::$handler = null;
        self::$requests = [];
    }

    public function __invoke(string $method, string $url, array $options = []): ResponseInterface
    {
        self::$requests[] = ['method' => $method, 'url' => $url, 'options' => $options];
        if (null === self::$handler) {
            throw new \LogicException(\sprintf('Unexpected HTTP request %s %s', $method, $url));
        }

        return (self::$handler)($method, $url, $options);
    }

    /**
     * The claims of the bearer token of a recorded request (not verified).
     *
     * @return array<string, mixed>
     */
    public static function bearerClaims(array $request): array
    {
        $header = implode("\n", $request['options']['headers'] ?? []);
        if (!preg_match('/^Authorization: Bearer (\S+)$/mi', $header, $m)) {
            throw new \LogicException('Request without bearer token');
        }

        return self::claims($m[1]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function claims(string $jwt, int $part = 1): array
    {
        $segment = explode('.', $jwt)[$part];

        return json_decode(base64_decode(strtr($segment, '-_', '+/')), true, 512, \JSON_THROW_ON_ERROR);
    }
}
