<?php

declare(strict_types=1);

namespace App\Docker;

use App\Security\TokenSigner;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Client of the Docker gateway (gateway/index.php), the only service with Docker socket access.
 * Every request carries a short-lived token scoped to the action and card.
 */
final class Gateway
{
    private const int INTERNAL_TTL = 30;

    public function __construct(
        #[Target('gateway.client')] private readonly HttpClientInterface $client,
        private readonly TokenSigner $tokens,
    ) {
    }

    /**
     * @return list<array<string, mixed>> all review containers
     *
     * @throws ExceptionInterface|\JsonException
     */
    public function containers(): array
    {
        $response = $this->client->request('GET', '/containers', [
            'auth_bearer' => $this->tokens->sign('list', null, null, self::INTERNAL_TTL),
        ]);

        return json_decode($response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param string $token a "logs" token of the browser, passed on as is
     *
     * @return array{status: int, data: array<string, mixed>}
     */
    public function logs(string $token, string $container, int $tail, ?string $since): array
    {
        return $this->call('GET', '/logs', $token, [
            'query' => array_filter(['container' => $container, 'tail' => $tail, 'since' => $since]),
            'timeout' => 10,
            'max_duration' => 30,
        ]);
    }

    /**
     * @param 'stop'|'start' $action
     *
     * @return array{status: int, data: array<string, mixed>}
     */
    public function control(string $action, Card $card, ?string $user): array
    {
        return $this->call('POST', '/'.$action, $this->tokens->sign($action, $card, $user, self::INTERNAL_TTL), [
            'timeout' => 60,
            'max_duration' => 60,
        ]);
    }

    /**
     * @return array{status: int, data: array<string, mixed>}
     */
    private function call(string $method, string $path, string $token, array $options): array
    {
        try {
            $response = $this->client->request($method, $path, ['auth_bearer' => $token] + $options);

            return ['status' => $response->getStatusCode(), 'data' => $response->toArray(false)];
        } catch (ExceptionInterface $e) {
            return ['status' => 502, 'data' => ['error' => 'Docker gateway unreachable ('.$e->getMessage().')']];
        }
    }
}
